<?php

namespace app\services;

use Yii;

/** Blocks link changes while any current published destination belongs to a submission item. */
class SubmissionPublishedItemsGuard
{
    public function itemsForSubmission($submissionId)
    {
        $items = [];
        $hasMaterializedMarker = false;
        $markers = [
            'materialized_resource_id',
            'materialized_course_resource_id',
            'materialized_physical_reference_id',
            'materialized_at',
        ];
        foreach (['new' => 'submission_new_resources', 'reuse' => 'submission_reuse_resources'] as $kind => $table) {
            $rows = Yii::$app->db->createCommand(
                'SELECT id, ' . implode(', ', $markers) . ' FROM ' . $table
                . ' WHERE submission_id = :submission_id ORDER BY id FOR UPDATE',
                [':submission_id' => (int)$submissionId]
            )->queryAll();
            foreach ($rows as $row) {
                $items[] = ['kind' => $kind, 'id' => (int)$row['id']];
                foreach ($markers as $marker) {
                    if ($row[$marker] !== null) {
                        $hasMaterializedMarker = true;
                        break;
                    }
                }
            }
        }

        return ['items' => $items, 'has_materialized_marker' => $hasMaterializedMarker];
    }

    public function blocks(array $items)
    {
        return (new PublicationItemStatusReader())->forItems($items, true) !== [];
    }
}
