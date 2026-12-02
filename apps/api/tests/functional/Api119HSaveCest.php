<?php

require_once __DIR__ . '/../_support/Api109FunctionalCest.php';
require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';

use app\models\FacultySubmission;
use app\models\SubmissionNewResource;
use app\services\FacultyFolderGrouping;
use app\services\FacultySaveApplier;
use app\services\FacultySaveService;
use app\services\ItemClaimExpiryService;
use PHPUnit\Framework\Assert;

class Api119HSaveCest extends Api109FunctionalCest
{
    protected $prefix = 'test-api119h4b-';

    private $restoreConnection;
    private $originalLogger;
    private $logger;

    public function _before(FunctionalTester $I)
    {
        $this->restoreConnection = Api116B1CommittedConnection::swap();
        parent::_before($I);
        $this->originalLogger = \Yii::getLogger();
        $this->logger = new \yii\log\Logger();
        $this->logger->flushInterval = 0;
        \Yii::setLogger($this->logger);
        \Yii::$app->get('workflowNotificationQueue')->discard();
    }

    public function _after(FunctionalTester $I)
    {
        try {
            \Yii::setLogger($this->originalLogger);
            \Yii::$app->get('workflowNotificationQueue')->discard();
            parent::_after($I);
        } finally {
            if ($this->restoreConnection) {
                call_user_func($this->restoreConnection);
            }
        }
    }

    /** @dataProvider _serviceErrorCases */
    public function returnsPrecedenceAndOperationErrors(FunctionalTester $I, \Codeception\Example $example)
    {
        list($case, $status, $errorCode) = $example[0];
        $submissionId = $case === 'missing_submission' ? -100000 : $this->createSubmission($case);
        $db = \Yii::$app->db;
        $courseLocked = in_array($case, ['course_locked', 'locked_protected'], true);
        $protectedField = in_array($case, ['protected_field', 'locked_protected'], true);

        if ($courseLocked) {
            $db->createCommand()->update('faculty_submissions', [
                'is_locked' => 1,
                'locked_at' => '2026-11-30 12:00:00',
                'locked_by_staff_id' => 'synthetic-staff-id',
                'lock_reason' => 'Synthetic lock reason',
            ], ['submission_id' => $submissionId])->execute();
        } elseif ($case === 'not_editable') {
            $db->createCommand()->update('faculty_submissions', [
                'status' => FacultySubmission::STATUS_COMPLETE,
            ], ['submission_id' => $submissionId])->execute();
        }

        $payload = ['invalid' => true];
        if ($case === 'stale_root_reorder') {
            $payload = $this->payload([['op' => 'reorder_root', 'order' => []]]);
        } elseif ($case === 'missing_item') {
            $foreignSubmissionId = $this->createSubmission('foreign-item');
            $foreignId = $this->firstItemId($foreignSubmissionId);
            $payload = $this->payload([[
                'op' => 'change_item', 'kind' => 'new', 'id' => $foreignId, 'changes' => ['title' => 'Hidden item'],
            ]]);
        } elseif ($case === 'unknown_folder') {
            $unknownFolderId = (int)$db->createCommand(
                'SELECT COALESCE(MAX(folder_id), 0) + 100 FROM submission_folders'
            )->queryScalar();
            $payload = $this->payload([[
                'op' => 'create_item', 'client_key' => 'new-item', 'folder' => ['id' => $unknownFolderId],
                'data' => ['title' => 'Synthetic item', 'material_type' => 'book'],
            ]]);
        } elseif ($case === 'ambiguous_folder') {
            $folderId = $this->insertFolder($submissionId, 'Synthetic ambiguous', 1);
            $this->insertFolder($submissionId, 'Synthetic ambiguous', 2);
            $payload = $this->payload([[
                'op' => 'create_item', 'client_key' => 'new-item', 'folder' => ['id' => $folderId],
                'data' => ['title' => 'Synthetic item', 'material_type' => 'book'],
            ]]);
        } elseif ($case === 'reuse_content') {
            $payload = $this->payload([[
                'op' => 'change_item', 'kind' => 'reuse', 'id' => 1, 'changes' => ['title' => 'Synthetic edit'],
            ]]);
        }
        if ($protectedField) {
            $payload = $this->payload([]) + ['shibboleth_user_id' => 'test-protected-owner'];
        }

        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $payload);
        Assert::assertSame($status, $result['status_code']);
        if ($courseLocked) {
            Assert::assertSame([
                'success' => false,
                'error' => 'This submission is locked for processing and cannot be edited',
                'locked_at' => '2026-11-30 12:00:00',
                'locked_by' => 'synthetic-staff-id',
                'lock_reason' => 'Synthetic lock reason',
            ], $result['body']);
            return;
        }
        if ($case === 'protected_field') {
            Assert::assertSame([
                'error' => 'Ownership and course identity fields cannot be changed through update.',
            ], $result['body']);
            return;
        }
        if ($case === 'not_editable') {
            Assert::assertStringContainsString('complete', $result['body']['error']);
            return;
        }

        Assert::assertSame($errorCode, $result['body']['error_code']);
        Assert::assertArrayHasKey('message', $result['body']);
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $result['body']['reference']));
        Assert::assertSame(['error_code', 'message', 'reference'], array_keys($result['body']));
    }

    public function savesMixedOperationsOncePerExistingItemAndLeavesNoOpTimestampAlone(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('mixed');
        $primaryId = $this->firstItemId($submissionId);
        $notesId = $this->insertNewItem($submissionId, 'Synthetic notes item');
        $deletedId = $this->insertNewItem($submissionId, 'Synthetic deleted item');
        $db = \Yii::$app->db;
        $db->createCommand()->update('submission_new_resources', [
            'staff_corrections_json' => json_encode(['title' => 'Synthetic staff correction']),
        ], ['id' => $primaryId])->execute();

        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([
            ['op' => 'change_item', 'kind' => 'new', 'id' => $primaryId, 'changes' => ['title' => 'Updated synthetic title']],
            ['op' => 'change_item', 'kind' => 'new', 'id' => $notesId, 'changes' => ['faculty_notes' => 'Synthetic private note']],
            [
                'op' => 'create_item', 'client_key' => 'created-item', 'folder' => ['client_key' => 'new-folder'],
                'data' => ['title' => 'Synthetic created item', 'material_type' => 'book', 'is_reuse' => true],
            ],
            ['op' => 'move_item', 'kind' => 'new', 'id' => $primaryId, 'to_folder' => ['client_key' => 'new-folder']],
            ['op' => 'delete_item', 'kind' => 'new', 'id' => $deletedId],
            ['op' => 'create_folder', 'client_key' => 'new-folder', 'name' => 'Synthetic folder'],
            ['op' => 'reorder_folder', 'folder' => ['client_key' => 'new-folder'], 'order' => [
                ['item' => ['kind' => 'new', 'id' => $primaryId]],
                ['item' => ['client_key' => 'created-item']],
            ]],
        ], [
            'submission_notes' => null,
            'needed_by_date' => '2027-02-03',
            'course_title' => $this->prefix . 'updated course title',
        ]));

        Assert::assertArrayNotHasKey('status_code', $result);
        Assert::assertInstanceOf(FacultySubmission::class, $result['submission']);
        Assert::assertSame(['new-folder', 'created-item'], array_keys($result['created']));
        $folderId = $result['created']['new-folder'];
        $createdId = $result['created']['created-item'];
        $savedSubmission = FacultySubmission::findOne($submissionId);
        Assert::assertNull($savedSubmission->submission_notes);
        Assert::assertSame('2027-02-03', $savedSubmission->needed_by_date);
        Assert::assertSame($this->prefix . 'updated course title', $savedSubmission->course_title);

        $primary = $this->itemRow($primaryId);
        Assert::assertSame('Updated synthetic title', json_decode($primary['resource_data'], true)['title']);
        Assert::assertSame([], json_decode($primary['staff_corrections_json'], true));
        Assert::assertSame('Synthetic private note', $this->itemRow($notesId)['faculty_notes']);
        Assert::assertNull($this->itemRow($primaryId)['claimed_by']);
        Assert::assertNull($this->itemRow($primaryId)['locked_for_faculty_at']);
        Assert::assertNull($this->itemRow($deletedId));

        $grouping = $this->readGrouping($submissionId);
        $folder = $this->folderGroup($grouping, $folderId);
        Assert::assertSame([
            ['kind' => 'new', 'id' => $primaryId], ['kind' => 'new', 'id' => $createdId],
        ], $folder['items']);
        Assert::assertSame(0, (int)$this->itemRow($primaryId)['position_in_folder']);
        Assert::assertSame(1, (int)$this->itemRow($createdId)['position_in_folder']);
        Assert::assertSame(1, (int)$this->itemRow($createdId)['is_reuse']);
        Assert::assertSame([['kind' => 'new', 'id' => $notesId]], $grouping['root']);

        $primaryState = $this->state('new', $primaryId);
        Assert::assertSame(2, (int)$primaryState['draft_revision']);
        Assert::assertSame(2, (int)$primaryState['workflow_revision']);
        $createdState = $this->state('new', $createdId);
        Assert::assertSame(1, (int)$createdState['draft_revision']);
        Assert::assertSame(1, (int)$createdState['workflow_revision']);
        Assert::assertNull($this->state('new', $notesId));

        $events = $db->createCommand(
            'SELECT item_id, actor_username, actor_role, before_json, after_json FROM workflow_events '
            . 'WHERE submission_id = :id AND event_type = "faculty_item_changed" ORDER BY id',
            [':id' => $submissionId]
        )->queryAll();
        Assert::assertCount(2, $events);
        $byId = array_column($events, null, 'item_id');
        Assert::assertSame($this->prefix . 'faculty', $byId[$primaryId]['actor_username']);
        Assert::assertSame('faculty', $byId[$primaryId]['actor_role']);
        Assert::assertSame(['title'], json_decode($byId[$primaryId]['before_json'], true)['changed_fields']);
        Assert::assertSame('Synthetic staff correction', json_decode(
            $byId[$primaryId]['before_json'], true
        )['values']['title']['correction']);
        Assert::assertSame('Updated synthetic title', json_decode(
            $byId[$primaryId]['after_json'], true
        )['values']['title']['original']);
        Assert::assertSame(['faculty_notes'], json_decode($byId[$notesId]['after_json'], true)['changed_fields']);

        $reordered = $db->createCommand(
            'SELECT item_id, item_kind, actor_username, actor_role, before_json, after_json FROM workflow_events '
            . 'WHERE submission_id = :id AND event_type = "faculty_reordered"',
            [':id' => $submissionId]
        )->queryAll();
        Assert::assertCount(1, $reordered);
        Assert::assertNull($reordered[0]['item_id']);
        Assert::assertNull($reordered[0]['item_kind']);
        Assert::assertSame($this->prefix . 'faculty', $reordered[0]['actor_username']);
        Assert::assertSame('faculty', $reordered[0]['actor_role']);
        Assert::assertSame([[
            'folder_id' => $folderId,
            'items' => [['kind' => 'new', 'id' => $createdId], ['kind' => 'new', 'id' => $primaryId]],
        ]], json_decode($reordered[0]['before_json'], true)['folders']);
        Assert::assertSame([[
            'folder_id' => $folderId,
            'items' => [['kind' => 'new', 'id' => $primaryId], ['kind' => 'new', 'id' => $createdId]],
        ]], json_decode($reordered[0]['after_json'], true)['folders']);

        $staleTimestamp = '2001-01-01 00:00:00';
        $db->createCommand()->update('faculty_submissions', ['updated_at' => $staleTimestamp], [
            'submission_id' => $submissionId,
        ])->execute();
        $itemOnly = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([
            ['op' => 'change_item', 'kind' => 'new', 'id' => $notesId, 'changes' => ['faculty_notes' => 'Synthetic item-only note']],
        ]));
        Assert::assertArrayNotHasKey('status_code', $itemOnly);
        Assert::assertNotSame($staleTimestamp, $db->createCommand(
            'SELECT updated_at FROM faculty_submissions WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar());

        $db->createCommand()->update('faculty_submissions', ['updated_at' => $staleTimestamp], [
            'submission_id' => $submissionId,
        ])->execute();
        $noOp = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([], [
            'submission_notes' => null,
            'needed_by_date' => '2027-02-03',
            'course_title' => $this->prefix . 'updated course title',
        ]));
        Assert::assertArrayNotHasKey('status_code', $noOp);
        Assert::assertSame($staleTimestamp, $db->createCommand(
            'SELECT updated_at FROM faculty_submissions WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar());
    }

    public function rollsBackHeaderAndDueExpiryWhenTheItemConflicts(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('conflict-rollback');
        $itemId = $this->firstItemId($submissionId);
        $now = date('Y-m-d H:i:s');
        $dueAt = date('Y-m-d H:i:s', strtotime($now) - (ItemClaimExpiryService::hours() * 3600) - 60);
        $db = \Yii::$app->db;
        $db->createCommand()->update('submission_new_resources', [
            'claimed_by' => 'synthetic-expired-holder',
            'claimed_at' => $dueAt,
            'last_activity_at' => $dueAt,
            'item_status' => 'in_progress',
            'locked_for_faculty_at' => $now,
        ], ['id' => $itemId])->execute();
        $before = $db->createCommand(
            'SELECT submission_notes, updated_at FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $submissionId]
        )->queryOne();

        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([
            ['op' => 'change_item', 'kind' => 'new', 'id' => $itemId, 'changes' => ['title' => 'Should roll back']],
        ], ['submission_notes' => 'Should roll back too']));

        Assert::assertSame(409, $result['status_code']);
        Assert::assertSame('item_locked', $result['body']['error_code']);
        Assert::assertSame([[
            'kind' => 'new', 'id' => $itemId, 'title' => 'TST 101 test material', 'reason' => 'edit', 'lock' => 'finished',
        ]], $result['body']['conflicts']);
        Assert::assertStringNotContainsString('synthetic-expired-holder', json_encode($result['body']));
        Assert::assertSame($before, $db->createCommand(
            'SELECT submission_notes, updated_at FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $submissionId]
        )->queryOne());
        $item = $this->itemRow($itemId);
        Assert::assertSame('synthetic-expired-holder', $item['claimed_by']);
        Assert::assertSame($dueAt, $item['last_activity_at']);
        Assert::assertSame($now, $item['locked_for_faculty_at']);
        Assert::assertSame(0, $this->eventCount($submissionId, 'claim_expired'));
        Assert::assertSame(0, $this->eventCount($submissionId, 'faculty_item_changed'));
        Assert::assertSame(0, \Yii::$app->get('workflowNotificationQueue')->checkpoint());
    }

    /** @dataProvider _retryCases */
    public function retriesFromFreshContextAndRollsBackFailures(FunctionalTester $I, \Codeception\Example $example)
    {
        list($case, $expectedCalls) = $example[0];
        $submissionId = $this->createSubmission('retry-' . $case);
        $itemId = $this->firstItemId($submissionId);
        $original = json_decode($this->itemRow($itemId)['resource_data'], true)['title'];
        $failure = function () { return $this->deadlock(); };
        $applier = new class($case, $failure) extends FacultySaveApplier {
            public $calls = 0;
            private $case;
            private $failure;

            public function __construct($case, $failure)
            {
                $this->case = $case;
                $this->failure = $failure;
            }

            public function apply(SubmissionNewResource $item, array $changes)
            {
                $this->calls++;
                $result = parent::apply($item, $changes);
                if ($this->case === 'nonretryable') {
                    throw new \RuntimeException('Synthetic non-retryable failure.');
                }
                if ($this->case === 'three_deadlocks' || ($this->case === 'deadlock_then_success' && $this->calls === 1)) {
                    throw call_user_func($this->failure);
                }
                return $result;
            }
        };

        $service = new FacultySaveService(null, $applier);
        $logStart = count($this->logger->messages);
        if ($case === 'nonretryable') {
            try {
                $service->update($submissionId, ['username' => 'synthetic-faculty', 'role' => 'faculty'],
                    $this->changeTitlePayload($itemId));
                Assert::fail('Expected the non-retryable failure to propagate.');
            } catch (\RuntimeException $exception) {
                Assert::assertSame('Synthetic non-retryable failure.', $exception->getMessage());
            }
        } else {
            $result = $service->update($submissionId, ['username' => 'synthetic-faculty', 'role' => 'faculty'],
                $this->changeTitlePayload($itemId));
            if ($case === 'deadlock_then_success') {
                Assert::assertArrayNotHasKey('status_code', $result);
                Assert::assertSame('Retried synthetic title', json_decode(
                    $this->itemRow($itemId)['resource_data'], true
                )['title']);
                Assert::assertSame(2, (int)$this->state('new', $itemId)['draft_revision']);
                Assert::assertSame(1, $this->eventCount($submissionId, 'faculty_item_changed'));
            } else {
                Assert::assertSame(409, $result['status_code']);
                Assert::assertSame('save_contention', $result['body']['error_code']);
                Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $result['body']['reference']));
                Assert::assertSame(['error_code', 'message', 'reference'], array_keys($result['body']));
                $logs = array_slice($this->logger->messages, $logStart);
                Assert::assertTrue((bool)array_filter($logs, function ($entry) use ($result) {
                    return strpos($entry[0], $result['body']['reference']) !== false;
                }));
                Assert::assertSame($original, json_decode($this->itemRow($itemId)['resource_data'], true)['title']);
                Assert::assertNull($this->state('new', $itemId));
                Assert::assertSame(0, $this->eventCount($submissionId, 'faculty_item_changed'));
            }
        }

        if ($case === 'nonretryable') {
            Assert::assertSame($original, json_decode($this->itemRow($itemId)['resource_data'], true)['title']);
            Assert::assertNull($this->state('new', $itemId));
            Assert::assertSame(0, $this->eventCount($submissionId, 'faculty_item_changed'));
        }
        Assert::assertSame($expectedCalls, $applier->calls);
        Assert::assertSame(0, Api116B1CommittedConnection::level());
    }

    private function _serviceErrorCases()
    {
        return [
            'missing submission precedes parse' => [['missing_submission', 404, 'submission_not_found']],
            'course lock precedes parse' => [['course_locked', 423, null]],
            'noneditable status precedes parse' => [['not_editable', 400, null]],
            'ownership fields precede parse' => [['protected_field', 400, null]],
            'course lock precedes ownership fields' => [['locked_protected', 423, null]],
            'parser error envelope' => [['invalid_payload', 422, 'payload_format']],
            'root reorder with stale membership is refused' => [['stale_root_reorder', 409, 'order_stale']],
            'foreign item id maps to not found' => [['missing_item', 404, 'item_not_found']],
            'unknown folder maps to unprocessable' => [['unknown_folder', 422, 'unknown_folder']],
            'ambiguous target maps to conflict' => [['ambiguous_folder', 409, 'folder_ambiguous']],
            'legacy content is read only' => [['reuse_content', 422, 'item_read_only']],
        ];
    }

    private function _retryCases()
    {
        return [
            'deadlock retries and succeeds' => [['deadlock_then_success', 2]],
            'three deadlocks return contention' => [['three_deadlocks', 3]],
            'non-retryable error rolls back once' => [['nonretryable', 1]],
        ];
    }

    private function payload(array $operations, ?array $submission = null)
    {
        $payload = ['format' => 'faculty-save-operations-v1', 'operations' => $operations];
        if ($submission !== null) {
            $payload['submission'] = $submission;
        }
        return $payload;
    }

    private function changeTitlePayload($itemId)
    {
        return $this->payload([[
            'op' => 'change_item', 'kind' => 'new', 'id' => $itemId, 'changes' => ['title' => 'Retried synthetic title'],
        ]]);
    }

    private function insertNewItem($submissionId, $title)
    {
        \Yii::$app->db->createCommand()->insert('submission_new_resources', [
            'submission_id' => $submissionId,
            'resource_data' => json_encode(['title' => $title, 'materialType' => 'book']),
            'item_status' => 'pending',
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function insertFolder($submissionId, $name, $order)
    {
        \Yii::$app->db->createCommand()->insert('submission_folders', [
            'submission_id' => $submissionId, 'folder_name' => $name, 'display_order' => $order,
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function itemRow($id)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM submission_new_resources WHERE id = :id', [':id' => $id]
        )->queryOne() ?: null;
    }

    private function state($kind, $id)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM submission_publication_state WHERE item_kind = :kind AND item_id = :id',
            [':kind' => $kind, ':id' => $id]
        )->queryOne() ?: null;
    }

    private function eventCount($submissionId, $eventType)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE submission_id = :id AND event_type = :type',
            [':id' => $submissionId, ':type' => $eventType]
        )->queryScalar();
    }

    private function readGrouping($submissionId)
    {
        $db = \Yii::$app->db;
        $folders = $db->createCommand(
            'SELECT * FROM submission_folders WHERE submission_id = :id ORDER BY folder_id',
            [':id' => $submissionId]
        )->queryAll();
        $items = [];
        foreach ([
            'new' => 'submission_new_resources', 'reuse' => 'submission_reuse_resources',
        ] as $kind => $table) {
            $items[$kind] = $db->createCommand(
                'SELECT * FROM ' . $table . ' WHERE submission_id = :id ORDER BY id', [':id' => $submissionId]
            )->queryAll();
        }
        return (new FacultyFolderGrouping())->group($folders, $items);
    }

    private function folderGroup(array $grouping, $folderId)
    {
        foreach ($grouping['folders'] as $folder) {
            if ((int)$folder['folder_id'] === (int)$folderId) {
                return $folder;
            }
        }
        Assert::fail('Expected grouped folder ' . $folderId . '.');
    }

    private function deadlock()
    {
        $pdo = new \PDOException(
            'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'
        );
        $pdo->errorInfo = [
            '40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction',
        ];
        return \Yii::$app->db->getSchema()->convertException(
            $pdo, 'UPDATE submission_new_resources SET resource_data = resource_data'
        );
    }
}
