<?php

namespace app\services;

use Yii;
use app\models\CourseOfferings;
use app\models\CourseResources;

/** Copies only missing resource pairs from one locked offering to another. */
class CourseCopyForwardResourceCopier
{
    public function copy($sourceOfferingId, CourseOfferings $target)
    {
        $sourceRows = CourseResources::findBySql(
            'SELECT * FROM course_resources WHERE offering_id = :offering_id '
            . 'ORDER BY course_resource_id FOR UPDATE',
            [':offering_id' => $sourceOfferingId]
        )->all();
        $targetRows = CourseResources::findBySql(
            'SELECT * FROM course_resources WHERE offering_id = :offering_id '
            . 'ORDER BY course_resource_id FOR UPDATE',
            [':offering_id' => $target->offering_id]
        )->all();
        $existingResourceIds = array_fill_keys(array_map(function ($row) {
            return (string)$row->resource_id;
        }, $targetRows), true);
        $startVisibility = $target->start_date ? date('Y-m-d', strtotime($target->start_date)) : null;
        $endVisibility = $target->end_date ? date('Y-m-d', strtotime($target->end_date)) : null;

        foreach ($sourceRows as $source) {
            if (isset($existingResourceIds[(string)$source->resource_id])) {
                continue;
            }
            $resourceVisibility = (int)$source->use_resource_visibility === 1 || $source->start_visibility !== null ||
                $source->end_visibility !== null;
            $linkVisibility = (int)$source->use_primary_link_visibility === 1 ||
                $source->primary_link_start_visibility !== null || $source->primary_link_end_visibility !== null;
            Yii::$app->db->createCommand()->insert('course_resources', [
                'offering_id' => $target->offering_id,
                'resource_id' => $source->resource_id,
                'order' => $source->order ?? 999,
                'start_visibility' => $resourceVisibility ? $startVisibility : null,
                'end_visibility' => $resourceVisibility ? $endVisibility : null,
                'use_resource_visibility' => $resourceVisibility ? 1 : 0,
                'primary_link_start_visibility' => $linkVisibility ? $startVisibility : null,
                'primary_link_end_visibility' => $linkVisibility ? $endVisibility : null,
                'use_primary_link_visibility' => $linkVisibility ? 1 : 0,
            ])->execute();
            $existingResourceIds[(string)$source->resource_id] = true;
        }
    }
}
