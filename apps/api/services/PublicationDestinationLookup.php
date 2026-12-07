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
        $resourceId = PublicationDestinationLock::positiveId($resourceId);
        if ($resourceId === null) {
            return [];
        }
        $courseResourceIds = $this->db->createCommand(
            'SELECT course_resource_id FROM course_resources WHERE resource_id = :id '
            . 'ORDER BY course_resource_id FOR UPDATE',
            [':id' => $resourceId]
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

    public function discoverFolder($folderId)
    {
        return $this->folderRows($folderId, false);
    }

    public function forFolder($folderId)
    {
        return $this->folderRows($folderId, true);
    }

    public function discoverMaterialType($materialTypeId)
    {
        return $this->materialTypeRows($materialTypeId, false);
    }

    public function forMaterialType($materialTypeId)
    {
        return $this->materialTypeRows($materialTypeId, true);
    }

    private function folderRows($folderId, $locking)
    {
        if ($folderId === null) {
            return $this->emptyRows();
        }
        $suffix = $locking ? ' FOR UPDATE' : '';
        $resourceIds = $this->db->createCommand(
            'SELECT r.resource_id FROM resources r WHERE r.folder_id = :id '
            . 'AND EXISTS (SELECT 1 FROM course_resources cr WHERE cr.resource_id = r.resource_id '
            . 'AND ' . $this->noFolderCondition('cr') . ') ORDER BY r.resource_id' . $suffix,
            [':id' => $folderId]
        )->queryColumn();

        $conditions = ['folder_id = :folder_id'];
        $params = [':folder_id' => $folderId];
        if ($resourceIds) {
            $slots = SqlInList::placeholders($resourceIds, 'resource', $params);
            $conditions[] = '(' . $this->noFolderCondition() . ' AND resource_id IN (' . $slots . '))';
        }
        $courseRows = $this->db->createCommand(
            'SELECT course_resource_id, resource_id, offering_id FROM course_resources WHERE '
            . implode(' OR ', $conditions) . ' ORDER BY course_resource_id' . $suffix,
            $params
        )->queryAll();
        $physicalRows = $this->db->createCommand(
            'SELECT reference_id, offering_id FROM physical_resource_references WHERE folder_id = :id '
            . 'ORDER BY reference_id' . $suffix,
            [':id' => $folderId]
        )->queryAll();

        return $this->rowsResult($resourceIds, $courseRows, $physicalRows, $locking);
    }

    private function materialTypeRows($materialTypeId, $locking)
    {
        if ($materialTypeId === null) {
            return $this->emptyRows();
        }
        $suffix = $locking ? ' FOR UPDATE' : '';
        $resourceIds = $this->db->createCommand(
            'SELECT resource_id FROM resources WHERE material_type_id = :id ORDER BY resource_id' . $suffix,
            [':id' => $materialTypeId]
        )->queryColumn();
        $courseRows = [];
        if ($resourceIds) {
            $params = [];
            $slots = SqlInList::placeholders($resourceIds, 'resource', $params);
            $courseRows = $this->db->createCommand(
                'SELECT course_resource_id, resource_id, offering_id FROM course_resources WHERE resource_id IN ('
                . $slots . ') ORDER BY course_resource_id' . $suffix,
                $params
            )->queryAll();
        }

        return $this->rowsResult($resourceIds, $courseRows, [], $locking);
    }

    private function rowsResult(array $resourceIds, array $courseRows, array $physicalRows, $locking)
    {
        $courseResourceIds = [];
        $offeringIds = [];
        foreach ($courseRows as $row) {
            $courseResourceIds[] = $row['course_resource_id'];
            $offeringIds[] = $row['offering_id'];
        }
        $referenceIds = [];
        foreach ($physicalRows as $row) {
            $referenceIds[] = $row['reference_id'];
            $offeringIds[] = $row['offering_id'];
        }

        return [
            'offering_ids' => PublicationDestinationLock::ids($offeringIds),
            'resource_ids' => PublicationDestinationLock::ids($resourceIds),
            'course_resource_ids' => PublicationDestinationLock::ids($courseResourceIds),
            'physical_reference_ids' => PublicationDestinationLock::ids($referenceIds),
            'destination_ids' => $locking
                ? $this->destinationIds($courseResourceIds, $referenceIds) : [],
        ];
    }

    private function emptyRows()
    {
        return [
            'offering_ids' => [],
            'resource_ids' => [],
            'course_resource_ids' => [],
            'physical_reference_ids' => [],
            'destination_ids' => [],
        ];
    }

    private function noFolderCondition($alias = null)
    {
        $column = $alias === null ? 'folder_id' : $alias . '.folder_id';
        return '(' . $column . ' IS NULL OR ' . $column . ' = 0)';
    }

    private function destinationIds(array $courseResourceIds, array $referenceIds)
    {
        $courseResourceIds = PublicationDestinationLock::ids($courseResourceIds);
        $referenceIds = PublicationDestinationLock::ids($referenceIds);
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

}
