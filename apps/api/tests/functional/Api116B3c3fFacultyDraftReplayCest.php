<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/TestSubmissionFixture.php';
require_once __DIR__ . '/../_support/Api116AFixture.php';
require_once __DIR__ . '/../_support/Api116B3c3fFacultyDraftRetrySupport.php';

use app\models\FacultySubmission;
use app\services\FacultyDraftWriteLock;
use app\services\FacultyDraftService;
use app\services\SubmissionOwnershipPolicy;
use app\services\SubmissionPayloadService;
use PHPUnit\Framework\Assert;

/** Pins replay after a concurrent save or a changed linked parent snapshot. */
class Api116B3c3fFacultyDraftReplayCest extends BaseFunctionalCest
{
    use Api116B3c3fFacultyDraftRetrySupport;
    use Api116B3c3fRetryLifecycle;

    public function updateReplaySeesAnIndependentCompetingSave(FunctionalTester $I)
    {
        $ownerId = $this->ownerId('competing-save');
        $data = $this->payload();
        $uuid = $this->createDraftFixture($ownerId, $data);
        $submissionId = $this->submissionId($uuid);
        $submission = FacultySubmission::findOne($submissionId);
        $mainConnectionId = (int)\Yii::$app->db->createCommand('SELECT CONNECTION_ID()')->queryScalar();
        $observer = null;
        $competitorCommitted = false;
        $transactionLevelAtCommit = null;
        $observerConnectionId = null;
        \Yii::$app->db->commandClass = Api116B3fRecordingCommand::class;
        Api116B3fRecordingCommand::resetQueries();
        Api116B3fRecordingCommand::setQueryObserver(function ($sql) use (
            $submissionId,
            &$observer,
            &$competitorCommitted,
            &$transactionLevelAtCommit,
            &$observerConnectionId
        ) {
            $transaction = \Yii::$app->db->getTransaction();
            if ($competitorCommitted || $transaction === null || !$transaction->isActive
                || stripos($sql, 'FOR UPDATE') !== false
                || !preg_match('/^SELECT \* FROM `?faculty_submissions`?/i', $sql)
                || !preg_match('/submission_id/i', $sql)
            ) {
                return;
            }
            $transactionLevelAtCommit = $transaction->level;
            $observer = Api116B1CommittedConnection::unforced(\Yii::$app->db);
            $observer->open();
            $observerConnectionId = (int)$observer->createCommand('SELECT CONNECTION_ID()')->queryScalar();
            $observer->beginTransaction();
            $observer->createCommand()->update('faculty_submissions', [
                'draft_version' => 2,
                'submission_notes' => 'Synthetic competing save',
            ], ['submission_id' => $submissionId])->execute();
            $observer->createCommand()->update('submission_new_resources', [
                'resource_data' => json_encode(['title' => 'Synthetic competing payload']),
            ], ['submission_id' => $submissionId])->execute();
            $observer->getTransaction()->commit();
            $competitorCommitted = true;
        });
        \Yii::$app->response->statusCode = 200;
        $staleData = array_merge($data, ['draft_version' => 1]);
        $staleData['resources'][0]['resource_data']['title'] = 'Synthetic stale payload';

        try {
            $result = (new FacultyDraftService(new SubmissionOwnershipPolicy()))->updateDraft(
                $submission,
                ['user_id' => $ownerId, 'role' => 'faculty'],
                $staleData
            );
        } finally {
            Api116B3fRecordingCommand::setQueryObserver(null);
            \Yii::$app->db->commandClass = $this->originalCommandClass;
            if ($observer !== null) {
                $observer->close();
            }
        }

        Assert::assertTrue($competitorCommitted, 'The competing save must commit during the first attempt.');
        Assert::assertSame(1, $transactionLevelAtCommit, 'The competing commit must see an active first attempt.');
        Assert::assertNotSame($mainConnectionId, $observerConnectionId,
            'The competing save must use a distinct database connection.');
        Assert::assertSame(409, \Yii::$app->response->statusCode, json_encode($result));
        Assert::assertSame(['error_code' => 'draft_conflict', 'draft_version' => 2], $result);
        Assert::assertSame('Synthetic competing save', \Yii::$app->db->createCommand(
            'SELECT submission_notes FROM faculty_submissions WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar());
        $payload = \Yii::$app->db->createCommand(
            'SELECT resource_data FROM submission_new_resources WHERE submission_id = :id',
            [':id' => $submissionId]
        )->queryScalar();
        Assert::assertSame('Synthetic competing payload', json_decode($payload, true)['title']);
        Assert::assertSame(0, Api116B1CommittedConnection::level());
    }

    public function linkedExistingDraftReplayLocksOfferingFirst(FunctionalTester $I)
    {
        foreach (['create', 'submit'] as $route) {
            $ownerId = $this->ownerId('linked-replay-' . $route);
            $offeringId = $this->fixture->createOffering('linked-replay-' . $route);
            $data = $this->payload();
            $uuid = $this->createDraftFixture($ownerId, $data, $offeringId);
            $submissionId = $this->submissionId($uuid);
            Assert::assertSame('linked', \Yii::$app->db->createCommand(
                'SELECT link_state FROM faculty_submissions WHERE submission_id = :id',
                [':id' => $submissionId]
            )->queryScalar());
            if ($route === 'submit') {
                $data['acting_for_faculty_id'] = $ownerId;
            }
            $contexts = new Api116B3c3fChangingFacultySubmissionContext($submissionId);
            $ownership = new SubmissionOwnershipPolicy();
            $service = new FacultyDraftService(
                $ownership,
                new SubmissionPayloadService(),
                $contexts,
                null,
                new FacultyDraftWriteLock($contexts)
            );
            $actor = ['user_id' => $ownerId, 'role' => 'staff'];
            \Yii::$app->db->commandClass = Api116B3fRecordingCommand::class;
            Api116B3fRecordingCommand::resetQueries();
            \Yii::$app->response->statusCode = 200;

            if ($route === 'create') {
                $result = $service->create($actor, $data);
                Assert::assertSame(200, $result['status_code']);
                Assert::assertTrue($result['body']['existing']);
            } else {
                $result = $service->submitComplete($actor, $data);
                Assert::assertSame(200, \Yii::$app->response->statusCode);
                Assert::assertTrue($result['success']);
            }

            Assert::assertTrue($contexts->mutated, 'Discovery must change before the first parent lock.');
            Assert::assertSame(1, $contexts->transactionLevelAtMutation);
            Assert::assertNotSame(
                (int)\Yii::$app->db->createCommand('SELECT CONNECTION_ID()')->queryScalar(),
                $contexts->observerConnectionId
            );
            $queries = Api116B3fRecordingCommand::queries();
            $offeringLocks = $this->queryIndexes($queries, '/FROM `?course_offerings`?.*FOR UPDATE/i');
            $submissionLocks = $this->queryIndexes(
                $queries,
                '/FROM `?faculty_submissions`? WHERE `?submission_id`? = .*FOR UPDATE/i'
            );
            Assert::assertCount(2, $offeringLocks, 'A changed snapshot must replay the offering lock.');
            Assert::assertCount(2, $submissionLocks, 'A changed snapshot must replay the submission lock.');
            foreach ([0, 1] as $attempt) {
                Assert::assertLessThan($submissionLocks[$attempt], $offeringLocks[$attempt]);
            }
            Assert::assertSame(
                $route === 'create' ? 'draft' : 'submitted',
                \Yii::$app->db->createCommand(
                    'SELECT status FROM faculty_submissions WHERE submission_id = :id',
                    [':id' => $submissionId]
                )->queryScalar()
            );
            Assert::assertSame('Synthetic discovery race update', \Yii::$app->db->createCommand(
                'SELECT submission_notes FROM faculty_submissions WHERE submission_id = :id',
                [':id' => $submissionId]
            )->queryScalar());
            Assert::assertSame(0, Api116B1CommittedConnection::level());
        }
    }
}
