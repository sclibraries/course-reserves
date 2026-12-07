<?php

namespace app\services;

use Yii;
use app\models\Resources;

/** Locks a resource's offerings, associations and current publication destinations in order. */
class ResourceMutationLock
{
    private $db;
    private $destinationLocks;
    private $destinationLookup;
    private $probe;

    public function __construct($destinationLocks = null, $destinationLookup = null, $probe = null, $db = null)
    {
        $this->db = $db ?: Yii::$app->db;
        $this->destinationLocks = $destinationLocks ?: new PublicationDestinationLock();
        $this->destinationLookup = $destinationLookup ?: new PublicationDestinationLookup($this->db);
        $this->probe = $probe ?: new NullPublicationDestinationProbe();
    }

    public function lock($resourceId, $courseResourceId, $attempt)
    {
        $offeringIds = $this->db->createCommand(
            'SELECT offering_id FROM course_resources WHERE resource_id = :id '
            . 'ORDER BY offering_id, course_resource_id',
            [':id' => (int)$resourceId]
        )->queryColumn();
        $knownOfferings = array_values(array_unique(array_map('intval', $offeringIds)));
        $targetOffering = false;
        $targetIds = [];
        if (is_numeric($courseResourceId) && (int)$courseResourceId > 0) {
            $targetIds[] = (int)$courseResourceId;
            $targetOffering = $this->db->createCommand(
                'SELECT offering_id FROM course_resources WHERE course_resource_id = :id',
                [':id' => (int)$courseResourceId]
            )->queryScalar();
            if ($targetOffering !== false) {
                $offeringIds[] = (int)$targetOffering;
            }
        }
        $offeringIds = array_values(array_unique(array_map('intval', $offeringIds)));
        sort($offeringIds, SORT_NUMERIC);
        $this->probe->checkpoint('discovered', $attempt);
        $this->destinationLocks->lock(['offering_ids' => $offeringIds]);
        $resource = Resources::findBySql(
            'SELECT * FROM resources WHERE resource_id = :id FOR UPDATE', [':id' => (int)$resourceId]
        )->one();

        $params = [':resource_id' => (int)$resourceId];
        $where = 'resource_id = :resource_id';
        if ($targetIds) {
            $where .= ' OR course_resource_id = :course_resource_id';
            $params[':course_resource_id'] = $targetIds[0];
        }
        $rows = $this->db->createCommand(
            'SELECT course_resource_id, resource_id, offering_id FROM course_resources WHERE ' . $where
            . ' ORDER BY course_resource_id FOR UPDATE',
            $params
        )->queryAll();
        foreach ($rows as $row) {
            if ((int)$row['resource_id'] === (int)$resourceId
                && !in_array((int)$row['offering_id'], $knownOfferings, true)
            ) {
                throw new ItemAssociationChanged('The resource offerings changed during mutation.');
            }
            if ($targetIds && (int)$row['course_resource_id'] === $targetIds[0]
                && ($targetOffering === false || (int)$row['offering_id'] !== (int)$targetOffering)
            ) {
                throw new ItemAssociationChanged('The course resource moved during mutation.');
            }
        }
        $destinationIds = $this->destinationLookup->forResource($resourceId, $targetIds);
        $this->probe->checkpoint('locked', $attempt);
        return ['resource' => $resource, 'destination_ids' => $destinationIds];
    }
}
