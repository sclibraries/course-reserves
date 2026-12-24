<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/TestSubmissionFixture.php';
require_once __DIR__ . '/../_support/Api116B3c3gPromotionHelpers.php';

use app\services\FolioService;
use PHPUnit\Framework\Assert;

/** Exercises routed faculty draft promotion retries and rollback. */
class Api116B3c3gFacultyDraftPromotionCest extends BaseFunctionalCest
{
    use Api116B3c3gPromotionTestSupport;

    private $restoreConnection;
    private $originalUrlManager;
    private $originalLogger;
    private $logger;
    private $originalCommandClass;
    private $submissionUuids = [];
    private $rosterRows = [];
    private $proxyRows = [];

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
        Api116B3c3gPromotionFolioService::resetTermCalls();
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
                foreach ($this->proxyRows as $row) {
                    \Yii::$app->db->createCommand()->delete('faculty_proxy_permissions', $row)->execute();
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
        Assert::assertSame([0], Api116B3c3gPromotionFolioService::$termCallLevels);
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

    public function coInstructorDraftUpdateLoadsTermsBeforeTransaction(FunctionalTester $I)
    {
        $fixture = $this->draftFixture('co-instructor-update', true);
        $smithId = sprintf('998%06d', mt_rand(0, 999999));
        $this->addRosterRow($fixture['period'], $fixture['course_id'], $smithId);
        $actor = [
            'username' => 'test-api116b3c3g-co-' . substr(md5(uniqid('', true)), 0, 8),
            'role' => 'faculty',
            'internal_id' => $smithId,
        ];

        $this->updateDraftRoute($I, $fixture, $actor);
        Assert::assertSame(200, \Yii::$app->response->statusCode, json_encode($I->grabJsonResponse()));
        Assert::assertNotEmpty(Api116B3c3gPromotionFolioService::$termCallLevels);
        Assert::assertSame(
            array_fill(0, count(Api116B3c3gPromotionFolioService::$termCallLevels), 0),
            Api116B3c3gPromotionFolioService::$termCallLevels
        );
    }

    public function removedCoInstructorIsRejectedAfterTermsWarm(FunctionalTester $I)
    {
        $fixture = $this->draftFixture('co-instructor-removed', true);
        $smithId = sprintf('998%06d', mt_rand(0, 999999));
        $row = $this->addRosterRow($fixture['period'], $fixture['course_id'], $smithId);
        $actor = [
            'username' => 'test-api116b3c3g-removed-' . substr(md5(uniqid('', true)), 0, 8),
            'role' => 'faculty',
            'internal_id' => $smithId,
        ];
        Api116B3c3gPromotionFolioService::deleteRosterOnCall(2, $row);

        $this->updateDraftRoute($I, $fixture, $actor);
        Assert::assertSame(403, \Yii::$app->response->statusCode, json_encode($I->grabJsonResponse()));
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT draft_version FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $fixture['submission_id']]
        )->queryScalar());
        Assert::assertSame([0, 0], Api116B3c3gPromotionFolioService::$termCallLevels);
    }

    /** @dataProvider _ownerAndEditingProxyCases */
    public function ownerAndEditingProxyAutosavesSkipTermLookup(
        FunctionalTester $I,
        \Codeception\Example $example
    ) {
        list($actorType) = $example[0];
        $fixture = $this->draftFixture('no-terms-' . $actorType, true);
        $actor = $fixture['actor'];
        if ($actorType === 'proxy') {
            $actor = [
                'username' => 'test-api116b3c3g-proxy-' . substr(md5(uniqid('', true)), 0, 8),
                'role' => 'faculty',
                'internal_id' => sprintf('997%06d', mt_rand(0, 999999)),
            ];
            $row = [
                'faculty_shibboleth_id' => $fixture['owner_id'],
                'proxy_shibboleth_id' => $actor['username'],
                'permission_type' => \app\models\FacultyProxyPermission::PERMISSION_FULL_ACCESS,
                'status' => \app\models\FacultyProxyPermission::STATUS_ACTIVE,
            ];
            \Yii::$app->db->createCommand()->insert('faculty_proxy_permissions', $row)->execute();
            $this->proxyRows[] = $row;
        }

        $this->updateDraftRoute($I, $fixture, $actor);
        Assert::assertSame(200, \Yii::$app->response->statusCode, json_encode($I->grabJsonResponse()));
        Assert::assertSame([], Api116B3c3gPromotionFolioService::$termCallLevels);
    }

    private function _ownerAndEditingProxyCases()
    {
        return [
            'owner' => [['owner']],
            'editing proxy with Smith ID' => [['proxy']],
        ];
    }
}
