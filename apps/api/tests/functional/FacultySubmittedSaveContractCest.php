<?php

require_once __DIR__ . '/../_support/Api109FunctionalCest.php';
require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';

use PHPUnit\Framework\Assert;

class FacultySubmittedSaveContractCest extends Api109FunctionalCest
{
    private const FIXTURE_UUID = 'a8bcb1d9-4a31-4e7d-8c6d-e14cb2dd0917';
    private const FIXTURE_UPDATED_AT = '2026-12-01 12:00:00';

    protected $prefix = 'test-ff053sc-';

    private $restoreConnection;
    private $originalLogger;
    private $folderId;
    private $itemIds = [];
    private $submissionId;

    public function _before(FunctionalTester $I)
    {
        $this->restoreConnection = Api116B1CommittedConnection::swap();
        parent::_before($I);
        $this->originalLogger = \Yii::getLogger();
        $logger = new \yii\log\Logger();
        $logger->flushInterval = 0;
        \Yii::setLogger($logger);
        \Yii::$app->get('workflowNotificationQueue')->discard();
        $this->cleanupFixture();
    }

    public function _after(FunctionalTester $I)
    {
        try {
            \Yii::setLogger($this->originalLogger);
            \Yii::$app->get('workflowNotificationQueue')->discard();
            $this->cleanupFixture();
            parent::_after($I);
        } finally {
            if ($this->restoreConnection) {
                call_user_func($this->restoreConnection);
            }
        }
    }

    public function savesTheFrontendContractAndDoesNotRepeatWrites(FunctionalTester $I)
    {
        $fixture = $this->contractFixture();
        $this->submissionId = $this->seedStartingState($fixture['response']);
        $payload = $this->requestWithSeededIds($fixture['request']);

        $response = $this->sendSave($I, $payload);
        $createdItemId = $this->itemIdByTitle($response, 'Created synthetic item');
        $itemIds = [
            (string)$this->itemIds[301] => 301,
            (string)$this->itemIds[302] => 302,
            (string)$createdItemId => 303,
        ];
        Assert::assertSame(
            $this->mapSeededValues($fixture['response'], [], null),
            $this->mapSeededValues($response, $itemIds, $this->folderId)
        );

        $afterFirstSave = $this->saveStateSnapshot($this->submissionId);
        Assert::assertCount(3, $afterFirstSave['new']);

        $this->sendSave($I, $payload, false);
        Assert::assertSame($afterFirstSave, $this->saveStateSnapshot($this->submissionId));
    }

    private function contractFixture()
    {
        $path = __DIR__ . '/../../../faculty-form/src/test/submittedSaveContract.json';
        $contents = file_get_contents($path);
        Assert::assertNotFalse($contents, 'The faculty save contract fixture must be mounted in the API test stack.');
        $fixture = json_decode($contents, true);
        Assert::assertIsArray($fixture);
        return $fixture;
    }

    private function seedStartingState(array $expected)
    {
        $db = \Yii::$app->db;
        $db->createCommand()->insert('faculty_submissions', [
            'submission_uuid' => self::FIXTURE_UUID,
            'shibboleth_user_id' => $this->prefix . 'faculty',
            'term_code' => $expected['term_code'],
            'course_code' => $expected['course_code'],
            'section' => $expected['section'],
            'course_title' => $expected['course_title'],
            'its_course_id' => $expected['its_course_id'],
            'academic_period' => $expected['academic_period'],
            'folio_course_listing_id' => $expected['folio_course_listing_id'],
            'offering_id' => $expected['offering_id'],
            'status' => $expected['status'],
            'draft_version' => $expected['draft_version'],
            'submission_notes' => $expected['submission_notes'],
            'faculty_display_name' => $expected['faculty_display_name'],
            'created_at' => $expected['created_at'],
            'updated_at' => $expected['updated_at'],
            'submitted_at' => $expected['submitted_at'],
            'needed_by_date' => $expected['needed_by_date'],
            'email_confirmation_status' => $expected['email_confirmation_status'],
            'email_confirmation_requested_at' => $expected['email_confirmation_requested_at'],
            'email_confirmation_sent_at' => $expected['email_confirmation_sent_at'],
            'email_confirmation_sent' => $expected['email_confirmation_sent'],
            'is_locked' => 0,
        ])->execute();
        $submissionId = (int)$db->getLastInsertID();

        $db->createCommand()->insert('submission_folders', [
            'submission_id' => $submissionId,
            'folder_name' => 'Week 1',
            'display_order' => 0,
        ])->execute();
        $this->folderId = (int)$db->getLastInsertID();

        $bookId = $this->materialTypeId('book');
        $this->itemIds[301] = $this->insertItem(
            $submissionId, $bookId, 'First existing item', 'A. Example', 'Week 1', 0, 0
        );
        $this->itemIds[302] = $this->insertItem(
            $submissionId, $bookId, 'Moved existing item', 'B. Example', null, null, 1
        );

        return $submissionId;
    }

    private function insertItem($submissionId, $bookId, $title, $authors, $folderName, $position, $displayOrder)
    {
        \Yii::$app->db->createCommand()->insert('submission_new_resources', [
            'submission_id' => $submissionId,
            'material_type_id' => $bookId,
            'is_reuse' => 0,
            'resource_data' => json_encode([
                'title' => $title,
                'authors' => $authors,
                'materialType' => 'book',
            ]),
            'folder_name' => $folderName,
            'position_in_folder' => $position,
            'display_order' => $displayOrder,
            'item_status' => 'pending',
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function requestWithSeededIds(array $request)
    {
        $request['operations'][0]['folder']['id'] = $this->folderId;
        $request['operations'][1]['id'] = $this->itemIds[302];
        $request['operations'][1]['to_folder']['id'] = $this->folderId;
        $request['operations'][2]['folder']['id'] = $this->folderId;
        $request['operations'][2]['order'][1]['item']['id'] = $this->itemIds[301];
        $request['operations'][2]['order'][2]['item']['id'] = $this->itemIds[302];
        return $request;
    }

    private function sendSave(FunctionalTester $I, array $payload, $assertSuccess = true)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->facultyToken());
        $I->sendJsonRequest('PUT', 'faculty-submission/update', $payload, ['id' => self::FIXTURE_UUID]);
        if ($assertSuccess) {
            $I->seeResponseCodeIs(200);
        }
        return $this->response($I);
    }

    private function itemIdByTitle(array $response, $title)
    {
        foreach ($response['folders'] as $folder) {
            foreach ($folder['items'] as $item) {
                if ($item['title'] === $title) {
                    return (int)$item['id'];
                }
            }
        }
        foreach ($response['unfoldered_items'] as $item) {
            if ($item['title'] === $title) {
                return (int)$item['id'];
            }
        }
        Assert::fail('The saved response must contain the created synthetic item.');
    }

    private function mapSeededValues($value, array $itemIds, $folderId)
    {
        if (!is_array($value)) {
            return $value;
        }

        $mapped = [];
        foreach ($value as $key => $entry) {
            if ($key === 'folder_id' && $folderId !== null && (string)$entry === (string)$folderId) {
                $mapped[$key] = 901;
            } elseif ($key === 'id' && isset($itemIds[(string)$entry])) {
                $mapped[$key] = $itemIds[(string)$entry];
            } elseif ($key === 'updated_at' && $entry !== null) {
                $mapped[$key] = self::FIXTURE_UPDATED_AT;
            } else {
                $mapped[$key] = $this->mapSeededValues($entry, $itemIds, $folderId);
            }
        }
        if (array_values($mapped) !== $mapped) {
            ksort($mapped);
        }
        return $mapped;
    }

    private function facultyToken()
    {
        $username = $this->prefix . 'faculty';
        return \Firebase\JWT\JWT::encode([
            'iat' => time() - 1,
            'exp' => time() + 3600,
            'username' => $username,
            'role' => 'faculty',
            'id' => $username,
            'internal_id' => '999053001',
            'full_name' => 'Synthetic FF-053SC Faculty',
            'email' => $username . '@example.test',
            'institution' => 'SM',
        ], getenv('JWT_SECRET_KEY'), 'HS256');
    }

    private function cleanupFixture()
    {
        $db = \Yii::$app->db;
        $submissionId = $db->createCommand(
            'SELECT submission_id FROM faculty_submissions WHERE submission_uuid = :uuid',
            [':uuid' => self::FIXTURE_UUID]
        )->queryScalar();
        if (!$submissionId) {
            return;
        }

        $newIds = $db->createCommand(
            'SELECT id FROM submission_new_resources WHERE submission_id = :id',
            [':id' => $submissionId]
        )->queryColumn();
        $db->createCommand()->delete('workflow_events', ['submission_id' => $submissionId])->execute();
        $db->createCommand()->delete('submission_publication_state', ['submission_id' => $submissionId])->execute();
        if ($newIds) {
            $db->createCommand()->delete('item_flow_runs', [
                'and', ['item_kind' => 'new'], ['item_id' => array_map('intval', $newIds)],
            ])->execute();
        }
        TestSubmissionFixture::delete(self::FIXTURE_UUID);
    }
}
