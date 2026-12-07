<?php

namespace app\services;

use Yii;

/** Blocks link changes while any current published destination belongs to a submission item. */
class SubmissionPublishedItemsGuard
{
    public function blocks($submissionId)
    {
        $items = [];
        foreach (['new' => 'submission_new_resources', 'reuse' => 'submission_reuse_resources'] as $kind => $table) {
            $ids = Yii::$app->db->createCommand(
                'SELECT id FROM ' . $table . ' WHERE submission_id = :submission_id ORDER BY id FOR UPDATE',
                [':submission_id' => (int)$submissionId]
            )->queryColumn();
            foreach ($ids as $id) {
                $items[] = ['kind' => $kind, 'id' => (int)$id];
            }
        }

        return (new PublicationItemStatusReader())->forItems($items, true) !== [];
    }
}
