<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api116AFixture.php';
require_once __DIR__ . '/../_support/Api119A3MutationCommand.php';

use PHPUnit\Framework\Assert;

/** Verifies whole-operation replay and exhaustion on the faculty draft DELETE route. */
class Api116B3c3d1b1DraftDeleteRetryCest extends BaseFunctionalCest
{
    private $restoreConnection;
    private $fixture;
    private $commandClass;
    private $ownerId;
    private $uuid;
    private $submissionId;

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->restoreConnection = Api116B1CommittedConnection::swap();
        $prefix = 'test-api116b3c3d1b1-' . substr(md5(uniqid('', true)), 0, 10) . '-';
        $this->fixture = new Api116AFixture($prefix);
        $this->ownerId = $prefix . 'faculty';
        $offeringId = $this->fixture->createOffering('draft-delete');
        $item = $this->fixture->createItem('draft-delete', $offeringId);
        $this->uuid = $item['uuid'];
        $this->submissionId = (int)$item['submission_id'];
        \Yii::$app->db->createCommand()->update('faculty_submissions', [
            'status' => 'draft',
        ], ['submission_id' => $this->submissionId])->execute();
        \Yii::$app->db->createCommand()->insert('submission_reuse_resources', [
            'submission_id' => $this->submissionId,
            'faculty_notes' => 'Synthetic second draft child',
            'source_snapshot_json' => '{"title":"Synthetic second draft child"}',
            'item_status' => 'pending',
        ])->execute();

        $this->commandClass = \Yii::$app->db->commandClass;
        \Yii::$app->db->commandClass = Api119A3MutationCommand::class;
        Api119A3MutationCommand::clearConfiguration();
    }

    public function _after(FunctionalTester $I)
    {
        Api119A3MutationCommand::clearConfiguration();
        if (\Yii::$app->db !== null && $this->commandClass !== null) {
            \Yii::$app->db->commandClass = $this->commandClass;
        }
        if ($this->fixture !== null) {
            $this->fixture->cleanup();
        }
        if ($this->restoreConnection !== null) {
            call_user_func($this->restoreConnection);
        }
    }

    /**
     * @example {"failures": 1}
     * @example {"failures": 3}
     */
    public function deleteRetriesAfterChildWritesAndExhaustsAtomically(FunctionalTester $I, \Codeception\Example $example)
    {
        $failures = (int)$example['failures'];
        Api119A3MutationCommand::failNext(
            '/DELETE FROM `?faculty_submissions`? WHERE `?submission_id`?\s*=/i',
            $failures
        );
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token($this->ownerId, 'faculty'));
        $I->sendJsonRequest('DELETE', 'faculty-draft/delete', [], ['id' => $this->uuid]);

        Assert::assertSame(0, Api116B1CommittedConnection::level());
        Assert::assertSame($failures, Api119A3MutationCommand::matches());
        if ($failures === 1) {
            $I->seeResponseCodeIs(204);
            $expectedRows = 0;
        } else {
            $I->seeResponseCodeIs(409);
            $body = $I->grabJsonResponse();
            Assert::assertSame('item_contention', $body['error_code']);
            Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $body['reference']));
            $expectedRows = 1;
        }

        Assert::assertSame($expectedRows, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $this->submissionId]
        )->queryScalar());
        foreach (['submission_new_resources', 'submission_reuse_resources'] as $table) {
            Assert::assertSame($expectedRows, (int)\Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM ' . $table . ' WHERE submission_id = :id',
                [':id' => $this->submissionId]
            )->queryScalar(), $table);
        }
        Api119A3MutationCommand::clearConfiguration();
    }

    /**
     * @example {"actor":"staff","role":"staff","status":"draft","expected":403,"message":"Only the faculty owner or proxy may discard a draft"}
     * @example {"actor":"other-faculty","role":"faculty","status":"draft","expected":403,"message":"Only the faculty owner or an editing proxy may discard a draft"}
     * @example {"actor":"staff","role":"staff","status":"submitted","expected":409,"error_code":"not_a_draft"}
     */
    public function deleteKeepsStatusAndAuthorizationPrecedence(FunctionalTester $I, \Codeception\Example $example)
    {
        if ($example['status'] !== 'draft') {
            \Yii::$app->db->createCommand()->update('faculty_submissions', [
                'status' => $example['status'],
            ], ['submission_id' => $this->submissionId])->execute();
        }
        $actorId = $this->ownerId . '-' . $example['actor'];
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token($actorId, $example['role']));
        $I->sendJsonRequest('DELETE', 'faculty-draft/delete', [], ['id' => $this->uuid]);
        $I->seeResponseCodeIs((int)$example['expected']);
        $body = $I->grabJsonResponse();
        if (isset($example['error_code'])) {
            Assert::assertSame($example['error_code'], $body['error_code']);
        } else {
            Assert::assertSame($example['message'], $body['message']);
        }
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $this->submissionId]
        )->queryScalar());
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM submission_new_resources WHERE submission_id = :id',
            [':id' => $this->submissionId]
        )->queryScalar());
    }

    private function token($username, $role)
    {
        return \Firebase\JWT\JWT::encode([
            'iat' => time() - 1,
            'exp' => time() + 3600,
            'username' => $username,
            'role' => $role,
            'id' => $username,
        ], getenv('JWT_SECRET_KEY'), 'HS256');
    }
}
