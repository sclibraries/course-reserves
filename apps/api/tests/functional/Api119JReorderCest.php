<?php

require_once __DIR__ . '/../_support/Api109FunctionalCest.php';
require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api116AFixture.php';

use app\models\FacultySubmission;
use app\services\FacultyFolderGrouping;
use app\services\FacultySubmissionResponseBuilder;
use app\services\FlowRepository;
use app\services\ItemClaimListRepository;
use app\services\ItemClaimRepository;
use app\services\PublicationPolicy;
use app\services\FacultySaveService;
use app\services\ItemClaimExpiryService;
use PHPUnit\Framework\Assert;

class Api119JReorderCest extends Api109FunctionalCest
{
    protected $prefix = 'test-root-order-';

    private $restoreConnection;
    private $destinationFixtures;
    private $destinationIds = [];

    public function _before(FunctionalTester $I)
    {
        $this->destinationFixtures = null;
        $this->destinationIds = [];
        $this->restoreConnection = Api116B1CommittedConnection::swap();
        parent::_before($I);
    }

    public function _after(FunctionalTester $I)
    {
        try {
            if ($this->destinationIds) {
                \Yii::$app->db->createCommand()->delete('publication_attachments', [
                    'destination_id' => $this->destinationIds,
                ])->execute();
                \Yii::$app->db->createCommand()->delete('publication_destinations', [
                    'id' => $this->destinationIds,
                ])->execute();
            }
            parent::_after($I);
        } finally {
            try {
                if ($this->destinationFixtures) {
                    $this->destinationFixtures->cleanup();
                }
            } finally {
                if ($this->restoreConnection) {
                    call_user_func($this->restoreConnection);
                }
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
            'stale' => [409, 'order_stale', 'The submission order no longer matches its items.'],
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

    /** @dataProvider _rootReorderRefusals */
    public function refusesStaleRootOrdersAfterOtherOperations(FunctionalTester $I, \Codeception\Example $example)
    {
        $case = $example[0][0];
        $submissionId = $this->createSubmission('root-' . $case);
        $itemId = $this->firstItemId($submissionId);
        $operations = [];
        if ($case === 'missing_folder') {
            $this->insertSaveFolder($submissionId, $this->prefix . 'missing', 1);
            $order = [['item' => ['kind' => 'new', 'id' => $itemId]]];
        } elseif ($case === 'omitted_orphan') {
            $sourceId = $this->createSource($this->materialTypeId('book'));
            $this->insertSaveReuseItem($submissionId, $sourceId, $this->prefix . 'orphan', 0, 2);
            $order = [['item' => ['kind' => 'new', 'id' => $itemId]]];
        } elseif ($case === 'before_create') {
            $operations[] = [
                'op' => 'create_item', 'client_key' => 'created-root', 'folder' => null,
                'data' => ['title' => 'Synthetic created root', 'material_type' => 'book'],
            ];
            $order = [['item' => ['kind' => 'new', 'id' => $itemId]]];
        } else {
            $folderId = $this->insertSaveFolder($submissionId, $this->prefix . 'move-target', 1);
            $operations[] = ['op' => 'move_item', 'kind' => 'new', 'id' => $itemId, 'to_folder' => ['id' => $folderId]];
            $order = [
                ['folder' => ['id' => $folderId]],
                ['item' => ['kind' => 'new', 'id' => $itemId]],
            ];
        }
        $operations[] = ['op' => 'reorder_root', 'order' => $order];
        $before = $this->saveStateSnapshot($submissionId);
        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload($operations, ['course_title' => $this->prefix . 'must roll back']));

        Assert::assertSame(409, $result['status_code']);
        Assert::assertSame('order_stale', $result['body']['error_code']);
        Assert::assertSame('The submission order no longer matches its items.', $result['body']['message']);
        Assert::assertSame(['error_code', 'message', 'reference'], array_keys($result['body']));
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $result['body']['reference']));
        Assert::assertSame($before, $this->saveStateSnapshot($submissionId));
    }

    private function _rootReorderRefusals()
    {
        return [
            'missing folder from root order' => [['missing_folder']],
            'orphan-named reuse item omitted' => [['omitted_orphan']],
            'order stale after same-save create' => [['before_create']],
            'order stale after same-save move' => [['before_move']],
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

    public function reordersMixedRootAndChildrenAndReadsBackByTypedId(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('mixed-root');
        $db = \Yii::$app->db;
        $bookId = $this->materialTypeId('book');
        $sourceId = $this->createSource($bookId);
        $caseFolder = $this->insertSaveFolder($submissionId, $this->prefix . 'Case', 0);
        $variantFolder = $this->insertSaveFolder($submissionId, $this->prefix . 'case', 1);
        $duplicateLow = $this->insertSaveFolder($submissionId, $this->prefix . 'Shared', 2);
        $duplicateHigh = $this->insertSaveFolder($submissionId, $this->prefix . 'Shared', 3);

        $readyChild = $this->insertSaveNewItem($submissionId, $this->prefix . 'Case', 0, 74);
        $attachedChild = $this->insertSaveReuseItem($submissionId, $sourceId, $this->prefix . 'Case', 1, 73);
        $unchangedChild = $this->insertSaveNewItem($submissionId, $this->prefix . 'case', 0, 0);
        $staleVariantChild = $this->insertSaveNewItem($submissionId, $this->prefix . 'case', 9, 71);
        $duplicateChild = $this->insertSaveReuseItem($submissionId, $sourceId, $this->prefix . 'Shared', 8, 72);
        $lockedRoot = $this->firstItemId($submissionId);
        $orphanRoot = $this->insertSaveReuseItem($submissionId, $sourceId, $this->prefix . 'orphan', null, 50);
        $db->createCommand()->update('submission_new_resources', [
            'display_order' => 4, 'locked_for_faculty_at' => '2026-11-30 12:00:00',
        ], ['id' => $lockedRoot])->execute();
        $db->createCommand()->update('submission_new_resources', ['updated_at' => '2001-01-01 00:00:00'], [
            'id' => $unchangedChild,
        ])->execute();
        $this->makeManuallyReady($readyChild, $bookId);
        $this->attachSyntheticDestination($submissionId, 'reuse', $attachedChild);
        $db->createCommand()->update('faculty_submissions', ['updated_at' => '2001-01-01 00:00:00'], [
            'submission_id' => $submissionId,
        ])->execute();

        $attachmentBefore = $db->createCommand(
            'SELECT * FROM publication_attachments WHERE item_kind = "reuse" AND item_id = :id',
            [':id' => $attachedChild]
        )->queryOne();
        $destinationBefore = $db->createCommand(
            'SELECT d.* FROM publication_destinations d INNER JOIN publication_attachments a '
            . 'ON a.destination_id = d.id WHERE a.item_kind = "reuse" AND a.item_id = :id',
            [':id' => $attachedChild]
        )->queryOne();
        $attachedContentBefore = $this->itemRow('reuse', $attachedChild);
        $folderOrder = [
            ['item' => ['kind' => 'reuse', 'id' => $attachedChild]],
            ['item' => ['kind' => 'new', 'id' => $readyChild]],
        ];
        $rootOrder = [
            ['folder' => ['id' => $variantFolder]],
            ['item' => ['kind' => 'new', 'id' => $lockedRoot]],
            ['folder' => ['id' => $caseFolder]],
            ['folder' => ['id' => $duplicateHigh]],
            ['folder' => ['id' => $duplicateLow]],
            ['item' => ['kind' => 'reuse', 'id' => $orphanRoot]],
            ['item' => ['client_key' => 'created-root']],
        ];
        $actor = ['username' => $this->prefix . 'faculty', 'role' => 'faculty'];
        $result = (new FacultySaveService())->update($submissionId, $actor, $this->payload([
            [
                'op' => 'create_item', 'client_key' => 'created-root', 'folder' => null,
                'data' => ['title' => 'Synthetic created root', 'material_type' => 'book', 'is_reuse' => true],
            ],
            ['op' => 'reorder_folder', 'folder' => ['id' => $caseFolder], 'order' => $folderOrder],
            ['op' => 'reorder_root', 'order' => $rootOrder],
        ]));

        Assert::assertArrayNotHasKey('status_code', $result);
        $createdRoot = (int)$result['created']['created-root'];
        foreach ([$variantFolder => 0, $caseFolder => 2, $duplicateHigh => 3, $duplicateLow => 4] as $id => $rank) {
            Assert::assertSame($rank, (int)$this->folderRow($id)['display_order']);
        }
        $rootRow = $this->itemRow('new', $lockedRoot);
        Assert::assertSame(1, (int)$rootRow['display_order']);
        Assert::assertSame('2026-11-30 12:00:00', $rootRow['locked_for_faculty_at']);
        Assert::assertSame(5, (int)$this->itemRow('reuse', $orphanRoot)['display_order']);
        Assert::assertSame(2, (int)$this->itemRow('reuse', $attachedChild)['display_order']);
        Assert::assertSame(2, (int)$this->itemRow('new', $readyChild)['display_order']);
        Assert::assertSame(0, (int)$this->itemRow('new', $unchangedChild)['display_order']);
        Assert::assertSame('2001-01-01 00:00:00', $this->itemRow('new', $unchangedChild)['updated_at']);
        Assert::assertSame(0, (int)$this->itemRow('new', $staleVariantChild)['display_order']);
        Assert::assertSame(4, (int)$this->itemRow('reuse', $duplicateChild)['display_order']);
        Assert::assertSame(0, (int)$this->itemRow('reuse', $attachedChild)['position_in_folder']);
        Assert::assertSame(1, (int)$this->itemRow('new', $readyChild)['position_in_folder']);
        Assert::assertSame(0, (int)$this->itemRow('new', $unchangedChild)['position_in_folder']);
        Assert::assertSame(9, (int)$this->itemRow('new', $staleVariantChild)['position_in_folder']);
        Assert::assertSame(8, (int)$this->itemRow('reuse', $duplicateChild)['position_in_folder']);
        Assert::assertNull($this->itemState('new', $unchangedChild));
        Assert::assertSame(2, (int)$this->itemState('new', $readyChild)['draft_revision']);
        Assert::assertSame(1, (int)$this->itemState('new', $readyChild)['workflow_revision']);
        $readyState = $db->createCommand(
            'SELECT state, readiness_source, readiness_revision FROM submission_publication_state '
            . 'WHERE item_kind = "new" AND item_id = :id', [':id' => $readyChild]
        )->queryOne();
        Assert::assertSame('ready', $readyState['state']);
        Assert::assertSame('manual', $readyState['readiness_source']);
        Assert::assertSame(2, (int)$readyState['readiness_revision']);
        foreach ([['new', $lockedRoot], ['reuse', $orphanRoot], ['reuse', $attachedChild],
            ['new', $staleVariantChild], ['reuse', $duplicateChild]] as $item) {
            $state = $this->itemState($item[0], $item[1]);
            Assert::assertSame(2, (int)$state['draft_revision']);
            Assert::assertSame(1, (int)$state['workflow_revision']);
        }
        $createdState = $this->itemState('new', $createdRoot);
        Assert::assertSame(1, (int)$createdState['draft_revision']);
        Assert::assertSame(1, (int)$createdState['workflow_revision']);
        Assert::assertSame(1, (int)$db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE submission_id = :id AND event_type = "faculty_reordered"',
            [':id' => $submissionId]
        )->queryScalar());
        $event = $db->createCommand(
            'SELECT item_id, item_kind, before_json, after_json FROM workflow_events '
            . 'WHERE submission_id = :id AND event_type = "faculty_reordered"',
            [':id' => $submissionId]
        )->queryOne();
        Assert::assertNull($event['item_id']);
        Assert::assertNull($event['item_kind']);
        Assert::assertSame($attachedChild, json_decode($event['after_json'], true)['folders'][0]['items'][0]['id']);
        Assert::assertSame([
            ['kind' => 'folder', 'id' => $caseFolder],
            ['kind' => 'folder', 'id' => $variantFolder],
            ['kind' => 'folder', 'id' => $duplicateLow],
            ['kind' => 'folder', 'id' => $duplicateHigh],
            ['kind' => 'new', 'id' => $lockedRoot],
            ['kind' => 'reuse', 'id' => $orphanRoot],
            ['kind' => 'new', 'id' => $createdRoot],
        ], json_decode($event['before_json'], true)['root']);
        Assert::assertSame([
            ['kind' => 'folder', 'id' => $variantFolder],
            ['kind' => 'new', 'id' => $lockedRoot],
            ['kind' => 'folder', 'id' => $caseFolder],
            ['kind' => 'folder', 'id' => $duplicateHigh],
            ['kind' => 'folder', 'id' => $duplicateLow],
            ['kind' => 'reuse', 'id' => $orphanRoot],
            ['kind' => 'new', 'id' => $createdRoot],
        ], json_decode($event['after_json'], true)['root']);
        Assert::assertSame(0, (int)$db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE submission_id = :id AND event_type = "claim_expired"',
            [':id' => $submissionId]
        )->queryScalar());
        Assert::assertNotSame('2001-01-01 00:00:00', $db->createCommand(
            'SELECT updated_at FROM faculty_submissions WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar());
        $attachedContentAfter = $this->itemRow('reuse', $attachedChild);
        foreach (['display_order', 'position_in_folder', 'updated_at'] as $column) {
            unset($attachedContentBefore[$column], $attachedContentAfter[$column]);
        }
        Assert::assertSame($attachedContentBefore, $attachedContentAfter);
        Assert::assertSame($attachmentBefore, $db->createCommand(
            'SELECT * FROM publication_attachments WHERE item_kind = "reuse" AND item_id = :id',
            [':id' => $attachedChild]
        )->queryOne());
        Assert::assertSame($destinationBefore, $db->createCommand(
            'SELECT d.* FROM publication_destinations d INNER JOIN publication_attachments a '
            . 'ON a.destination_id = d.id WHERE a.item_kind = "reuse" AND a.item_id = :id',
            [':id' => $attachedChild]
        )->queryOne());

        $expected = [
            'folder:' . $variantFolder => ['display_order' => 0],
            'folder:' . $caseFolder => ['display_order' => 2],
            'folder:' . $duplicateHigh => ['display_order' => 3],
            'folder:' . $duplicateLow => ['display_order' => 4],
            'new:' . $lockedRoot => ['display_order' => 1, 'position' => null],
            'reuse:' . $orphanRoot => ['display_order' => 5, 'position' => null],
            'reuse:' . $attachedChild => ['display_order' => 2, 'position' => 0],
            'new:' . $readyChild => ['display_order' => 2, 'position' => 1],
            'new:' . $unchangedChild => ['display_order' => 0, 'position' => 0],
            'new:' . $staleVariantChild => ['display_order' => 0, 'position' => 9],
            'reuse:' . $duplicateChild => ['display_order' => 4, 'position' => 8],
            'new:' . $createdRoot => ['display_order' => 6, 'position' => null],
        ];
        $submission = FacultySubmission::findOne($submissionId);
        $builder = new FacultySubmissionResponseBuilder();
        $readbacks = [
            $builder->index([$submission], [['access' => 'owner']])[0],
            $builder->view($submission),
            $builder->saved($submission),
        ];
        foreach ($readbacks as $readback) {
            $this->assertRanks($this->facultyRanks($readback), $expected);
        }

        $queueRanks = [];
        foreach ((new ItemClaimListRepository())->queuePage('Fall 2027', null, 1, 5000) as $item) {
            $queueRanks[$item['kind'] . ':' . (int)$item['id']] = (int)$item['position'];
        }
        foreach ($expected as $key => $rank) {
            if (strpos($key, 'folder:') !== 0) {
                Assert::assertSame($rank['display_order'], $queueRanks[$key]);
            }
        }
        $detail = (new \app\controllers\SubmissionWorkflowController('submission-workflow', \Yii::$app))
            ->actionViewSubmission($submissionId);
        $staffExpected = $expected;
        foreach (array_keys($staffExpected) as $key) {
            if (strpos($key, 'folder:') === 0) {
                unset($staffExpected[$key]);
            }
        }
        $this->assertRanks($this->staffRanks($detail), $staffExpected);
    }

    public function unchangedRootSequenceLeavesSparseRanksAndStaleChildRanksAlone(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('root-no-op');
        $db = \Yii::$app->db;
        $folderOne = $this->insertSaveFolder($submissionId, $this->prefix . 'sparse-one', 4);
        $folderTwo = $this->insertSaveFolder($submissionId, $this->prefix . 'sparse-two', 9);
        $rootNew = $this->firstItemId($submissionId);
        $rootReuse = $this->insertSaveReuseItem(
            $submissionId, $this->createSource($this->materialTypeId('book')), $this->prefix . 'orphan-tie', 3, 20
        );
        $childId = $this->insertSaveNewItem($submissionId, $this->prefix . 'sparse-one', 8, 40);
        $db->createCommand()->update('submission_new_resources', [
            'display_order' => 20, 'updated_at' => '2001-01-01 00:00:00',
        ], ['id' => $rootNew])->execute();
        $db->createCommand()->update('faculty_submissions', ['updated_at' => '2001-01-01 00:00:00'], [
            'submission_id' => $submissionId,
        ])->execute();
        $before = $this->saveStateSnapshot($submissionId);
        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([['op' => 'reorder_root', 'order' => [
            ['folder' => ['id' => $folderOne]], ['folder' => ['id' => $folderTwo]],
            ['item' => ['kind' => 'new', 'id' => $rootNew]],
            ['item' => ['kind' => 'reuse', 'id' => $rootReuse]],
        ]]]));

        Assert::assertArrayNotHasKey('status_code', $result);
        Assert::assertSame(8, (int)$this->itemRow('new', $childId)['position_in_folder']);
        Assert::assertSame($before, $this->saveStateSnapshot($submissionId));
    }

    public function swapsEmptyFoldersAndReplayLeavesOnlyFolderRowsChanged(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('empty-root-swap');
        $db = \Yii::$app->db;
        $first = $this->insertSaveFolder($submissionId, $this->prefix . 'empty-first', 0);
        $second = $this->insertSaveFolder($submissionId, $this->prefix . 'empty-second', 1);
        $rootId = $this->firstItemId($submissionId);
        $sentinel = '2001-01-01 00:00:00';
        $db->createCommand()->update('submission_new_resources', [
            'display_order' => 2, 'updated_at' => $sentinel,
        ], ['id' => $rootId])->execute();
        $rootReuse = $this->insertSaveReuseItem(
            $submissionId, $this->createSource($this->materialTypeId('book')), $this->prefix . 'root-tie', null, 3
        );
        $db->createCommand()->update('submission_reuse_resources', ['created_at' => $sentinel], [
            'id' => $rootReuse,
        ])->execute();
        $db->createCommand()->update('faculty_submissions', ['updated_at' => $sentinel], [
            'submission_id' => $submissionId,
        ])->execute();
        $payload = $this->payload([['op' => 'reorder_root', 'order' => [
            ['folder' => ['id' => $second]], ['folder' => ['id' => $first]],
            ['item' => ['kind' => 'new', 'id' => $rootId]],
            ['item' => ['kind' => 'reuse', 'id' => $rootReuse]],
        ]]]);
        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $payload);

        Assert::assertArrayNotHasKey('status_code', $result);
        Assert::assertSame(1, (int)$this->folderRow($first)['display_order']);
        Assert::assertSame(0, (int)$this->folderRow($second)['display_order']);
        Assert::assertSame($sentinel, $this->itemRow('new', $rootId)['updated_at']);
        Assert::assertSame(2, (int)$this->itemRow('new', $rootId)['display_order']);
        Assert::assertSame($sentinel, $this->itemRow('reuse', $rootReuse)['created_at']);
        Assert::assertSame(3, (int)$this->itemRow('reuse', $rootReuse)['display_order']);
        Assert::assertNotSame($sentinel, $db->createCommand(
            'SELECT updated_at FROM faculty_submissions WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar());
        Assert::assertSame(1, (int)$db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE submission_id = :id AND event_type = "faculty_reordered"',
            [':id' => $submissionId]
        )->queryScalar());

        $db->createCommand()->update('faculty_submissions', ['updated_at' => $sentinel], [
            'submission_id' => $submissionId,
        ])->execute();
        $db->createCommand()->update('submission_new_resources', [
            'display_order' => 2, 'updated_at' => $sentinel,
        ], ['id' => $rootId])->execute();
        $db->createCommand()->update('submission_reuse_resources', [
            'display_order' => 2, 'created_at' => $sentinel,
        ], ['id' => $rootReuse])->execute();
        $beforeReplay = $this->saveStateSnapshot($submissionId);
        $replay = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $payload);
        Assert::assertArrayNotHasKey('status_code', $replay);
        Assert::assertSame($beforeReplay, $this->saveStateSnapshot($submissionId));
    }

    private function makeManuallyReady($itemId, $materialTypeId)
    {
        $db = \Yii::$app->db;
        $db->createCommand()->update('submission_new_resources', ['material_type_id' => $materialTypeId], [
            'id' => $itemId,
        ])->execute();
        $item = (new ItemClaimRepository())->find('new', $itemId);
        $mapping = (new FlowRepository())->mappedFlow($item['material_type_id']);
        $context = (new PublicationPolicy())->context($item, null, $mapping);
        $db->createCommand()->insert('submission_publication_state', [
            'item_kind' => 'new', 'item_id' => $itemId, 'submission_id' => $item['submission_id'],
            'state' => 'ready', 'draft_revision' => 1, 'workflow_revision' => 1,
            'readiness_source' => 'manual', 'readiness_reason' => 'Synthetic ready item',
            'readiness_revision' => 1, 'readiness_context_json' => json_encode($context),
        ])->execute();
    }

    private function attachSyntheticDestination($submissionId, $kind, $itemId)
    {
        $this->destinationFixtures = new Api116AFixture($this->prefix . 'destination-');
        $offeringId = $this->destinationFixtures->createOffering('attached-item');
        $db = \Yii::$app->db;
        $db->createCommand()->update('faculty_submissions', ['offering_id' => $offeringId], [
            'submission_id' => $submissionId,
        ])->execute();
        $pointer = $this->destinationFixtures->createElectronicDestination($offeringId, 'root-reorder');
        $db->createCommand()->insert('publication_destinations', [
            'destination_kind' => 'electronic', 'course_resource_id' => $pointer['course_resource_id'],
            'offering_id' => $offeringId, 'origin_offering_id' => $offeringId,
            'ownership_source' => 'none',
        ])->execute();
        $destinationId = (int)$db->getLastInsertID();
        $this->destinationIds[] = $destinationId;
        $db->createCommand()->insert('publication_attachments', [
            'destination_id' => $destinationId, 'item_kind' => $kind, 'item_id' => $itemId,
            'attached_snapshot_json' => '{"destination_kind":"electronic","name":"Synthetic attached destination"}',
            'live' => 1,
        ])->execute();
    }

    private function facultyRanks(array $response)
    {
        $ranks = [];
        foreach ($response['folders'] as $folder) {
            $ranks['folder:' . (int)$folder['folder_id']] = ['display_order' => (int)$folder['display_order']];
            foreach ($folder['items'] as $item) {
                $this->addRank($ranks, $item['kind'], $item, 'position');
            }
        }
        foreach ($response['unfoldered_items'] as $item) {
            $this->addRank($ranks, $item['kind'], $item, 'position');
        }
        return $ranks;
    }

    private function staffRanks(array $detail)
    {
        $ranks = [];
        foreach (['newResources' => 'new', 'reuseResources' => 'reuse'] as $collection => $kind) {
            foreach ($detail[$collection] as $item) {
                $this->addRank($ranks, $kind, $item, 'position_in_folder');
            }
        }
        return $ranks;
    }

    private function addRank(array &$ranks, $kind, array $item, $positionField)
    {
        $ranks[$kind . ':' . (int)$item['id']] = [
            'display_order' => $item['display_order'] === null ? null : (int)$item['display_order'],
            'position' => $item[$positionField] === null ? null : (int)$item[$positionField],
        ];
    }

    private function assertRanks(array $actual, array $expected)
    {
        foreach ($expected as $key => $rank) {
            Assert::assertSame($rank, $actual[$key] ?? null, $key);
        }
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
        )->queryOne() ?: null;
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
