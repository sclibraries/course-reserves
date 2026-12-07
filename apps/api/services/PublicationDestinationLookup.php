<?php

namespace app\services;

use Yii;

/** Locks current destinations reached through resource entries or physical references. */
class PublicationDestinationLookup
{
    private $db;

    public function __construct($db = null)
    {
        $this->db = $db ?: Yii::$app->db;
    }

    public function forResource($resourceId, array $additionalCourseResourceIds = [])
    {
        if (!is_numeric($resourceId) || (int)$resourceId < 1) {
            return [];
        }
        $courseResourceIds = $this->db->createCommand(
            'SELECT course_resource_id FROM course_resources WHERE resource_id = :id '
            . 'ORDER BY course_resource_id FOR UPDATE',
            [':id' => (int)$resourceId]
        )->queryColumn();
        return $this->forCourseResources(array_merge($courseResourceIds, $additionalCourseResourceIds));
    }

    public function forCourseResources(array $courseResourceIds)
    {
        return $this->destinationIds($courseResourceIds, []);
    }

    public function forPhysicalReferences(array $referenceIds)
    {
        return $this->destinationIds([], $referenceIds);
    }

    private function destinationIds(array $courseResourceIds, array $referenceIds)
    {
        $courseResourceIds = $this->ids($courseResourceIds);
        $referenceIds = $this->ids($referenceIds);
        if (!$courseResourceIds && !$referenceIds) {
            return [];
        }

        $params = [];
        $conditions = [];
        if ($courseResourceIds) {
            $slots = SqlInList::placeholders($courseResourceIds, 'course_resource', $params);
            $conditions[] = 'course_resource_id IN (' . $slots . ')';
        }
        if ($referenceIds) {
            $slots = SqlInList::placeholders($referenceIds, 'reference', $params);
            $conditions[] = 'physical_reference_id IN (' . $slots . ')';
        }
        $rows = $this->db->createCommand(
            'SELECT id, retired_at, course_resource_id, physical_reference_id FROM publication_destinations WHERE '
            . implode(' OR ', $conditions) . ' ORDER BY id FOR UPDATE',
            $params
        )->queryAll();
        $ids = [];
        foreach ($rows as $row) {
            if (PublicationItemStatusReader::hasCurrentPointer($row)) {
                $ids[] = (int)$row['id'];
            }
        }
        return $ids;
    }

    private function ids(array $values)
    {
        $ids = [];
        foreach ($values as $value) {
            if (is_numeric($value) && (int)$value > 0) {
                $ids[] = (int)$value;
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }
}
