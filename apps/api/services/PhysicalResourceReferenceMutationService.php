<?php

namespace app\services;

use Yii;
use app\models\PhysicalResourceReferences;
use yii\web\ServerErrorHttpException;

/** Mutates physical references under an offering lock and refreshes existing destinations. */
class PhysicalResourceReferenceMutationService
{
    const MODE_UPSERT = 'upsert';
    const MODE_REORDER = 'reorder';

    private $db;
    private $destinationLocks;
    private $destinationLookup;
    private $registry;
    private $identity;
    private $validator;
    private $probe;

    public function __construct(
        $destinationLocks = null,
        $destinationLookup = null,
        $registry = null,
        $identity = null,
        $db = null,
        ?PublicationDestinationProbe $probe = null
    ) {
        $this->db = $db ?: Yii::$app->db;
        $this->destinationLocks = $destinationLocks ?: new PublicationDestinationLock();
        $this->destinationLookup = $destinationLookup ?: new PublicationDestinationLookup($this->db);
        $this->registry = $registry ?: new PublicationDestinationRegistry($this->db, $this->destinationLocks);
        $this->identity = $identity ?: new PhysicalResourceReferenceIdentity();
        $this->validator = new ResourceMutationValidator();
        $this->probe = $probe ?: new NullPublicationDestinationProbe();
    }

    /** One transaction and one request-ordered pass for an upsert or reorder. */
    public function mutate($offeringId, array $resources, $mode)
    {
        if (!$resources) {
            return [];
        }
        if (!in_array($mode, [self::MODE_UPSERT, self::MODE_REORDER], true)) {
            throw new \InvalidArgumentException('Unknown physical reference mutation mode.');
        }

        $attempt = 0;
        return Transactional::retrying(function () use ($offeringId, $resources, $mode, &$attempt) {
            $attempt++;
            $this->probe->checkpoint('attempt_started', $attempt);
            $this->probe->checkpoint('discovered', $attempt);
            $this->destinationLocks->lock(['offering_ids' => [$offeringId]]);
            $this->probe->checkpoint('locked', $attempt);
            $results = [];
            foreach ($resources as $data) {
                $externalId = $data['external_resource_id'];
                $reference = $this->referenceByKey($externalId, $offeringId);
                if (!$reference) {
                    if ($mode === self::MODE_REORDER) {
                        $reference = new PhysicalResourceReferences([
                            'external_resource_id' => $externalId,
                            'offering_id' => $offeringId,
                            'display_name' => $data['display_name'] ?? '',
                        ]);
                        $this->setIdentityForExternalId($reference, $externalId);
                        $reference->order = $data['order'];
                        if (!$this->validator->validate($reference, [], true)) {
                            $this->fail($reference, 'Failed to update resource order.');
                        }
                        if (!$reference->save(false)) {
                            $this->fail($reference, 'Failed to update resource order.');
                        }
                        $results[] = null;
                        continue;
                    }

                    $reference = new PhysicalResourceReferences();
                    $this->setMetadata($reference, $data);
                    $reference->offering_id = $offeringId; // the locked pair read decided uniqueness for this offering
                    $this->setIdentityForExternalId($reference, $externalId);
                    if (!$this->validator->validate($reference, [], true)) {
                        $results[] = ['reference' => $reference, 'errors' => $reference->errors];
                        continue;
                    }
                    if (!$reference->save(false)) {
                        $this->fail($reference, 'Failed to create physical resource reference.');
                    }
                    $results[] = ['reference' => $reference, 'errors' => []];
                    continue;
                }

                if ($mode === self::MODE_REORDER) {
                    $reference->order = $data['order'];
                    if (!$reference->validate(['order'])) {
                        $this->fail($reference, 'Failed to update resource order.');
                    }
                } else {
                    $this->setMetadata($reference, $data);
                    if (!$reference->identity_status) {
                        $this->setIdentityForExternalId($reference, $externalId);
                    }
                    if (!$reference->validate(['resource_type', 'display_name', 'folder_id', 'order'])) {
                        $results[] = ['errors' => $reference->errors];
                        continue;
                    }
                }

                $destinationIds = $this->destinationLookup->forPhysicalReferences([(int)$reference->reference_id]);
                if (!$reference->save(false)) {
                    $this->fail($reference, 'Failed to update resource order.');
                }
                $this->registry->refresh($destinationIds);

                if ($mode === self::MODE_REORDER) {
                    $results[] = ['reference' => $reference, 'errors' => []];
                    continue;
                }
                $fresh = PhysicalResourceReferences::findBySql(
                    'SELECT * FROM physical_resource_references WHERE reference_id = :id FOR UPDATE',
                    [':id' => (int)$reference->reference_id]
                )->one();
                $results[] = ['reference' => $fresh, 'errors' => []];
            }
            return $results;
        });
    }

    public function setMetadata(PhysicalResourceReferences $reference, array $data)
    {
        foreach (['external_resource_id', 'resource_type', 'display_name', 'offering_id', 'folder_id', 'order'] as $field) {
            if (array_key_exists($field, $data)) {
                $reference->$field = $data[$field];
            }
        }
    }

    public function invalidOfferingErrors(array $data)
    {
        $reference = new PhysicalResourceReferences();
        $this->setMetadata($reference, $data);
        $this->setIdentityForExternalId($reference, $data['external_resource_id']);
        $reference->validate();
        if (!$reference->hasErrors()) {
            $reference->addError('offering_id', 'Offering ID is invalid.');
        }
        return $reference->errors;
    }

    public function setIdentityForExternalId(PhysicalResourceReferences $reference, $externalId)
    {
        $identity = $this->identity->resolve(null, [
            'external_resource_id' => $externalId,
            'destination_class' => 'print',
        ]);
        $reference->external_resource_id = $identity['external_resource_id'];
        $reference->folio_instance_id = $identity['folio_instance_id'];
        $reference->legacy_identifier = $identity['legacy_identifier'];
        $reference->legacy_identifier_type = $identity['legacy_identifier_type'];
        $reference->identity_status = $identity['identity_status'];
        $reference->identity_provenance_json = json_encode($identity['provenance'], JSON_UNESCAPED_SLASHES);
    }

    private function referenceByKey($externalId, $offeringId)
    {
        return PhysicalResourceReferences::findBySql(
            'SELECT * FROM physical_resource_references WHERE external_resource_id = :external_id '
            . 'AND offering_id = :offering_id FOR UPDATE',
            [':external_id' => $externalId, ':offering_id' => $offeringId]
        )->one();
    }

    private function fail(PhysicalResourceReferences $reference, $message)
    {
        Yii::error('Failed to save physical resource reference: ' . json_encode($reference->errors));
        throw new ServerErrorHttpException($message);
    }
}
