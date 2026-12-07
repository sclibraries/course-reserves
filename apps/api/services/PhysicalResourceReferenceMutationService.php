<?php

namespace app\services;

use Yii;
use app\models\PhysicalResourceReferences;
use yii\web\ServerErrorHttpException;

/** Updates existing physical references under offering locks and refreshes their destinations. */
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

    /** Returns null if the tuple is not an existing row; inserts remain with the controller. */
    public function updateExisting($externalId, $offeringId, array $data, $resolveIdentity = true)
    {
        return Transactional::retrying(function () use ($externalId, $offeringId, $data, $resolveIdentity) {
            $discoveredOfferingIds = $this->db->createCommand(
                'SELECT offering_id FROM physical_resource_references '
                . 'WHERE external_resource_id = :external_id AND offering_id = :offering_id',
                [':external_id' => $externalId, ':offering_id' => $offeringId]
            )->queryColumn();

            $discoveredOfferingIds[] = $offeringId;
            $this->destinationLocks->lock([
                'offering_ids' => PublicationDestinationLock::ids($discoveredOfferingIds),
            ]);
            $reference = $this->referenceByKey($externalId, $offeringId, true);
            if (!$reference) {
                return null;
            }

            $this->setMetadata($reference, $data);
            if ($resolveIdentity && !$reference->identity_status) {
                $this->setIdentityForExternalId($reference, $externalId);
            }
            if (!$reference->validate(['resource_type', 'display_name', 'folder_id', 'order'])) {
                return ['errors' => $reference->errors];
            }

            $destinationIds = $this->destinationLookup->forPhysicalReferences([(int)$reference->reference_id]);
            if (!$reference->save(false)) {
                return ['errors' => $reference->errors];
            }
            $this->registry->refresh($destinationIds);

            $fresh = PhysicalResourceReferences::findBySql(
                'SELECT * FROM physical_resource_references WHERE reference_id = :id FOR UPDATE',
                [':id' => (int)$reference->reference_id]
            )->one();
            return ['reference' => $fresh, 'errors' => []];
        });
    }

    /** Reorders only references present after the offering lock and returns their external ids. */
    public function reorderExisting($offeringId, array $resources)
    {
        $externalIds = [];
        foreach ($resources as $resource) {
            $externalIds[$resource['external_resource_id']] = $resource['external_resource_id'];
        }
        if (!$externalIds) {
            return [];
        }

        return Transactional::retrying(function () use ($offeringId, $resources, $externalIds) {
            $discovered = $this->physicalReferences($offeringId, array_values($externalIds), false);
            $offeringIds = array_map(function ($reference) {
                return (int)$reference->offering_id;
            }, $discovered);
            $offeringIds[] = $offeringId;
            $this->destinationLocks->lock([
                'offering_ids' => PublicationDestinationLock::ids($offeringIds),
            ]);
            $references = $this->physicalReferences($offeringId, array_values($externalIds), true);
            $byExternalId = [];
            foreach ($references as $reference) {
                $byExternalId[$reference->external_resource_id] = $reference;
            }

            $referenceIds = array_map(function ($reference) {
                return (int)$reference->reference_id;
            }, $references);
            $destinationIds = $this->destinationLookup->forPhysicalReferences($referenceIds);
            $processed = [];
            foreach ($resources as $resource) {
                $externalId = $resource['external_resource_id'];
                if (!isset($byExternalId[$externalId])) {
                    continue;
                }
                $reference = $byExternalId[$externalId];
                $reference->order = $resource['order'];
                if (!$reference->validate(['order']) || !$reference->save(false)) {
                    throw new ServerErrorHttpException('Failed to update resource order.');
                }
                $processed[$externalId] = $externalId;
            }
            $this->registry->refresh($destinationIds);
            return array_values($processed);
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

    private function referenceByKey($externalId, $offeringId, $locking)
    {
        return PhysicalResourceReferences::findBySql(
            'SELECT * FROM physical_resource_references WHERE external_resource_id = :external_id '
            . 'AND offering_id = :offering_id' . ($locking ? ' FOR UPDATE' : ''),
            [':external_id' => $externalId, ':offering_id' => $offeringId]
        )->one();
    }

    private function physicalReferences($offeringId, array $externalIds, $locking)
    {
        $params = [':offering_id' => $offeringId];
        $slots = SqlInList::placeholders($externalIds, 'external', $params);
        return PhysicalResourceReferences::findBySql(
            'SELECT * FROM physical_resource_references WHERE offering_id = :offering_id '
            . 'AND external_resource_id IN (' . $slots . ') ORDER BY reference_id'
            . ($locking ? ' FOR UPDATE' : ''),
            $params
        )->all();
    }
}
