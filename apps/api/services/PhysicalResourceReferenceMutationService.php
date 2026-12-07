<?php

namespace app\services;

use Yii;
use app\models\PhysicalResourceReferences;
use yii\web\ServerErrorHttpException;

/** Updates physical references under an offering lock and refreshes existing destinations. */
class PhysicalResourceReferenceMutationService
{
    private $db;
    private $destinationLocks;
    private $destinationLookup;
    private $registry;
    private $identity;

    public function __construct(
        $destinationLocks = null,
        $destinationLookup = null,
        $registry = null,
        $identity = null,
        $db = null
    ) {
        $this->db = $db ?: Yii::$app->db;
        $this->destinationLocks = $destinationLocks ?: new PublicationDestinationLock();
        $this->destinationLookup = $destinationLookup ?: new PublicationDestinationLookup($this->db);
        $this->registry = $registry ?: new PublicationDestinationRegistry($this->db, $this->destinationLocks);
        $this->identity = $identity ?: new PhysicalResourceReferenceIdentity();
    }

    /** One transaction and one request-ordered pass; missing rows insert only when requested. */
    public function mutate($offeringId, array $resources, $createMissing = false)
    {
        if (!$resources) {
            return [];
        }

        return Transactional::retrying(function () use ($offeringId, $resources, $createMissing) {
            $this->destinationLocks->lock(['offering_ids' => [$offeringId]]);
            $results = [];
            foreach ($resources as $data) {
                $externalId = $data['external_resource_id'];
                $reference = $this->referenceByKey($externalId, $offeringId);
                if (!$reference) {
                    if (!$createMissing) {
                        $results[] = null;
                        continue;
                    }
                    $reference = new PhysicalResourceReferences([
                        'external_resource_id' => $externalId,
                        'offering_id' => $offeringId,
                        'display_name' => $data['display_name'] ?? '',
                    ]);
                    $this->setIdentityForExternalId($reference, $externalId);
                    $reference->order = $data['order'];
                    if (!$reference->save()) {
                        $this->fail($reference, 'Failed to update resource order.');
                    }
                    $results[] = null;
                    continue;
                }

                if ($createMissing) {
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

                if ($createMissing) {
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
