<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/TestSubmissionFixture.php';
require_once __DIR__ . '/../_support/Api116AFixture.php';
require_once __DIR__ . '/../_support/Api116B3c3fFacultyDraftRetrySupport.php';

use app\models\FacultySubmission;
use app\services\FacultyDraftService;
use app\services\SubmissionOwnershipPolicy;
use PHPUnit\Framework\Assert;
use yii\db\Connection;

/** Pins faculty write replay, exhaustion responses, and current lock order. */
class Api116B3c3fFacultyDraftRetryCest extends BaseFunctionalCest
{
    use Api116B3c3fFacultyDraftRetrySupport;

    private $restoreConnection;
    private $originalLogger;
    private $logger;
    private $originalCommandClass;
    private $fixture;
    private $ownerIds = [];
    private $submissionUuids = [];
    private $rollbackHandler;

    public function _before(FunctionalTester $I)
    {
        $this->restoreConnection = Api116B1CommittedConnection::swap();
        parent::_before($I);
        $this->originalLogger = \Yii::getLogger();
        $this->logger = new \yii\log\Logger();
        $this->logger->flushInterval = 0;
        \Yii::setLogger($this->logger);
        $this->fixture = new Api116AFixture('test-api116b3c3f-' . substr(md5(uniqid('', true)), 0, 8) . '-');
        $this->originalCommandClass = \Yii::$app->db->commandClass;
    }

    public function _after(FunctionalTester $I)
    {
        try {
            if ($this->rollbackHandler !== null) {
                \Yii::$app->db->off(Connection::EVENT_ROLLBACK_TRANSACTION, $this->rollbackHandler);
            }
            \Yii::$app->db->commandClass = $this->originalCommandClass;
            foreach (array_unique($this->submissionUuids) as $uuid) {
                TestSubmissionFixture::delete($uuid);
            }
            foreach (array_unique($this->ownerIds) as $ownerId) {
                $this->deleteOwnerSubmissions($ownerId);
            }
        } finally {
            try {
                $this->fixture->cleanup();
            } finally {
                try {
                    \Yii::setLogger($this->originalLogger);
                } finally {
                    if ($this->restoreConnection) {
                        call_user_func($this->restoreConnection);
                    }
                }
            }
        }
    }

    /** @dataProvider _facultyWriteRoutes */
    public function exhaustedFacultyWritesReturnSaveContentionWithoutChangingRows(
        FunctionalTester $I,
        \Codeception\Example $example
    ) {
        list($route) = $example[0];
        $ownerId = $this->ownerId($route);
        $data = $this->payload();
        $uuid = null;
        $submissionId = null;
        if ($route !== 'create') {
            $uuid = $this->createDraftFixture($ownerId, $data);
            $submissionId = $this->submissionId($uuid);
        }
        $before = $route === 'create'
            ? $this->submissionTableCounts()
            : $this->submissionSnapshot($submissionId);
        $payloads = new Api116B3c3fFaultingPayloadService(function () {
            return $this->deadlock();
        });
        $service = new FacultyDraftService(new SubmissionOwnershipPolicy(), $payloads);
        $actor = $route === 'update'
            ? ['user_id' => $ownerId, 'role' => 'faculty']
            : ['user_id' => 'test-api116b3c3f-staff', 'role' => 'staff'];
        if ($route === 'create') {
            $actor['user_id'] = $ownerId;
        } elseif ($route === 'submit') {
            $data['acting_for_faculty_id'] = $ownerId;
        } else {
            $data['draft_version'] = 1;
        }

        \Yii::$app->response->statusCode = 200;
        $logStart = count($this->logger->messages);
        if ($route === 'create') {
            $result = $service->create($actor, $data);
            $status = $result['status_code'];
            $body = $result['body'];
        } elseif ($route === 'update') {
            $submission = FacultySubmission::findOne($submissionId);
            $body = $service->updateDraft($submission, $actor, $data);
            $status = \Yii::$app->response->statusCode;
        } else {
            $body = $service->submitComplete($actor, $data);
            $status = \Yii::$app->response->statusCode;
        }

        Assert::assertSame(409, $status, 'The retry budget must end in a conflict on ' . $route . '.');
        Assert::assertSame([
            'error_code' => 'save_contention',
            'message' => 'Items kept changing. Your changes are still here; try saving again.',
            'reference' => $body['reference'],
        ], $body);
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $body['reference']));
        Assert::assertSame(3, $payloads->calls, 'Each faculty writer must replay exactly three failed attempts.');
        $logs = array_slice($this->logger->messages, $logStart);
        Assert::assertTrue((bool)array_filter($logs, function ($entry) use ($body) {
            return strpos($entry[0], $body['reference']) !== false && strpos($entry[0], 'Deadlock') !== false;
        }), 'The deadlock cause must be logged with the returned reference.');

        if ($route === 'create') {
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

    public function updateReplayChecksTheCompetingSaveVersion(FunctionalTester $I)
    {
        $ownerId = $this->ownerId('competing-save');
        $data = $this->payload();
        $uuid = $this->createDraftFixture($ownerId, $data);
        $submissionId = $this->submissionId($uuid);
        $observer = Api116B1CommittedConnection::open(\Yii::$app->db, [\PDO::ATTR_CASE => \PDO::CASE_NATURAL]);
        $competitorCommitted = false;
        $this->rollbackHandler = function () use ($observer, $submissionId, &$competitorCommitted) {
            if ($competitorCommitted) {
                return;
            }
            $observer->createCommand()->update('faculty_submissions', [
                'draft_version' => 2,
                'submission_notes' => 'Synthetic competing save',
            ], ['submission_id' => $submissionId])->execute();
            $competitorCommitted = true;
        };
        \Yii::$app->db->on(Connection::EVENT_ROLLBACK_TRANSACTION, $this->rollbackHandler);
        \Yii::$app->response->statusCode = 200;
        $payloads = new Api116B3c3fFaultingPayloadService(function () {
            return $this->deadlock();
        }, 1);

        try {
            $result = (new FacultyDraftService(new SubmissionOwnershipPolicy(), $payloads))->updateDraft(
                FacultySubmission::findOne($submissionId),
                ['user_id' => $ownerId, 'role' => 'faculty'],
                array_merge($data, ['draft_version' => 1])
            );
        } finally {
            $observer->close();
        }

        Assert::assertTrue($competitorCommitted, 'The competing save must commit between retry attempts.');
        Assert::assertSame(1, $payloads->calls, 'The replay must stop at the current draft-version check.');
        Assert::assertSame(409, \Yii::$app->response->statusCode);
        Assert::assertSame(['error_code' => 'draft_conflict', 'draft_version' => 2], $result);
        Assert::assertSame('Synthetic competing save', \Yii::$app->db->createCommand(
            'SELECT submission_notes FROM faculty_submissions WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar());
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
