<?php

require_once __DIR__ . '/../_support/concurrency/Api116B1ConcurrencyCase.php';
require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api116B3c3d1InvalidatorSupport.php';

use PHPUnit\Framework\Assert;

/** Proves mapped-parent delete ordering and current eligibility under concurrent commits. */
class Api116B3c3d1b2DeleteConcurrencyCest extends Api116B1ConcurrencyCase
{
    use Api116B3c3d1InvalidatorSupport;

    private $restoreConnection;
    private $prefix;
    private $actor;
    private $flowIds = [];
    private $groupIds = [];
    private $flowRunItem;
    private $groupAssignmentItem;
    private $materialMappings;
    private $accessMappings;
    private $publicationStates = [];

    public function _before(ConcurrencyTester $I)
    {
        $this->restoreConnection = Api116B1CommittedConnection::swap();
        parent::_before($I);
        $this->prefix = 'test-api116b3c3d1b2-' . substr(md5(uniqid('', true)), 0, 10) . '-';
        $this->actor = $this->prefix . 'admin';
    }

    public function _after(ConcurrencyTester $I)
    {
        $this->supervisor->stopAll();
        $db = \Yii::$app->db;
        $this->restorePublicationStates($this->publicationStates);
        $this->restoreMappings($db);
        if ($this->flowRunItem !== null) {
            $db->createCommand()->delete('item_flow_runs', [
                'item_kind' => $this->flowRunItem['kind'], 'item_id' => $this->flowRunItem['id'],
            ])->execute();
        }
        if ($this->groupAssignmentItem !== null) {
            $table = $this->groupAssignmentItem['kind'] === 'new'
                ? 'submission_new_resources' : 'submission_reuse_resources';
            $db->createCommand()->update($table, ['assigned_group_id' => null], [
                'id' => $this->groupAssignmentItem['id'],
            ])->execute();
        }
        parent::_after($I);
        $db->createCommand()->delete('workflow_events', ['actor_username' => $this->actor])->execute();
        $db->createCommand()->delete('staff_group_events', ['actor_username' => $this->actor])->execute();
        foreach ($this->groupIds as $id) {
            $db->createCommand()->delete('staff_group_members', ['group_id' => $id])->execute();
            $db->createCommand()->delete('staff_groups', ['id' => $id])->execute();
        }
        foreach ($this->flowIds as $id) {
            $db->createCommand()->delete('flow_versions', ['flow_id' => $id])->execute();
            $db->createCommand()->delete('flows', ['id' => $id])->execute();
        }
        call_user_func($this->restoreConnection);
    }

    /**
     * @example {"case":"material_mapping"}
     * @example {"case":"access_mapping"}
     * @example {"case":"flow_run"}
     * @example {"case":"group_assignment"}
     */
    public function mappedDeletesRetryAndRecheckEligibility(
        ConcurrencyTester $I,
        \Codeception\Example $example
    ) {
        if ($example['case'] === 'material_mapping' || $example['case'] === 'access_mapping') {
            $this->raceMappingDelete($example['case']);
            return;
        }
        $this->waitForCommittedEligibilityRow($example['case']);
    }

    private function raceMappingDelete($case)
    {
        $material = $case === 'material_mapping';
        $kind = $material ? 'flow' : 'group';
        $id = $material ? $this->newFlow('mapped-flow') : $this->newGroup('mapped-group');
        $typeIds = $this->materialTypeIds();
        $mapping = $material ? $this->materialMapping($id) : $this->accessMapping($id);
        if ($material) {
            $this->materialMappings = $this->mappingRows('material_type_flows');
        } else {
            $this->accessMappings = $this->mappingRows('access_path_flows');
        }
        $this->publicationStates = $this->snapshotPublicationStates($typeIds['target']);

        $mappingLabel = 'mapping-' . $case;
        $deleteLabel = 'delete-' . $case;
        $mappingPayload = [
            'kind' => $material ? 'material' : 'access', 'actor' => $this->actor, 'mapping' => $mapping,
        ];
        $deletePayload = ['kind' => $kind, 'id' => $id, 'actor' => $this->actor];
        $this->startOperation($mappingLabel, 'api116b3c3d1b2_mapping_put', $mappingPayload);
        $mappingLock = $this->supervisor->awaitPhase($mappingLabel, 'first_lock', 1);
        Assert::assertSame(0, $mappingLock['context']['transaction_level_before']);
        Assert::assertRegExp(
            $material ? '/FROM material_types mt LEFT JOIN material_type_flows .*FOR UPDATE/i'
                : '/FROM access_path_flows .*FOR UPDATE/i',
            $mappingLock['context']['sql']
        );

        $this->startOperation($deleteLabel, 'api116b3c3d1b2_delete', $deletePayload);
        $deleteLock = $this->supervisor->awaitPhase($deleteLabel, 'first_lock', 1);
        Assert::assertSame(0, $deleteLock['context']['transaction_level_before']);
        Assert::assertRegExp(
            $kind === 'flow' ? '/FROM `?flows`? .*FOR UPDATE/i' : '/FROM `?staff_groups`? .*FOR UPDATE/i',
            $deleteLock['context']['sql']
        );

        $this->supervisor->release($mappingLabel, 'first_lock', 1);
        $this->awaitWorkerWait($mappingLabel, $this->mappingParentLockPattern($material, $id));
        $this->supervisor->release($deleteLabel, 'first_lock', 1);
        $mappingFrame = $this->supervisor->complete($mappingLabel);
        $deleteFrame = $this->supervisor->complete($deleteLabel);

        $mappingResult = $mappingFrame['result'];
        $deleteResult = $deleteFrame['result'];
        Assert::assertContains($mappingResult['status'], [200, 400]);
        if ($mappingResult['status'] === 400) {
            Assert::assertSame('invalid_mapping', $mappingResult['body']['error_code']);
        }
        Assert::assertSame(204, $deleteResult['status']);
        Assert::assertSame(0, $mappingResult['transaction_level_before']);
        Assert::assertSame(0, $mappingResult['transaction_level_after']);
        Assert::assertSame(0, $deleteResult['transaction_level_before']);
        Assert::assertSame(0, $deleteResult['transaction_level_after']);

        $deleteSql = $kind === 'flow' ? '/^DELETE FROM `?flows`?/i' : '/^DELETE FROM `?staff_groups`?/i';
        $attempts = count(array_filter($deleteFrame['queries'], function ($sql) use ($deleteSql) {
            return preg_match($deleteSql, $sql);
        }));
        Assert::assertSame($mappingResult['status'] === 200 ? 2 : 1, $attempts);
        Assert::assertSame(0, $this->rowCount($kind, $id));
        Assert::assertSame(1, $this->deleteEventCount($kind));
        $expectedParent = $mappingResult['status'] === 200
            ? null : $this->previousMappedParent($material, $typeIds['target']);
        Assert::assertSame($expectedParent, $this->mappedParent($material, $typeIds['target']));
    }

    private function waitForCommittedEligibilityRow($case)
    {
        $flow = $case === 'flow_run';
        $kind = $flow ? 'flow' : 'group';
        $id = $flow ? $this->newFlow('run-flow') : $this->newGroup('assigned-group');
        $item = $this->item($case);
        $writer = Api116B1CommittedConnection::unforced(\Yii::$app->db);
        $writer->open();
        $writer->beginTransaction();
        if ($flow) {
            $writer->createCommand()->insert('item_flow_runs', [
                'item_kind' => $item['kind'], 'item_id' => $item['id'], 'flow_id' => $id,
                'version' => 1, 'current_step_key' => null,
            ])->execute();
            $this->flowRunItem = $item;
        } else {
            $table = $item['kind'] === 'new' ? 'submission_new_resources' : 'submission_reuse_resources';
            $writer->createCommand()->update($table, ['assigned_group_id' => $id], ['id' => $item['id']])->execute();
            $this->groupAssignmentItem = $item;
        }

        $label = 'eligibility-' . $case;
        try {
            $this->startOperation($label, 'api116b3c3d1b2_delete', [
                'kind' => $kind, 'id' => $id, 'actor' => $this->actor,
            ]);
            $waitPattern = $flow ? '/FROM item_flow_runs .*LOCK IN SHARE MODE/i'
                : '/FROM `?staff_groups`? .*FOR UPDATE/i';
            if ($flow) {
                $lock = $this->supervisor->awaitPhase($label, 'first_lock', 1);
                Assert::assertSame(0, $lock['context']['transaction_level_before']);
                $this->supervisor->release($label, 'first_lock', 1);
            }
            $this->awaitWorkerWait($label, $waitPattern);
            $writer->getTransaction()->commit();
            if (!$flow) {
                $lock = $this->supervisor->awaitPhase($label, 'first_lock', 1);
                Assert::assertSame(0, $lock['context']['transaction_level_before']);
                $this->supervisor->release($label, 'first_lock', 1);
            }
            $frame = $this->supervisor->complete($label);
        } finally {
            if ($writer->getTransaction() !== null && $writer->getTransaction()->isActive) {
                $writer->getTransaction()->rollBack();
            }
            $writer->close();
        }

        $result = $frame['result'];
        Assert::assertSame(409, $result['status']);
        Assert::assertSame($flow ? 'flow_in_use' : 'group_has_items', $result['body']['error_code']);
        Assert::assertSame(0, $result['transaction_level_before']);
        Assert::assertSame(0, $result['transaction_level_after']);
        Assert::assertSame(1, $this->rowCount($kind, $id));
        Assert::assertSame(0, $this->deleteEventCount($kind));
        if ($flow) {
            Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM item_flow_runs WHERE item_kind = :kind AND item_id = :id AND flow_id = :flow',
                [':kind' => $item['kind'], ':id' => $item['id'], ':flow' => $id]
            )->queryScalar());
        } else {
            Assert::assertSame($id, (int)\Yii::$app->db->createCommand(
                'SELECT assigned_group_id FROM submission_new_resources WHERE id = :id', [':id' => $item['id']]
            )->queryScalar());
        }
    }

    private function awaitWorkerWait($label, $pattern)
    {
        $deadline = microtime(true) + 8.0;
        while (microtime(true) < $deadline) {
            $this->supervisor->assertSilent($label, 0.05);
            $thread = \Yii::$app->db->createCommand(
                'SELECT COMMAND, TIME_MS, INFO FROM information_schema.PROCESSLIST WHERE ID = :id',
                [':id' => $this->connections[$label]]
            )->queryOne();
            if ($thread && $thread['COMMAND'] === 'Query' && preg_match($pattern, (string)$thread['INFO'])
                && (float)$thread['TIME_MS'] >= 100) {
                return;
            }
        }
        Assert::fail($label . ' did not wait in ' . $pattern . '.');
    }

    private function mappingParentLockPattern($material, $id)
    {
        $table = $material ? 'flows' : 'staff_groups';
        $lock = $material ? 'FOR UPDATE' : 'LOCK IN SHARE MODE';
        return '/FROM `?' . $table . '`? WHERE id = ' . (int)$id . ' .*' . $lock . '/i';
    }

    private function newFlow($suffix)
    {
        $id = $this->unusedId('flows');
        $this->flowIds[] = $id;
        $this->insertFlow($id, $suffix);
        return $id;
    }

    private function newGroup($suffix)
    {
        $id = $this->unusedId('staff_groups');
        $this->groupIds[] = $id;
        $this->insertGroup(\Yii::$app->db, $id, $this->prefix . $suffix);
        return $id;
    }

    private function unusedId($table)
    {
        do {
            $id = 999000000 + random_int(0, 999999);
            $count = (int)\Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM ' . $table . ' WHERE id = :id', [':id' => $id]
            )->queryScalar();
        } while ($count !== 0);
        return $id;
    }

    private function mappingRows($table)
    {
        $order = $table === 'material_type_flows' ? 'material_type_id' : 'access_path';
        return \Yii::$app->db->createCommand('SELECT * FROM ' . $table . ' ORDER BY ' . $order)->queryAll();
    }

    private function restoreMappings($db)
    {
        foreach ([
            ['material_type_flows', $this->materialMappings], ['access_path_flows', $this->accessMappings],
        ] as list($table, $rows)) {
            if ($rows === null) {
                continue;
            }
            $db->createCommand()->delete($table)->execute();
            foreach ($rows as $row) {
                $db->createCommand()->insert($table, $row)->execute();
            }
        }
    }

    private function mappedParent($material, $typeId)
    {
        $column = $material ? 'flow_id' : 'group_id';
        $table = $material ? 'material_type_flows' : 'access_path_flows';
        $where = $material ? 'material_type_id = :id' : 'access_path = "purchase"';
        $params = $material ? [':id' => $typeId] : [];
        $value = \Yii::$app->db->createCommand(
            'SELECT ' . $column . ' FROM ' . $table . ' WHERE ' . $where, $params
        )->queryScalar();
        return $value === false || $value === null ? null : (int)$value;
    }

    private function previousMappedParent($material, $typeId)
    {
        $rows = $material ? $this->materialMappings : $this->accessMappings;
        foreach ($rows as $row) {
            if ($material && (int)$row['material_type_id'] === (int)$typeId) {
                return $row['flow_id'] === null ? null : (int)$row['flow_id'];
            }
            if (!$material && $row['access_path'] === 'purchase') {
                return $row['group_id'] === null ? null : (int)$row['group_id'];
            }
        }
        return null;
    }

    private function rowCount($kind, $id)
    {
        $table = $kind === 'flow' ? 'flows' : 'staff_groups';
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE id = :id', [':id' => $id]
        )->queryScalar();
    }

    private function deleteEventCount($kind)
    {
        if ($kind === 'flow') {
            return (int)\Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM workflow_events WHERE actor_username = :actor AND event_type = "flow_deleted"',
                [':actor' => $this->actor]
            )->queryScalar();
        }
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM staff_group_events WHERE actor_username = :actor AND event_type = "group_deleted"',
            [':actor' => $this->actor]
        )->queryScalar();
    }
}
