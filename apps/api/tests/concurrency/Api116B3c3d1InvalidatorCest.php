<?php

require_once __DIR__ . '/../_support/concurrency/Api116B1ConcurrencyCase.php';
require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api116B3c3d1InvalidatorSupport.php';

use PHPUnit\Framework\Assert;

/** Current invalidation predicates under an older writer snapshot. */
class Api116B3c3d1InvalidatorCest extends Api116B1ConcurrencyCase
{
    use Api116B3c3d1InvalidatorSupport;

    private $prefix;
    private $actor;
    private $materialMappings;
    private $accessMappings;
    private $flowIds = [];
    private $groupIds = [];
    private $runItems = [];
    private $insertedResourceId;
    private $staffGroupAutoIncrement;
    private $restoreConnection;
    private $publicationStates = [];

    public function _before(ConcurrencyTester $I)
    {
        $this->restoreConnection = Api116B1CommittedConnection::swap();
        parent::_before($I);
        $this->prefix = 'test-api116b3c3d1-' . substr(md5(uniqid('', true)), 0, 10) . '-';
        $this->actor = $this->prefix . 'admin';
        $this->staffGroupAutoIncrement = (int)\Yii::$app->db->createCommand(
            'SELECT AUTO_INCREMENT FROM information_schema.TABLES '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "staff_groups"'
        )->queryScalar();
    }

    public function _after(ConcurrencyTester $I)
    {
        $this->supervisor->stopAll();
        $db = \Yii::$app->db;
        $this->restorePublicationStates($this->publicationStates);
        if ($this->materialMappings !== null) {
            $db->createCommand()->delete('material_type_flows')->execute();
            foreach ($this->materialMappings as $row) {
                $db->createCommand()->insert('material_type_flows', $row)->execute();
            }
        }
        if ($this->accessMappings !== null) {
            $db->createCommand()->delete('access_path_flows')->execute();
            foreach ($this->accessMappings as $row) {
                $db->createCommand()->insert('access_path_flows', $row)->execute();
            }
        }
        foreach ($this->runItems as $item) {
            $db->createCommand()->delete('item_flow_runs', [
                'item_kind' => $item['kind'], 'item_id' => $item['id'],
            ])->execute();
        }
        $db->createCommand()->delete('workflow_events', ['actor_username' => $this->actor])->execute();
        foreach ($this->groupIds as $id) {
            $db->createCommand()->delete('staff_group_members', ['group_id' => $id])->execute();
            $db->createCommand()->delete('staff_group_events', ['group_id' => $id])->execute();
            $db->createCommand()->delete('staff_groups', ['id' => $id])->execute();
        }
        if ($this->staffGroupAutoIncrement > 0) {
            $db->createCommand(
                'ALTER TABLE staff_groups AUTO_INCREMENT = ' . $this->staffGroupAutoIncrement
            )->execute();
        }
        foreach ($this->flowIds as $id) {
            $db->createCommand()->delete('flow_versions', ['flow_id' => $id])->execute();
            $db->createCommand()->delete('flows', ['id' => $id])->execute();
        }
        if ($this->insertedResourceId !== null) {
            $db->createCommand()->delete('course_resources', ['resource_id' => $this->insertedResourceId])->execute();
            $db->createCommand()->delete('resource_links', ['resource_id' => $this->insertedResourceId])->execute();
            $db->createCommand()->delete('resource_metadata', ['resource_id' => $this->insertedResourceId])->execute();
            $db->createCommand()->delete('resources', ['resource_id' => $this->insertedResourceId])->execute();
        }
        parent::_after($I);
        call_user_func($this->restoreConnection);
    }

    /**
     * @example {"case":"material_types"}
     * @example {"case":"access_paths"}
     * @example {"case":"unpinned_flow_items"}
     */
    public function mappingWritersInvalidateOnlyCurrentPredicateMatches(
        ConcurrencyTester $I,
        \Codeception\Example $example
    )
    {
        $case = $example['case'];
        $db = \Yii::$app->db;
        $former = $this->item('former-' . $case);
        $targetHost = $this->tracker->fixture()->createItem('legacy-host-' . $case, null, 'legacy_reuse');
        $this->tracker->trackItem($targetHost);
        $this->ready($former);
        $formerBefore = $this->stateRow($former);
        $target = null;
        $targetBefore = null;
        $payload = ['case' => $case, 'actor' => $this->actor];

        $typeIds = $this->materialTypeIds();
        if ($case === 'material_types') {
            $this->materialMappings = $db->createCommand(
                'SELECT material_type_id, flow_id FROM material_type_flows ORDER BY material_type_id'
            )->queryAll();
            $flowId = 999116301;
            Assert::assertSame(0, (int)$db->createCommand(
                'SELECT COUNT(*) FROM flows WHERE id = :id', [':id' => $flowId]
            )->queryScalar());
            $this->flowIds[] = $flowId;
            $db->createCommand()->update('submission_new_resources', [
                'material_type_id' => $typeIds['target'],
            ], ['id' => $former['id']])->execute();
            $payload['flow_id'] = $flowId;
            $payload['mapping'] = $this->materialMapping($flowId);
        } elseif ($case === 'access_paths') {
            $this->accessMappings = $db->createCommand(
                'SELECT access_path, flow_id, group_id FROM access_path_flows ORDER BY access_path'
            )->queryAll();
            $groupId = 999116302;
            Assert::assertSame(0, (int)$db->createCommand(
                'SELECT COUNT(*) FROM staff_groups WHERE id = :id', [':id' => $groupId]
            )->queryScalar());
            $this->groupIds[] = $groupId;
            $this->tracker->fixture()->setMarkers($former, ['access_path' => 'purchase']);
            $payload['mapping'] = $this->accessMapping($groupId);
        } else {
            $this->materialMappings = $db->createCommand(
                'SELECT material_type_id, flow_id FROM material_type_flows ORDER BY material_type_id'
            )->queryAll();
            $flowId = 999116303;
            $otherFlowId = 999116304;
            $this->insertFlow($flowId, 'unpinned-flow');
            $this->insertFlow($otherFlowId, 'pin-flow');
            $this->setMaterialFlow($typeIds['target'], $flowId);
            $db->createCommand()->update('submission_new_resources', [
                'material_type_id' => $typeIds['target'],
            ], ['id' => $former['id']])->execute();
            $this->flowIds[] = $flowId;
            $this->flowIds[] = $otherFlowId;
            $this->groupIds[] = 999116303;
            $this->runItems[] = $former;
            $payload['flow_id'] = $flowId;
            $payload['steps'] = [[
                'key' => 'route', 'kind' => 'question', 'label' => 'Synthetic routing step',
                'outcomes' => [
                    [
                        'key' => 'group', 'label' => 'Send to group',
                        'next' => ['handoff_group' => $this->prefix . 'late-group'],
                    ],
                    ['key' => 'finish', 'label' => 'Finish', 'next' => ['finish' => 'done']],
                ],
            ], [
                'key' => 'done', 'kind' => 'finish', 'label' => 'Synthetic finish',
                'finish_state' => 'prepared', 'outcomes' => [],
            ]];
        }

        $this->publicationStates = $this->snapshotPublicationStates($typeIds['target']);
        $label = 'sweep-' . $case;
        $this->startOperation($label, 'item_lock_a5_invalidator_sweep', $payload);
        $snapshot = $this->supervisor->awaitPhase($label, 'snapshot_ready', 1);
        Assert::assertRegExp('/SELECT COUNT\(\*\) FROM faculty_submissions/', $snapshot['context']['sql']);
        $writer = $this->openWriter($db);
        try {
            $writer->beginTransaction();
            if ($case === 'material_types') {
                $this->insertFlow($flowId, 'material-flow', $writer);
                $writer->createCommand()->update('submission_new_resources', [
                    'material_type_id' => $typeIds['other'],
                ], ['id' => $former['id']])->execute();
                $target = $this->insertLegacyItem($writer, $targetHost, [
                    'material_type_id' => $typeIds['target'],
                ]);
            } elseif ($case === 'access_paths') {
                $this->insertGroup($writer, 999116302, $this->prefix . 'late-group');
                $writer->createCommand()->update('submission_new_resources', ['access_path' => null], [
                    'id' => $former['id'],
                ])->execute();
                $target = $this->insertLegacyItem($writer, $targetHost, ['access_path' => 'purchase']);
            } else {
                $this->insertGroup($writer, 999116303, $this->prefix . 'late-group');
                $this->pinFormerWithOtherFlow($writer, $former, 999116304);
                $target = $this->insertLegacyItem($writer, $targetHost, [
                    'material_type_id' => $typeIds['target'],
                ]);
            }
            $writer->getTransaction()->commit();
        } finally {
            $writer->close();
        }
        $target['kind'] = 'reuse';
        $target['submission_id'] = $targetHost['submission_id'];
        $this->tracker->trackItem($target);
        $targetBefore = $this->stateRow($target);
        Assert::assertNull($targetBefore);
        $this->supervisor->release($label, 'snapshot_ready', 1);
        $frame = $this->supervisor->complete($label);
        $expectedStatus = $case === 'unpinned_flow_items' ? 201 : 200;
        Assert::assertSame($expectedStatus, $frame['result']['status'], json_encode($frame['result']));
        foreach (['new', 'reuse'] as $kind) {
            Assert::assertTrue($this->queriesContain(
                $frame['queries'],
                '/FROM faculty_submissions s STRAIGHT_JOIN submission_' . $kind
                    . '_resources item .*ORDER BY s\.submission_id, item\.id FOR UPDATE/i'
            ));
        }
        if ($case === 'material_types' || $case === 'unpinned_flow_items') {
            Assert::assertTrue($this->queriesContain(
                $frame['queries'],
                '/SELECT source\.material_type_id FROM resources source WHERE '
                    . 'source\.resource_id = .*LOCK IN SHARE MODE/i'
            ));
        }
        if ($case === 'unpinned_flow_items') {
            Assert::assertTrue($this->queriesContain(
                $frame['queries'],
                '/FROM material_type_flows mapping WHERE mapping\.material_type_id = .*'
                    . 'AND mapping\.flow_id = .*LOCK IN SHARE MODE\) AND NOT EXISTS/i'
            ));
            Assert::assertTrue($this->queriesContain(
                $frame['queries'], '/NOT EXISTS \(SELECT 1 FROM item_flow_runs run .*LOCK IN SHARE MODE\)/i'
            ));
        }
        Assert::assertSame(0, $this->stateWriteCount($frame['queries'], $former));
        Assert::assertSame(1, $this->stateWriteCount($frame['queries'], $target));
        Assert::assertSame($formerBefore, $this->stateRow($former));
        $targetAfter = $this->stateRow($target);
        Assert::assertNotSame($targetBefore, $targetAfter);
        Assert::assertSame('pending', $targetAfter['state']);
        Assert::assertSame(1, (int)$targetAfter['draft_revision']);
        Assert::assertSame(1, (int)$targetAfter['workflow_revision']);
        Assert::assertSame('reuse', $target['kind']);
        Assert::assertNull($db->createCommand(
            'SELECT s.offering_id FROM faculty_submissions s WHERE s.submission_id = :id',
            [':id' => $target['submission_id']]
        )->queryScalar());
    }

    public function sourceInsertInvalidatesAReferenceCommittedAfterItsSnapshot(ConcurrencyTester $I)
    {
        $db = \Yii::$app->db;
        $target = $this->tracker->fixture()->createItem('late-source-reference', null, 'legacy_reuse');
        $this->tracker->trackItem($target);
        $this->ready($target);
        $before = $this->stateRow($target);
        $this->insertedResourceId = (int)$db->createCommand(
            'SELECT AUTO_INCREMENT FROM information_schema.TABLES '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "resources"'
        )->queryScalar();
        $expectedResourceId = $this->insertedResourceId;
        $db->createCommand()->insert('submission_reuse_resources', [
            'submission_id' => $target['submission_id'],
            'source_resource_id' => (string)$this->insertedResourceId,
            'faculty_notes' => 'Synthetic source reference present before snapshot',
            'source_snapshot_json' => '{"title":"Synthetic source reference"}',
            'item_status' => 'pending',
        ])->execute();
        $knownReference = [
            'kind' => 'reuse', 'id' => (int)$db->getLastInsertID(),
            'submission_id' => $target['submission_id'],
        ];
        $this->tracker->trackItem($knownReference);
        $offering = $db->createCommand(
            'SELECT course_id, folio_course_id FROM course_offerings WHERE offering_id = :id',
            [':id' => $this->offering]
        )->queryOne();
        $label = 'source-insert';
        $this->startOperation($label, 'item_lock_a5_resource_insert', [
            'course_id' => (int)$offering['course_id'],
            'folio_data' => ['courseListingId' => $offering['folio_course_id']],
            'body' => [
                'offering_id' => $this->offering,
                'title' => $this->prefix . 'source insert', 'links' => [], 'metadata' => [],
            ],
            'manifest' => $this->tracker->manifest(),
        ]);
        $this->supervisor->awaitPhase($label, 'snapshot_ready', 1);
        $writer = $this->openWriter($db);
        try {
            $writer->beginTransaction();
            $writer->createCommand()->update('submission_reuse_resources', [
                'source_resource_id' => (string)$this->insertedResourceId,
            ], ['id' => $target['id']])->execute();
            $writer->getTransaction()->commit();
        } finally {
            $writer->close();
        }
        $this->supervisor->release($label, 'snapshot_ready', 1);
        $frame = $this->supervisor->complete($label);
        $actualResourceId = (int)$frame['result']['resource_id'];
        $this->insertedResourceId = $actualResourceId;
        Assert::assertSame($expectedResourceId, $actualResourceId);
        Assert::assertSame(1, $this->stateWriteCount($frame['queries'], $target));
        Assert::assertSame(1, $this->stateWriteCount($frame['queries'], $knownReference));
        $after = $this->stateRow($target);
        Assert::assertSame((int)$before['draft_revision'] + 1, (int)$after['draft_revision']);
        Assert::assertSame((int)$before['workflow_revision'] + 1, (int)$after['workflow_revision']);
        Assert::assertNull($after['readiness_source']);
    }

    public function resourceInsertDoesNotWaitForAnUnrelatedSubmissionLock(ConcurrencyTester $I)
    {
        $db = \Yii::$app->db;
        $unrelated = $this->item('unrelated-resource-insert-lock');
        $offering = $db->createCommand(
            'SELECT course_id, folio_course_id FROM course_offerings WHERE offering_id = :id',
            [':id' => $this->offering]
        )->queryOne();
        $this->insertedResourceId = (int)$db->createCommand(
            'SELECT AUTO_INCREMENT FROM information_schema.TABLES '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "resources"'
        )->queryScalar();
        $expectedResourceId = $this->insertedResourceId;
        $holder = $this->openWriter($db);
        try {
            $holder->beginTransaction();
            $holder->createCommand(
                'SELECT submission_id FROM faculty_submissions WHERE submission_id = :id FOR UPDATE',
                [':id' => (int)$unrelated['submission_id']]
            )->queryScalar();
            $this->startOperation('narrow-resource-insert', 'item_lock_a5_resource_insert', [
                'course_id' => (int)$offering['course_id'],
                'folio_data' => ['courseListingId' => $offering['folio_course_id']],
                'body' => [
                    'offering_id' => $this->offering,
                    'title' => $this->prefix . 'unrelated lock insert', 'links' => [], 'metadata' => [],
                ],
                'manifest' => $this->tracker->manifest(),
            ]);
            $this->supervisor->awaitPhase('narrow-resource-insert', 'snapshot_ready', 1);
            $this->supervisor->release('narrow-resource-insert', 'snapshot_ready', 1);
            $frame = $this->supervisor->complete('narrow-resource-insert');
            $actualResourceId = (int)$frame['result']['resource_id'];
            $this->insertedResourceId = $actualResourceId;
            Assert::assertTrue($holder->getTransaction()->isActive);
            Assert::assertSame($expectedResourceId, $actualResourceId);
            Assert::assertNull($this->stateRow($unrelated));
        } finally {
            if ($holder->getTransaction() !== null && $holder->getTransaction()->isActive) {
                $holder->getTransaction()->rollBack();
            }
            $holder->close();
        }
    }

}
