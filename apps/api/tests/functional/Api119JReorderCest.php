<?php

require_once __DIR__ . '/../_support/Api109FunctionalCest.php';
require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';

use app\services\FacultyFolderGrouping;
use app\services\FacultySaveService;
use app\services\ItemClaimExpiryService;
use PHPUnit\Framework\Assert;

class Api119JReorderCest extends Api109FunctionalCest
{
    protected $prefix = 'test-api119j1-';

    private $restoreConnection;

    public function _before(FunctionalTester $I)
    {
        $this->restoreConnection = Api116B1CommittedConnection::swap();
        parent::_before($I);
    }

    public function _after(FunctionalTester $I)
    {
        try {
            parent::_after($I);
        } finally {
            if ($this->restoreConnection) {
                call_user_func($this->restoreConnection);
            }
        }
    }

    /** @dataProvider _folderReorderRefusals */
    public function refusesStaleAndInvalidFolderOrders(FunctionalTester $I, \Codeception\Example $example)
    {
        $case = $example[0][0];
        $submissionId = $this->createSubmission($case);
        $folderName = $this->prefix . 'target';
        $operations = [];
        $foreignFolderId = null;

        if ($case === 'stale') {
            $folderId = $this->insertSaveFolder($submissionId, $folderName, 1);
            $existingId = $this->insertSaveNewItem($submissionId, $folderName, 1, 1);
            $movedId = $this->firstItemId($submissionId);
            $operations[] = ['op' => 'move_item', 'kind' => 'new', 'id' => $movedId, 'to_folder' => ['id' => $folderId]];
            $order = [['item' => ['kind' => 'new', 'id' => $existingId]]];
        } elseif ($case === 'missing') {
            $folderId = (int)\Yii::$app->db->createCommand(
                'SELECT COALESCE(MAX(folder_id), 0) + 100 FROM submission_folders'
            )->queryScalar();
            $order = [];
        } elseif ($case === 'foreign') {
            $foreignSubmission = $this->createSubmission('foreign');
            $foreignFolderId = $this->insertSaveFolder($foreignSubmission, $folderName, 1);
            $folderId = $foreignFolderId;
            $order = [];
        } elseif ($case === 'ambiguous_populated') {
            $folderId = $this->insertSaveFolder($submissionId, $folderName, 1);
            $this->insertSaveFolder($submissionId, $folderName, 2);
            $itemId = $this->insertSaveNewItem($submissionId, $folderName, 0, 1);
            $order = [['item' => ['kind' => 'new', 'id' => $itemId]]];
        } else {
            $folderId = $this->insertSaveFolder($submissionId, $folderName, 1);
            $this->insertSaveFolder($submissionId, $folderName, 2);
            $order = [];
        }

        $operations[] = ['op' => 'reorder_folder', 'folder' => ['id' => $folderId], 'order' => $order];
        $before = $this->saveStateSnapshot($submissionId);
        $foreignBefore = $foreignFolderId === null ? null : $this->folderRow($foreignFolderId);
        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload($operations, ['course_title' => $this->prefix . 'should roll back']));

        $expected = [
            'stale' => [409, 'order_stale', 'The folder order no longer matches its items.'],
            'missing' => [422, 'unknown_folder', 'The requested folder was not found.'],
            'foreign' => [422, 'unknown_folder', 'The requested folder was not found.'],
            'ambiguous_populated' => [409, 'folder_ambiguous', 'The requested folder name is ambiguous.'],
            'ambiguous_empty' => [409, 'folder_ambiguous', 'The requested folder name is ambiguous.'],
        ][$case];
        Assert::assertSame($expected[0], $result['status_code']);
        Assert::assertSame($expected[1], $result['body']['error_code']);
        Assert::assertSame($expected[2], $result['body']['message']);
        Assert::assertSame(['error_code', 'message', 'reference'], array_keys($result['body']));
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $result['body']['reference']));
        Assert::assertSame($before, $this->saveStateSnapshot($submissionId));
        if ($foreignBefore !== null) {
            Assert::assertSame($foreignBefore, $this->folderRow($foreignFolderId));
        }
    }

    private function _folderReorderRefusals()
    {
        return [
            'member moved by this save is stale' => [['stale']],
            'missing folder' => [['missing']],
            'foreign folder' => [['foreign']],
            'ambiguous populated folder even on a no-op' => [['ambiguous_populated']],
            'ambiguous empty folder even on an empty order' => [['ambiguous_empty']],
        ];
    }

    public function reordersTypedLegacyAndLockedChildrenAndReplayIsANoOp(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('success');
        $db = \Yii::$app->db;
        $folderName = $this->prefix . 'Target';
        $folderId = $this->insertSaveFolder($submissionId, $folderName, 1);
        $this->insertSaveFolder($submissionId, strtolower($folderName), 2);
        $sourceId = $this->createSource($this->materialTypeId('book'));
        $reuseId = $this->insertSaveReuseItem($submissionId, $sourceId, $folderName, 1, 10);
        $dueAt = date('Y-m-d H:i:s', time() - ItemClaimExpiryService::hours() * 3600 - 60);
        $db->createCommand()->update('submission_reuse_resources', [
            'claimed_by' => $this->prefix . 'staff', 'claimed_at' => $dueAt,
            'last_activity_at' => $dueAt, 'item_status' => 'in_progress',
        ], ['id' => $reuseId])->execute();
        $lockedId = $this->insertSaveNewItem($submissionId, $folderName, 2, 20);
        $historicalId = $this->insertHistoricalNewItem($submissionId, $sourceId, $folderName, 3, 30);
        $latch = '2026-11-30 12:00:00';
        $db->createCommand()->update('submission_new_resources', [
            'locked_for_faculty_at' => $latch,
        ], ['id' => $lockedId])->execute();
        $db->createCommand()->update('faculty_submissions', ['updated_at' => '2001-01-01 00:00:00'], [
            'submission_id' => $submissionId,
        ])->execute();
        $beforeRows = [
            'reuse' => $this->itemRow('reuse', $reuseId),
            'locked' => $this->itemRow('new', $lockedId),
            'historical' => $this->itemRow('new', $historicalId),
        ];
        $order = [
            ['item' => ['kind' => 'new', 'id' => $historicalId]],
            ['item' => ['kind' => 'new', 'id' => $lockedId]],
            ['item' => ['kind' => 'reuse', 'id' => $reuseId]],
        ];
        $actor = ['username' => $this->prefix . 'faculty', 'role' => 'faculty'];
        $payload = $this->payload([[
            'op' => 'reorder_folder', 'folder' => ['id' => $folderId], 'order' => $order,
        ]]);
        $result = (new FacultySaveService())->update($submissionId, $actor, $payload);

        Assert::assertArrayNotHasKey('status_code', $result);
        $afterRows = [
            'reuse' => $this->itemRow('reuse', $reuseId),
            'locked' => $this->itemRow('new', $lockedId),
            'historical' => $this->itemRow('new', $historicalId),
        ];
        foreach (['historical' => 0, 'locked' => 1, 'reuse' => 2] as $label => $position) {
            Assert::assertSame($position, (int)$afterRows[$label]['position_in_folder']);
            $before = $beforeRows[$label];
            $after = $afterRows[$label];
            unset($before['position_in_folder'], $after['position_in_folder'], $before['updated_at'], $after['updated_at']);
            Assert::assertSame($before, $after);
        }
        Assert::assertSame($dueAt, $afterRows['reuse']['claimed_at']);
        Assert::assertSame($latch, $afterRows['locked']['locked_for_faculty_at']);
        Assert::assertNull($afterRows['historical']['source_snapshot_json']);
        $grouping = (new FacultyFolderGrouping())->group(
            $db->createCommand('SELECT * FROM submission_folders WHERE submission_id = :id', [
                ':id' => $submissionId,
            ])->queryAll(),
            [
                'new' => $db->createCommand('SELECT * FROM submission_new_resources WHERE submission_id = :id', [
                    ':id' => $submissionId,
                ])->queryAll(),
                'reuse' => $db->createCommand('SELECT * FROM submission_reuse_resources WHERE submission_id = :id', [
                    ':id' => $submissionId,
                ])->queryAll(),
            ]
        );
        Assert::assertSame([
            ['kind' => 'new', 'id' => $historicalId],
            ['kind' => 'new', 'id' => $lockedId],
            ['kind' => 'reuse', 'id' => $reuseId],
        ], $grouping['folders'][0]['items']);
        Assert::assertNotSame('2001-01-01 00:00:00', $db->createCommand(
            'SELECT updated_at FROM faculty_submissions WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar());
        foreach ([['new', $historicalId], ['new', $lockedId], ['reuse', $reuseId]] as $item) {
            $state = $this->itemState($item[0], $item[1]);
            Assert::assertSame(2, (int)$state['draft_revision']);
            Assert::assertSame(1, (int)$state['workflow_revision']);
        }

        $events = $db->createCommand(
            'SELECT item_id, item_kind, actor_username, actor_role, before_json, after_json FROM workflow_events '
            . 'WHERE submission_id = :id AND event_type = "faculty_reordered"',
            [':id' => $submissionId]
        )->queryAll();
        Assert::assertCount(1, $events);
        Assert::assertSame(0, (int)$db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE submission_id = :id AND event_type = "claim_expired"',
            [':id' => $submissionId]
        )->queryScalar());
        Assert::assertNull($events[0]['item_id']);
        Assert::assertNull($events[0]['item_kind']);
        Assert::assertSame($actor['username'], $events[0]['actor_username']);
        Assert::assertSame($actor['role'], $events[0]['actor_role']);
        Assert::assertSame([[
            'folder_id' => $folderId,
            'items' => [
                ['kind' => 'reuse', 'id' => $reuseId],
                ['kind' => 'new', 'id' => $lockedId],
                ['kind' => 'new', 'id' => $historicalId],
            ],
        ]], json_decode($events[0]['before_json'], true)['folders']);
        Assert::assertSame([[
            'folder_id' => $folderId,
            'items' => [
                ['kind' => 'new', 'id' => $historicalId],
                ['kind' => 'new', 'id' => $lockedId],
                ['kind' => 'reuse', 'id' => $reuseId],
            ],
        ]], json_decode($events[0]['after_json'], true)['folders']);

        $sentinel = '2001-01-01 00:00:00';
        $db->createCommand()->update('faculty_submissions', ['updated_at' => $sentinel], [
            'submission_id' => $submissionId,
        ])->execute();
        $db->createCommand()->update('submission_new_resources', ['updated_at' => $sentinel], [
            'submission_id' => $submissionId,
        ])->execute();
        $db->createCommand()->update('submission_reuse_resources', ['created_at' => $sentinel], [
            'submission_id' => $submissionId,
        ])->execute();
        $beforeReplay = $this->saveStateSnapshot($submissionId);
        $replay = (new FacultySaveService())->update($submissionId, $actor, $payload);
        Assert::assertArrayNotHasKey('status_code', $replay);
        Assert::assertSame($beforeReplay, $this->saveStateSnapshot($submissionId));
    }

    private function insertHistoricalNewItem($submissionId, $sourceId, $folderName, $position, $order)
    {
        \Yii::$app->db->createCommand()->insert('submission_new_resources', [
            'submission_id' => $submissionId,
            'resource_data' => json_encode(['title' => $this->prefix . 'historical item', 'materialType' => 'book']),
            'source_resource_id' => $sourceId,
            'source_snapshot_json' => null,
            'folder_name' => $folderName,
            'position_in_folder' => $position,
            'display_order' => $order,
            'item_status' => 'pending',
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function itemRow($kind, $id)
    {
        $table = $kind === 'new' ? 'submission_new_resources' : 'submission_reuse_resources';
        return \Yii::$app->db->createCommand(
            'SELECT * FROM ' . $table . ' WHERE id = :id', [':id' => $id]
        )->queryOne();
    }

    private function firstItemId($submissionId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT id FROM submission_new_resources WHERE submission_id = :id ORDER BY id LIMIT 1',
            [':id' => $submissionId]
        )->queryScalar();
    }

    private function folderRow($id)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM submission_folders WHERE folder_id = :id', [':id' => $id]
        )->queryOne();
    }

    private function itemState($kind, $id)
    {
        return \Yii::$app->db->createCommand(
            'SELECT draft_revision, workflow_revision FROM submission_publication_state '
            . 'WHERE item_kind = :kind AND item_id = :id',
            [':kind' => $kind, ':id' => $id]
        )->queryOne();
    }

    private function payload(array $operations, ?array $submission = null)
    {
        $payload = ['format' => 'faculty-save-operations-v1', 'operations' => $operations];
        if ($submission !== null) {
            $payload['submission'] = $submission;
        }
        return $payload;
    }
}
