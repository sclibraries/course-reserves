<?php

require_once __DIR__ . '/../_support/Api109FunctionalCest.php';
require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../../services/ItemClaimExpiryService.php';

use app\services\FacultyItemLockConflict;
use app\services\FacultySaveContext;
use app\services\FacultySaveOperations;
use app\services\ItemClaimExpiryService;
use app\services\ItemClaimRepository;
use app\services\NullWorkflowNotifier;
use app\services\WorkflowEventLog;
use PHPUnit\Framework\Assert;

class Api119HLockConflictCest extends Api109FunctionalCest
{
    protected $prefix = 'test-api119h4a-';

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        \Yii::$app->get('workflowNotificationQueue')->discard();
    }

    public function _after(FunctionalTester $I)
    {
        \Yii::$app->get('workflowNotificationQueue')->discard();
        parent::_after($I);
    }

    /** @dataProvider _conflictCases */
    public function returnsTheExactConflictBodyInOperationOrder(FunctionalTester $I, \Codeception\Example $example)
    {
        list($case, $kind, $fixture, $operationNames, $expected) = $example[0];
        $submissionId = $this->createSubmission('conflict-' . $case);
        $itemId = $this->fixtureItem($submissionId, $kind);
        $now = date('Y-m-d H:i:s');
        $this->applyLockFixture($fixture, $kind, $itemId, $submissionId, $now);

        $operations = [];
        foreach ($operationNames as $name) {
            $operations[] = $this->operation($name, $kind, $itemId);
        }
        $parsed = FacultySaveOperations::parse([
            'format' => 'faculty-save-operations-v1',
            'operations' => $operations,
        ]);
        Assert::assertArrayNotHasKey('error_code', $parsed);

        $transaction = \Yii::$app->db->beginTransaction();
        try {
            $context = (new FacultySaveContext())->load($submissionId, $now);
            try {
                $body = (new FacultyItemLockConflict())->check($context, $parsed['operations'], $now)['body'];
                if ($case === 'ambiguous-move') {
                    Assert::fail('An ambiguous source must return folder_ambiguous.');
                }
            } catch (\DomainException $exception) {
                Assert::assertSame('ambiguous-move', $case);
                Assert::assertSame('folder_ambiguous', $exception->getMessage());
                return;
            }
            $expectedConflicts = [];
            foreach ($expected as $conflict) {
                $expectedConflicts[] = [
                    'kind' => $kind,
                    'id' => $itemId,
                    'title' => $conflict['title'],
                    'reason' => $conflict['reason'],
                    'lock' => $conflict['lock'],
                ];
            }
            Assert::assertSame([
                'error_code' => 'item_locked',
                'message' => 'Some items can no longer be changed.',
                'reference' => $body['reference'],
                'conflicts' => $expectedConflicts,
                'folder_conflicts' => [],
            ], $body);
            Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $body['reference']));
            Assert::assertStringNotContainsString($this->prefix . 'staff', json_encode($body));
        } finally {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
        }
    }

    public function expiresOnlyNamedDueClaimsAndReturnsRefreshedRows(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('expiry');
        $now = date('Y-m-d H:i:s');
        $namedId = $this->fixtureItem($submissionId, 'new');
        $unnamedId = $this->insertNewItem($submissionId, 'Synthetic unnamed due item');
        $dueAt = date(
            'Y-m-d H:i:s',
            strtotime($now) - (ItemClaimExpiryService::hours() * 3600) - 60
        );
        $this->claimItem('new', $namedId, $dueAt);
        $this->claimItem('new', $unnamedId, $dueAt);
        $expiry = new Api119HRecordingExpiryService(
            new ItemClaimRepository(),
            new WorkflowEventLog(),
            function () use ($now) { return $now; },
            new NullWorkflowNotifier()
        );
        $queue = \Yii::$app->get('workflowNotificationQueue');
        $transaction = \Yii::$app->db->beginTransaction();
        try {
            $context = (new FacultySaveContext())->load($submissionId, $now);
            $originalNamedItem = $context['items']['new'][$namedId];
            $parsed = $this->parseOperations([$this->operation('change_item', 'new', $namedId)]);
            $result = (new FacultyItemLockConflict($expiry))->check($context, $parsed, $now);

            Assert::assertNull($result['body']);
            Assert::assertNotSame($originalNamedItem, $result['context']['items']['new'][$namedId]);
            Assert::assertNull($result['context']['items']['new'][$namedId]->claimed_by);
            Assert::assertNull($result['context']['item_attributes']['new'][$namedId]['claimed_by']);
            Assert::assertSame($this->prefix . 'staff', $result['context']['item_attributes']['new'][$unnamedId]['claimed_by']);
            Assert::assertSame([], $expiry->notifications);
            Assert::assertSame(1, $this->eventCount($namedId));
            Assert::assertSame(0, $this->eventCount($unnamedId));
            $transaction->commit();
        } finally {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
        }

        $queue->flushAfterCommit();
        Assert::assertSame(1, count($expiry->notifications));
        Assert::assertSame('claim_expired', $expiry->notifications[0]['event_type']);
        Assert::assertSame($namedId, $expiry->notifications[0]['context']['item_id']);
    }

    public function rejectsForeignIdsBeforeExpiringAnyNamedItem(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('foreign-local');
        $foreignSubmissionId = $this->createSubmission('foreign-other');
        $localId = $this->fixtureItem($submissionId, 'new');
        $foreignId = $this->fixtureItem($foreignSubmissionId, 'new');
        $now = date('Y-m-d H:i:s');
        $dueAt = date(
            'Y-m-d H:i:s',
            strtotime($now) - (ItemClaimExpiryService::hours() * 3600) - 60
        );
        $this->claimItem('new', $localId, $dueAt);
        $queue = \Yii::$app->get('workflowNotificationQueue');
        $checkpoint = $queue->checkpoint();
        $parsed = $this->parseOperations([
            $this->operation('change_item', 'new', $localId),
            $this->operation('delete_item', 'new', $foreignId),
        ]);
        $transaction = \Yii::$app->db->beginTransaction();
        try {
            $context = (new FacultySaveContext())->load($submissionId, $now);
            try {
                (new FacultyItemLockConflict())->check($context, $parsed, $now);
                Assert::fail('Expected a foreign item id to be refused.');
            } catch (\DomainException $exception) {
                Assert::assertSame('item_not_found', $exception->getMessage());
            }

            $claim = \Yii::$app->db->createCommand(
                'SELECT claimed_by FROM submission_new_resources WHERE id = :id', [':id' => $localId]
            )->queryScalar();
            Assert::assertSame($this->prefix . 'staff', $claim);
            Assert::assertSame(0, $this->eventCount($localId));
            Assert::assertSame($checkpoint, $queue->checkpoint());
        } finally {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
        }
    }

    public function requiresAnActiveTransaction(FunctionalTester $I)
    {
        $originalDb = \Yii::$app->db;
        $unforced = Api116B1CommittedConnection::unforced($originalDb);
        \Yii::$app->set('db', $unforced);
        try {
            try {
                (new FacultyItemLockConflict())->check([], [], date('Y-m-d H:i:s'));
                Assert::fail('Expected the lock conflict check to require a transaction.');
            } catch (\LogicException $exception) {
                Assert::assertSame(
                    'Faculty item lock conflict check requires an active transaction.',
                    $exception->getMessage()
                );
            }
        } finally {
            \Yii::$app->set('db', $originalDb);
            $unforced->close();
        }
    }

    private function fixtureItem($submissionId, $kind)
    {
        $db = \Yii::$app->db;
        if ($kind === 'new') {
            $itemId = (int)$db->createCommand(
                'SELECT id FROM submission_new_resources WHERE submission_id = :id ORDER BY id LIMIT 1',
                [':id' => $submissionId]
            )->queryScalar();
            $db->createCommand()->update('submission_new_resources', [
                'resource_data' => json_encode(['title' => 'Synthetic item lock target']),
            ], ['id' => $itemId])->execute();
            return $itemId;
        }

        $sourceId = $this->createSource($this->materialTypeId('book'));
        $db->createCommand()->insert('submission_reuse_resources', [
            'submission_id' => $submissionId,
            'source_resource_id' => $sourceId,
            'item_status' => 'pending',
        ])->execute();
        return (int)$db->getLastInsertID();
    }

    private function applyLockFixture($fixture, $kind, $itemId, $submissionId, $now)
    {
        if ($fixture === 'claim') {
            $activeAt = date(
                'Y-m-d H:i:s',
                strtotime($now) - (ItemClaimExpiryService::hours() * 3600) + 60
            );
            $this->claimItem($kind, $itemId, $activeAt);
        } elseif ($fixture === 'latch') {
            \Yii::$app->db->createCommand()->update('submission_new_resources', [
                'locked_for_faculty_at' => $now,
            ], ['id' => $itemId])->execute();
        } elseif ($fixture === 'review') {
            \Yii::$app->db->createCommand()->insert('item_history_review', [
                'item_id' => $itemId,
                'submission_id' => $submissionId,
                'trace' => 'synthetic-lock-trace',
                'flagged_at' => $now,
            ])->execute();
        } elseif ($fixture === 'ambiguous') {
            $name = 'Synthetic duplicate folder';
            $this->insertFolder($submissionId, $name);
            $this->insertFolder($submissionId, $name);
            \Yii::$app->db->createCommand()->update('submission_new_resources', [
                'folder_name' => $name,
            ], ['id' => $itemId])->execute();
        }
    }

    private function claimItem($kind, $id, $lastActivity)
    {
        $table = $kind === 'new' ? 'submission_new_resources' : 'submission_reuse_resources';
        \Yii::$app->db->createCommand()->update($table, [
            'claimed_by' => $this->prefix . 'staff',
            'claimed_at' => $lastActivity,
            'last_activity_at' => $lastActivity,
            'item_status' => 'in_progress',
        ], ['id' => $id])->execute();
    }

    private function insertNewItem($submissionId, $title)
    {
        \Yii::$app->db->createCommand()->insert('submission_new_resources', [
            'submission_id' => $submissionId,
            'resource_data' => json_encode(['title' => $title]),
            'item_status' => 'pending',
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function insertFolder($submissionId, $name)
    {
        \Yii::$app->db->createCommand()->insert('submission_folders', [
            'submission_id' => $submissionId,
            'folder_name' => $name,
        ])->execute();
    }

    private function operation($name, $kind, $id)
    {
        $operation = ['op' => $name, 'kind' => $kind, 'id' => $id];
        if ($name === 'change_item') {
            $operation['changes'] = ['title' => 'Synthetic changed title'];
        } elseif ($name === 'move_item') {
            $operation['to_folder'] = null;
        }
        return $operation;
    }

    private function parseOperations(array $operations)
    {
        $parsed = FacultySaveOperations::parse([
            'format' => 'faculty-save-operations-v1',
            'operations' => $operations,
        ]);
        Assert::assertArrayNotHasKey('error_code', $parsed);
        return $parsed['operations'];
    }

    private function eventCount($itemId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE item_kind = "new" AND item_id = :id '
            . 'AND event_type = "claim_expired"', [':id' => $itemId]
        )->queryScalar();
    }

    private function _conflictCases()
    {
        $cases = [];
        foreach ([
            'claim' => 'in_progress',
            'latch' => 'finished',
            'review' => 'review',
        ] as $fixture => $lock) {
            foreach ([
                'change_item' => 'edit',
                'delete_item' => 'delete',
                'move_item' => 'move',
            ] as $operation => $reason) {
                $case = $fixture . '-' . $reason;
                $cases[$case] = [[
                    $case,
                    'new',
                    $fixture,
                    [$operation],
                    [[
                        'title' => 'Synthetic item lock target',
                        'reason' => $reason,
                        'lock' => $lock,
                    ]],
                ]];
            }
        }
        foreach (['delete_item' => 'delete', 'move_item' => 'move'] as $operation => $reason) {
            $case = 'legacy-' . $reason;
            $cases[$case] = [[
                $case,
                'reuse',
                'legacy',
                [$operation],
                [[
                    'title' => 'Synthetic API-109 source',
                    'reason' => $reason,
                    'lock' => 'legacy',
                ]],
            ]];
        }
        $cases['ambiguous-move'] = [[
            'ambiguous-move', 'new', 'ambiguous', ['move_item'], [],
        ]];
        $cases['operation-order'] = [[
            'operation-order',
            'new',
            'claim',
            ['move_item', 'change_item'],
            [
                ['title' => 'Synthetic item lock target', 'reason' => 'move', 'lock' => 'in_progress'],
                ['title' => 'Synthetic item lock target', 'reason' => 'edit', 'lock' => 'in_progress'],
            ],
        ]];
        return $cases;
    }
}

class Api119HRecordingExpiryService extends ItemClaimExpiryService
{
    public $notifications = [];

    public function notify($notification)
    {
        $this->notifications[] = $notification;
    }
}
