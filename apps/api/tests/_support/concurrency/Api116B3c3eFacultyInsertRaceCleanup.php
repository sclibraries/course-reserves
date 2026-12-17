<?php

use PHPUnit\Framework\Assert;

trait Api116B3c3eFacultyInsertRaceCleanup
{
    private function cleanupOwnerSubmissions($ownerId)
    {
        $db = \Yii::$app->db;
        $ids = array_map('intval', $db->createCommand(
            'SELECT submission_id FROM faculty_submissions WHERE shibboleth_user_id = :owner',
            [':owner' => $ownerId]
        )->queryColumn());
        foreach ($ids as $id) {
            TestSubmissionFixture::deleteApi116ARowsForSubmission($id);
            $newIds = $db->createCommand(
                'SELECT id FROM submission_new_resources WHERE submission_id = :id', [':id' => $id]
            )->queryColumn();
            $reuseIds = $db->createCommand(
                'SELECT id FROM submission_reuse_resources WHERE submission_id = :id', [':id' => $id]
            )->queryColumn();
            foreach ([
                ['item_flow_runs', ['item_kind' => 'new', 'item_id' => $newIds]],
                ['item_flow_runs', ['item_kind' => 'reuse', 'item_id' => $reuseIds]],
                ['submission_publication_state', ['submission_id' => $id]],
                ['workflow_events', ['submission_id' => $id]],
                ['submission_communications', ['submission_id' => $id]],
                ['submission_workflow_assignments', ['submission_id' => $id]],
                ['submission_metadata', ['submission_id' => $id]],
                ['submission_new_resources', ['submission_id' => $id]],
                ['submission_reuse_resources', ['submission_id' => $id]],
                ['submission_folders', ['submission_id' => $id]],
            ] as list($table, $condition)) {
                if (isset($condition['item_id']) && !$condition['item_id']) {
                    continue;
                }
                $db->createCommand()->delete($table, $condition)->execute();
            }
            $db->createCommand()->delete('faculty_submissions', ['submission_id' => $id])->execute();
            foreach ([
                'submission_publication_state', 'workflow_events', 'submission_communications',
                'submission_workflow_assignments', 'submission_metadata', 'submission_new_resources',
                'submission_reuse_resources', 'submission_folders',
            ] as $table) {
                Assert::assertSame(0, (int)$db->createCommand(
                    'SELECT COUNT(*) FROM `' . $table . '` WHERE submission_id = :id', [':id' => $id]
                )->queryScalar(), 'Child rows remain after worker cleanup in ' . $table . '.');
            }
        }
        Assert::assertSame(0, (int)$db->createCommand(
            'SELECT COUNT(*) FROM faculty_submissions WHERE shibboleth_user_id = :owner',
            [':owner' => $ownerId]
        )->queryScalar(), 'Synthetic owner submission remains after worker cleanup.');
    }
}
