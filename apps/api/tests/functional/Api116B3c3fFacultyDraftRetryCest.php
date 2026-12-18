<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/TestSubmissionFixture.php';
require_once __DIR__ . '/../_support/Api116AFixture.php';
require_once __DIR__ . '/../_support/Api116B3c3fFacultyDraftRetrySupport.php';

use app\models\FacultySubmission;
use app\services\FacultyDraftService;
use app\services\SubmissionOwnershipPolicy;
use PHPUnit\Framework\Assert;

/** Pins faculty write replay, exhaustion responses, and current lock order. */
class Api116B3c3fFacultyDraftRetryCest extends BaseFunctionalCest
{
    use Api116B3c3fFacultyDraftRetrySupport;
    use Api116B3c3fRetryLifecycle;

    /** @dataProvider _facultyWriteRoutes */
    public function exhaustedFacultyRoutesHideSqlAndRollBackThreePartialWrites(
        FunctionalTester $I,
        \Codeception\Example $example
    ) {
        list($route) = $example[0];
        $ownerId = $this->ownerId($route);
        $data = $this->payload();
        $uuid = null;
        $submissionId = null;
        if ($route === 'update') {
            $decoyOwner = $this->ownerId('null-uuid-decoy');
            $decoyUuid = $this->createDraftFixture($decoyOwner, $data);
            \Yii::$app->db->createCommand()->update('faculty_submissions', [
                'submission_uuid' => null,
            ], ['submission_uuid' => $decoyUuid])->execute();
            $decoyId = (int)\Yii::$app->db->createCommand(
                'SELECT submission_id FROM faculty_submissions WHERE shibboleth_user_id = :owner',
                [':owner' => $decoyOwner]
            )->queryScalar();
            $uuid = $this->createDraftFixture($ownerId, $data);
            $submissionId = $this->submissionId($uuid);
            \Yii::$app->db->createCommand()->update('faculty_submissions', [
                'submission_uuid' => null,
            ], ['submission_id' => $submissionId])->execute();
            Assert::assertLessThan($submissionId, $decoyId,
                'The earlier UUID-less row catches retries that rediscover by NULL UUID.');
        } elseif ($route === 'submit') {
            $data['acting_for_faculty_id'] = $ownerId;
        }
        $before = $route !== 'update'
            ? $this->submissionTableCounts()
            : $this->submissionSnapshot($submissionId);
        if ($route === 'update') {
            $data['draft_version'] = 1;
        }

        \Yii::$app->db->commandClass = Api116B3c3fFaultingCommand::class;
        Api116B3c3fFaultingCommand::arm(3);
        $role = $route === 'update' ? 'faculty' : 'staff';
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->tokenFor($ownerId, $role));
        $logStart = count($this->logger->messages);
        if ($route === 'create') {
            $I->sendJsonRequest('POST', 'faculty-submission/draft', $data);
        } elseif ($route === 'update') {
            $I->sendJsonRequest('PUT', 'faculty-submission/' . $submissionId, $data);
        } else {
            $I->sendJsonRequest('POST', 'faculty-submission/submit-complete', $data);
        }

        $body = $I->grabJsonResponse();
        Assert::assertSame(409, \Yii::$app->response->statusCode, json_encode($body));
        Assert::assertSame([
            'error_code' => 'save_contention',
            'message' => 'Items kept changing. Your changes are still here; try saving again.',
            'reference' => $body['reference'],
        ], $body);
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $body['reference']));
        Assert::assertSame(3, Api116B3c3fFaultingCommand::$calls,
            'Each HTTP writer must replay exactly three failed attempts after a partial item write.');
        Assert::assertFalse(strpos(json_encode($body), 'submission_new_resources') !== false,
            'The serialized contention body must not expose SQL or table names.');
        $logs = array_slice($this->logger->messages, $logStart);
        Assert::assertTrue((bool)array_filter($logs, function ($entry) use ($body) {
            return strpos($entry[0], $body['reference']) !== false && strpos($entry[0], 'Deadlock') !== false;
        }), 'The deadlock cause must be logged with the returned reference.');

        if ($route === 'create' || $route === 'submit') {
            Assert::assertSame($before, $this->submissionTableCounts());
            Assert::assertSame(0, $this->ownerRowCount($ownerId));
        } else {
            Assert::assertSame($before, $this->submissionSnapshot($submissionId));
        }
        Assert::assertSame(0, Api116B1CommittedConnection::level());
    }

    public function submitCompleteHidesUnexpectedSqlErrorsBehindReference(FunctionalTester $I)
    {
        $ownerId = $this->ownerId('generic-error');
        $data = $this->payload();
        $data['acting_for_faculty_id'] = $ownerId;
        $payloads = new Api116B3c3fFaultingPayloadService(function () {
            return new \RuntimeException('Synthetic SQL failure: SELECT 999000001 from synthetic_table');
        }, 1);
        $service = new FacultyDraftService(new SubmissionOwnershipPolicy(), $payloads);
        \Yii::$app->response->statusCode = 200;
        $logStart = count($this->logger->messages);

        $body = $service->submitComplete(
            ['user_id' => 'test-api116b3c3f-staff', 'role' => 'staff'],
            $data
        );

        Assert::assertSame(400, \Yii::$app->response->statusCode);
        Assert::assertSame(['message', 'reference'], array_keys($body));
        Assert::assertSame('Failed to create submission.', $body['message']);
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $body['reference']));
        Assert::assertFalse(strpos(json_encode($body), 'SELECT 999000001') !== false);
        $logs = array_slice($this->logger->messages, $logStart);
        Assert::assertTrue((bool)array_filter($logs, function ($entry) use ($body) {
            return strpos($entry[0], $body['reference']) !== false
                && strpos($entry[0], 'Synthetic SQL failure') !== false;
        }));
        Assert::assertSame(0, $this->ownerRowCount($ownerId));
        Assert::assertSame(0, Api116B1CommittedConnection::level());
    }

    public function linkedDraftLocksOfferingBeforeSubmission(FunctionalTester $I)
    {
        $ownerId = $this->ownerId('offering-order');
        $offeringId = $this->fixture->createOffering('offering-order');
        $data = $this->payload();
        $uuid = $this->createDraftFixture($ownerId, $data, $offeringId);
        $submissionId = $this->submissionId($uuid);
        $listingId = $ownerId . '-listing';
        $proxyId = $ownerId . '-proxy';
        $db = \Yii::$app->db;
        $db->createCommand()->update('faculty_submissions', [
            'folio_course_listing_id' => $listingId,
        ], ['submission_id' => $submissionId])->execute();
        $db->createCommand()->insert('faculty_proxy_permissions', [
            'faculty_shibboleth_id' => $ownerId,
            'proxy_shibboleth_id' => $proxyId,
            'permission_type' => \app\models\FacultyProxyPermission::PERMISSION_SPECIFIC_COURSES,
            'status' => \app\models\FacultyProxyPermission::STATUS_ACTIVE,
        ])->execute();
        $permissionId = (int)$db->getLastInsertID();
        $db->createCommand()->insert('faculty_proxy_course_permissions', [
            'permission_id' => $permissionId,
            'folio_course_listing_id' => $listingId,
        ])->execute();
        \Yii::$app->db->commandClass = Api116B3fRecordingCommand::class;
        Api116B3fRecordingCommand::resetQueries();
        \Yii::$app->response->statusCode = 200;

        $result = (new FacultyDraftService())->updateDraft(
            FacultySubmission::findOne($submissionId),
            ['user_id' => $proxyId, 'role' => 'faculty'],
            array_merge($data, ['draft_version' => 1])
        );

        Assert::assertSame(2, $result['draft_version']);
        $queries = Api116B3fRecordingCommand::queries();
        $offeringLock = $this->queryIndex($queries, '/FROM `?course_offerings`?.*FOR UPDATE/i');
        $submissionLock = $this->queryIndex(
            $queries,
            '/FROM `?faculty_submissions`? WHERE `?submission_id`? = .*FOR UPDATE/i'
        );
        Assert::assertNotNull($offeringLock);
        Assert::assertNotNull($submissionLock);
        Assert::assertLessThan($submissionLock, $offeringLock);
        $permissionLock = $this->queryIndex($queries, '/FROM `?faculty_proxy_permissions`?.*FOR UPDATE/i');
        $scopeLock = $this->queryIndex($queries, '/FROM `?faculty_proxy_course_permissions`?.*FOR UPDATE/i');
        Assert::assertNotNull($permissionLock);
        Assert::assertNotNull($scopeLock);
        Assert::assertLessThan($permissionLock, $submissionLock);
        Assert::assertLessThan($scopeLock, $permissionLock);
    }

}
