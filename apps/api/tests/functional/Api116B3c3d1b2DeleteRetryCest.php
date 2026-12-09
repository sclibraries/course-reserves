<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api119A3MutationCommand.php';

use PHPUnit\Framework\Assert;

/** Exercises the flow and staff-group delete routes after injected deadlocks. */
class Api116B3c3d1b2DeleteRetryCest extends BaseFunctionalCest
{
    private $restoreConnection;
    private $commandClass;
    private $prefix;
    private $actor;
    private $token;

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->restoreConnection = Api116B1CommittedConnection::swap();
        $this->prefix = 'test-api116b3c3d1b2-' . substr(md5(uniqid('', true)), 0, 8) . '-';
        $this->actor = $this->prefix . 'admin';
        $this->insertAdmin();
        $this->token = $this->adminToken();
        $db = \Yii::$app->db;
        $this->commandClass = $db->commandClass;
        $db->commandClass = Api119A3MutationCommand::class;
        Api119A3MutationCommand::clearConfiguration();
    }

    public function _after(FunctionalTester $I)
    {
        Api119A3MutationCommand::clearConfiguration();
        \Yii::$app->db->commandClass = $this->commandClass;
        $db = \Yii::$app->db;
        $db->createCommand()->delete('workflow_events', ['actor_username' => $this->actor])->execute();
        $db->createCommand()->delete('staff_group_events', ['actor_username' => $this->actor])->execute();
        $db->createCommand()->delete('staff_groups', ['created_by' => $this->actor])->execute();
        $db->createCommand()->delete('flows', ['created_by' => $this->actor])->execute();
        $db->createCommand()->delete('users', ['username' => $this->actor])->execute();
        call_user_func($this->restoreConnection);
    }

    /**
     * @example {"kind":"flow","failures":1}
     * @example {"kind":"flow","failures":3}
     * @example {"kind":"group","failures":1}
     * @example {"kind":"group","failures":3}
     */
    public function deletesRetryOnceAndExhaustAtomically(FunctionalTester $I, \Codeception\Example $example)
    {
        $kind = $example['kind'];
        $failures = $example['failures'];
        $id = $kind === 'flow' ? $this->insertFlow() : $this->insertGroup();
        $pattern = $kind === 'flow' ? '/^DELETE FROM `?flows`?/i' : '/^DELETE FROM `?staff_groups`?/i';
        Api119A3MutationCommand::failNext($pattern, $failures);
        $this->delete($I, $kind, $id);

        Assert::assertSame($failures, Api119A3MutationCommand::matches());
        Assert::assertSame(0, Api116B1CommittedConnection::level());
        $this->assertEligibilityReads($kind, min($failures + 1, 3));
        if ($failures === 1) {
            $I->seeResponseCodeIs(204);
            Assert::assertSame(0, $this->rowCount($kind, $id));
            Assert::assertSame(1, $this->eventCount($kind, $id));
            return;
        }

        $I->seeResponseCodeIs(409);
        $body = json_decode($I->grabPageSource(), true);
        Assert::assertSame(['error_code', 'reference'], array_keys($body));
        Assert::assertSame('item_contention', $body['error_code']);
        Assert::assertRegExp('/^[A-HJ-NP-Z2-9]{6}$/', $body['reference']);
        Assert::assertSame(1, $this->rowCount($kind, $id));
        Assert::assertSame(0, $this->eventCount($kind, $id));
    }

    private function insertFlow()
    {
        $id = $this->unusedId('flows');
        $db = \Yii::$app->db;
        $db->createCommand()->insert('flows', [
            'id' => $id, 'name' => $this->prefix . 'flow', 'description' => 'Synthetic retry flow',
            'created_by' => $this->actor,
        ])->execute();
        $db->createCommand()->insert('flow_versions', [
            'flow_id' => $id, 'version' => 1, 'steps_json' => '[]', 'created_by' => $this->actor,
        ])->execute();
        return $id;
    }

    private function insertGroup()
    {
        $id = $this->unusedId('staff_groups');
        \Yii::$app->db->createCommand()->insert('staff_groups', [
            'id' => $id, 'name' => $this->prefix . 'group', 'description' => 'Synthetic retry group',
            'created_by' => $this->actor,
        ])->execute();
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

    private function delete(FunctionalTester $I, $kind, $id)
    {
        $route = $kind === 'flow' ? 'workflow-flow-admin/flow' : 'workflow-group/admin-group';
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendJsonRequest('DELETE', $route, [], ['id' => $id]);
    }

    private function rowCount($kind, $id)
    {
        $table = $kind === 'flow' ? 'flows' : 'staff_groups';
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE id = :id', [':id' => $id]
        )->queryScalar();
    }

    private function eventCount($kind, $id)
    {
        $table = $kind === 'flow' ? 'workflow_events' : 'staff_group_events';
        $type = $kind === 'flow' ? 'flow_deleted' : 'group_deleted';
        $where = $kind === 'flow' ? 'actor_username = :actor' : 'group_name = :name';
        $params = $kind === 'flow'
            ? [':actor' => $this->actor, ':type' => $type]
            : [':name' => $this->prefix . 'group', ':type' => $type];
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $where . ' AND event_type = :type', $params
        )->queryScalar();
    }

    private function assertEligibilityReads($kind, $attempts)
    {
        $queries = Api119A3MutationCommand::queries();
        $patterns = $kind === 'flow'
            ? ['/FROM item_flow_runs .*LOCK IN SHARE MODE/i']
            : [
                '/FROM submission_new_resources .*LOCK IN SHARE MODE/i',
                '/FROM submission_reuse_resources .*LOCK IN SHARE MODE/i',
            ];
        foreach ($patterns as $pattern) {
            Assert::assertSame($attempts, count(array_filter($queries, function ($sql) use ($pattern) {
                return preg_match($pattern, $sql);
            })), $pattern);
        }
    }

    private function insertAdmin()
    {
        \Yii::$app->db->createCommand()->insert('users', [
            'username' => $this->actor, 'full_name' => 'Synthetic delete admin',
            'email' => $this->actor . '@example.test', 'role' => 'admin', 'institution' => 'SM', 'approved' => 1,
        ])->execute();
    }

    private function adminToken()
    {
        return \Firebase\JWT\JWT::encode([
            'iat' => time() - 1, 'exp' => time() + 3600, 'username' => $this->actor,
            'role' => 'admin', 'id' => $this->actor, 'internal_id' => '999116321',
            'full_name' => 'Synthetic delete admin', 'email' => $this->actor . '@example.test', 'institution' => 'SM',
        ], getenv('JWT_SECRET_KEY'), 'HS256');
    }
}
