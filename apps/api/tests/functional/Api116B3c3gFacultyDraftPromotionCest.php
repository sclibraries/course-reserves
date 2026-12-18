<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/TestSubmissionFixture.php';
require_once __DIR__ . '/../_support/Api116B3c3gPromotionHelpers.php';

use app\services\FolioService;
use app\services\SubmissionPayloadService;
use PHPUnit\Framework\Assert;

/** Exercises routed faculty draft promotion retries and rollback. */
class Api116B3c3gFacultyDraftPromotionCest extends BaseFunctionalCest
{
    private $restoreConnection;
    private $originalUrlManager;
    private $originalLogger;
    private $logger;
    private $originalCommandClass;
    private $submissionUuids = [];
    private $rosterRows = [];

    public function _before(FunctionalTester $I)
    {
        $this->restoreConnection = Api116B1CommittedConnection::swap();
        parent::_before($I);
        $this->originalUrlManager = $this->useProductionRouter();
        $this->originalLogger = \Yii::getLogger();
        $this->logger = new \yii\log\Logger();
        $this->logger->flushInterval = 0;
        \Yii::setLogger($this->logger);
        $this->originalCommandClass = \Yii::$app->db->commandClass;
        \Yii::$container->set(FolioService::class, new Api116B3c3gPromotionFolioService());
    }

    public function _after(FunctionalTester $I)
    {
        try {
            \Yii::$app->db->commandClass = $this->originalCommandClass;
            $this->restoreProductionRouter($this->originalUrlManager);
            foreach (array_unique($this->submissionUuids) as $uuid) {
                $submissionId = (int)\Yii::$app->db->createCommand(
                    'SELECT submission_id FROM faculty_submissions WHERE submission_uuid = :uuid',
                    [':uuid' => $uuid]
                )->queryScalar();
                if ($submissionId) {
                    \Yii::$app->db->createCommand()->delete(
                        'submission_publication_state', ['submission_id' => $submissionId]
                    )->execute();
                }
                TestSubmissionFixture::delete($uuid);
            }
        } finally {
            try {
                foreach ($this->rosterRows as $row) {
                    \Yii::$app->db->createCommand()->delete('course_assignments', $row)->execute();
                }
            } finally {
                try {
                    \Yii::$container->clear(FolioService::class);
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
    }

    public function promotionRetriesAfterPublicationInsertDeadlockAndSavesLockedModel(FunctionalTester $I)
    {
        $fixture = $this->draftFixture('retry-success', true);
        \Yii::$app->db->commandClass = Api116B3c3gPromotionFaultingCommand::class;
        Api116B3c3gPromotionFaultingCommand::arm(1);
        $this->submit($I, $fixture);
        $body = $I->grabJsonResponse();

        Assert::assertSame(200, \Yii::$app->response->statusCode, json_encode($body));
        Assert::assertSame(['status' => 'submitted'], $body);
        Assert::assertSame(1, Api116B3c3gPromotionFaultingCommand::$faultHits);
        Assert::assertSame(2, Api116B3c3gPromotionFaultingCommand::$parentUpdates,
            'The parent row must be saved again from the newly locked model on attempt two.');
        Assert::assertSame(3, Api116B3c3gPromotionFaultingCommand::$insertCalls);

        $submission = \Yii::$app->db->createCommand(
            'SELECT status, submitted_at, email_confirmation_status, email_confirmation_requested_at '
            . 'FROM faculty_submissions WHERE submission_id = :id', [':id' => $fixture['submission_id']]
        )->queryOne();
        Assert::assertSame('submitted', $submission['status']);
        Assert::assertNotEmpty($submission['submitted_at']);
        Assert::assertSame('requested', $submission['email_confirmation_status']);
        Assert::assertNotEmpty($submission['email_confirmation_requested_at']);

        $itemId = (int)\Yii::$app->db->createCommand(
            'SELECT id FROM submission_new_resources WHERE submission_id = :id',
            [':id' => $fixture['submission_id']]
        )->queryScalar();
        $state = \Yii::$app->db->createCommand(
            'SELECT item_kind, item_id, submission_id, workflow_revision '
            . 'FROM submission_publication_state WHERE submission_id = :id ORDER BY item_kind, item_id',
            [':id' => $fixture['submission_id']]
        )->queryAll();
        Assert::assertSame([['new', $itemId, $fixture['submission_id'], 1]], array_map(function ($row) {
            return [$row['item_kind'], (int)$row['item_id'], (int)$row['submission_id'], (int)$row['workflow_revision']];
        }, $state));
        Assert::assertSame(0, Api116B1CommittedConnection::level());
    }

    public function exhaustedPromotionRollsBackTheParentAndPublicationState(FunctionalTester $I)
    {
        $fixture = $this->draftFixture('retry-exhausted', true);
        $before = $this->promotionSnapshot($fixture['submission_id']);
        \Yii::$app->db->commandClass = Api116B3c3gPromotionFaultingCommand::class;
        Api116B3c3gPromotionFaultingCommand::arm(3);
        $logStart = count($this->logger->messages);

        $this->submit($I, $fixture);
        $body = $I->grabJsonResponse();
        Assert::assertSame(409, \Yii::$app->response->statusCode, json_encode($body));
        Assert::assertSame([
            'error_code' => 'save_contention',
            'message' => 'Items kept changing. Your changes are still here; try saving again.',
            'reference' => $body['reference'],
        ], $body);
        Assert::assertSame(3, Api116B3c3gPromotionFaultingCommand::$faultHits);
        Assert::assertSame(3, Api116B3c3gPromotionFaultingCommand::$parentUpdates);
        Assert::assertSame(0, Api116B1CommittedConnection::level());
        Assert::assertSame($before, $this->promotionSnapshot($fixture['submission_id']));

        $logs = array_slice($this->logger->messages, $logStart);
        Assert::assertTrue((bool)array_filter($logs, function ($entry) use ($body) {
            return strpos($entry[0], $body['reference']) !== false && strpos($entry[0], 'Deadlock') !== false;
        }), 'The deadlock cause must be logged with the returned reference.');
        Assert::assertFalse(strpos(json_encode($body), 'submission_publication_state') !== false);
    }

    public function staffSubmitOfDraftIsForbiddenAndChangesNothing(FunctionalTester $I)
    {
        $fixture = $this->draftFixture('staff-forbidden', true);
        $before = $this->promotionSnapshot($fixture['submission_id']);
        $this->submit($I, ['uuid' => $fixture['uuid'], 'actor' => [
            'username' => 'test-api116b3c3g-staff', 'role' => 'staff', 'internal_id' => '',
        ]]);

        Assert::assertSame(403, \Yii::$app->response->statusCode, json_encode($I->grabJsonResponse()));
        Assert::assertSame($before, $this->promotionSnapshot($fixture['submission_id']));
    }

    private function draftFixture($suffix, $emailConfirmation)
    {
        $ownerId = 'test-api116b3c3g-' . $suffix . '-' . substr(md5(uniqid('', true)), 0, 8);
        $smithId = sprintf('999%06d', mt_rand(0, 999999));
        $courseId = 'TST-116B3G-01';
        $period = 'AP_209909';
        $this->rosterRows[] = [
            'academic_period' => $period,
            'course_id' => $courseId,
            'smith_id' => $smithId,
        ];
        \Yii::$app->db->createCommand()->insert('course_assignments', [
            'academic_period' => $period,
            'course_id' => $courseId,
            'course_title' => 'Synthetic API-116B3c3g promotion course',
            'smith_id' => $smithId,
            'role' => 'Instructor',
        ])->execute();

        $uuid = $this->syntheticUuid();
        $this->submissionUuids[] = $uuid;
        $payload = [
            'its_course_id' => $courseId,
            'academic_period' => $period,
            'courseInfo' => [
                'courseCode' => 'TST 116B3G',
                'courseTitle' => 'Synthetic API-116B3c3g promotion course',
                'term' => 'Synthetic API-116B3c3g term',
                'section' => '01',
                'instructors' => 'Synthetic API-116B3c3g Faculty',
            ],
            'resources' => [[
                'resource_data' => ['title' => 'Synthetic API-116B3c3g reading'],
                'display_order' => 0,
            ]],
            'folders' => [],
            'metadata' => [
                'emailConfirmation' => $emailConfirmation,
                'submittedBy' => ['fullName' => 'Synthetic API-116B3c3g Faculty'],
                'totalItems' => 1,
                'totalFolders' => 0,
                'ungroupedItems' => 1,
            ],
        ];
        $submissionId = TestSubmissionFixture::create($uuid, $ownerId, [
            'term_code' => $payload['courseInfo']['term'],
            'course_code' => $payload['courseInfo']['courseCode'],
            'section' => $payload['courseInfo']['section'],
            'course_title' => $payload['courseInfo']['courseTitle'],
            'its_course_id' => $courseId,
            'academic_period' => $period,
            'status' => 'draft',
            'draft_version' => 1,
        ]);
        (new SubmissionPayloadService())->replace($submissionId, $payload, ['user_id' => $ownerId]);
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM submission_publication_state WHERE submission_id = :id',
            [':id' => $submissionId]
        )->queryScalar(), 'The promotion fixture must start without publication state.');

        return [
            'uuid' => $uuid,
            'submission_id' => $submissionId,
            'owner_id' => $ownerId,
            'smith_id' => $smithId,
            'actor' => [
                'username' => $ownerId,
                'role' => 'faculty',
                'internal_id' => $smithId,
            ],
        ];
    }

    private function submit(FunctionalTester $I, array $fixture)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token($fixture['actor']));
        $I->sendJsonRequest('POST', 'faculty-submission/' . $fixture['uuid'] . '/submit', []);
    }

    private function token(array $actor)
    {
        $now = time();
        return \Firebase\JWT\JWT::encode([
            'iat' => $now - 1,
            'exp' => $now + 3600,
            'username' => $actor['username'],
            'role' => $actor['role'],
            'id' => $actor['username'],
            'full_name' => 'Synthetic API-116B3c3g Faculty',
            'email' => $actor['username'] . '@example.test',
            'institution' => 'SM',
            'internal_id' => $actor['internal_id'],
        ], getenv('JWT_SECRET_KEY'), 'HS256');
    }

    private function promotionSnapshot($submissionId)
    {
        return [
            'submission' => \Yii::$app->db->createCommand(
                'SELECT status, draft_version, submitted_at, email_confirmation_status, '
                . 'email_confirmation_requested_at, email_confirmation_queued_at, email_confirmation_sent_at, '
                . 'email_confirmation_failed_at, email_confirmation_error_at, email_confirmation_error, '
                . 'email_confirmation_sent FROM faculty_submissions WHERE submission_id = :id',
                [':id' => $submissionId]
            )->queryOne(),
            'publication_state' => \Yii::$app->db->createCommand(
                'SELECT item_kind, item_id FROM submission_publication_state '
                . 'WHERE submission_id = :id ORDER BY item_kind, item_id',
                [':id' => $submissionId]
            )->queryAll(),
        ];
    }
}
