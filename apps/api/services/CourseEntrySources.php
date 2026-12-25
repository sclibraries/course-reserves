<?php

namespace app\services;

use Yii;

/**
 * Records source resources against course entries.
 *
 * Callers must lock the offering, then the source and any other resources in ascending id order, inside a deadlock
 * retry. This table follows course_resources in the lock order.
 */
class CourseEntrySources
{
    public function record($courseResourceId, $sourceResourceId)
    {
        PublicationItemStatusReader::requireTransaction();
        $sourceResourceId = SourceResourceId::canonical($sourceResourceId);
        if ($sourceResourceId === null) {
            throw new \InvalidArgumentException('Source resource id is not canonical.');
        }

        $db = Yii::$app->db;
        $entry = $db->createCommand(
            'SELECT offering_id FROM course_resources WHERE course_resource_id = :course_resource_id FOR UPDATE',
            [':course_resource_id' => $courseResourceId]
        )->queryOne();
        if ($entry === false) {
            throw new \LogicException('Course resource entry does not exist.');
        }

        $existingCourseResourceId = $this->recordedEntryId($entry['offering_id'], $sourceResourceId);
        if ($existingCourseResourceId !== null && $existingCourseResourceId === (int)$courseResourceId) {
            return;
        }

        $db->createCommand()->insert('course_resource_sources', [
            'offering_id' => $entry['offering_id'],
            'source_resource_id' => $sourceResourceId,
            'course_resource_id' => $courseResourceId,
        ])->execute();
    }

    /** Finds a destination for an item with no live registry binding. */
    public function find($offeringId, $sourceResourceId)
    {
        PublicationItemStatusReader::requireTransaction();
        $sourceResourceId = SourceResourceId::canonical($sourceResourceId);
        if ($sourceResourceId === null) {
            return null;
        }

        $db = Yii::$app->db;
        $courseResourceId = $db->createCommand(
            'SELECT course_resource_id FROM course_resources '
            . 'WHERE offering_id = :offering_id AND resource_id = :source_resource_id '
            . 'FOR UPDATE',
            [':offering_id' => $offeringId, ':source_resource_id' => $sourceResourceId]
        )->queryScalar();
        if ($courseResourceId !== false) {
            return (int)$courseResourceId;
        }

        return $this->recordedEntryId($offeringId, $sourceResourceId);
    }

    private function recordedEntryId($offeringId, $sourceResourceId): ?int
    {
        $courseResourceId = Yii::$app->db->createCommand(
            'SELECT course_resource_id FROM course_resource_sources '
            . 'WHERE offering_id = :offering_id AND source_resource_id = :source_resource_id FOR UPDATE',
            [':offering_id' => $offeringId, ':source_resource_id' => $sourceResourceId]
        )->queryScalar();
        return $courseResourceId === false ? null : (int)$courseResourceId;
    }
}
