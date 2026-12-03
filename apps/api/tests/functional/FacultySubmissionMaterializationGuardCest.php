<?php

require_once __DIR__ . '/../_support/Api109FunctionalCest.php';

use PHPUnit\Framework\Assert;

/** Functional coverage for faculty item locks on the submitted full-save route. */
class FacultySubmissionItemLocksCest extends Api109FunctionalCest
{
    protected $prefix = 'test-api033-h6-';

    private $facultyToken;

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $username = $this->prefix . 'faculty';
        $this->facultyToken = \Firebase\JWT\JWT::encode([
            'iat' => time() - 1,
            'exp' => time() + 3600,
            'username' => $username,
            'role' => 'faculty',
            'id' => 0,
            'full_name' => 'Synthetic Faculty',
            'email' => $username . '@example.test',
            'institution' => 'SM',
            'internal_id' => '999000131',
        ], getenv('JWT_SECRET_KEY'), 'HS256');
    }

    public function omissionPreservesReadyItemWhileSavingHeader(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('omission');
        $itemId = $this->makeReady($submissionId, $this->firstItemId($submissionId), 'Processed title');
        $uuid = $this->submissionUuid($submissionId);
        $before = $this->saveStateSnapshot($submissionId);

        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->facultyToken);
        $I->sendJsonRequest('PUT', 'faculty-submission/update', $this->savePayload([], [
            'submission_notes' => 'Header change keeps the omitted item',
        ]), ['id' => $uuid]);
        $I->seeResponseCodeIs(200);
        Assert::assertSame(
            'Header change keeps the omitted item',
            \Yii::$app->db->createCommand(
                'SELECT submission_notes FROM faculty_submissions WHERE submission_id = :id',
                [':id' => $submissionId]
            )->queryScalar()
        );
        Assert::assertSame($before['new'], $this->saveStateSnapshot($submissionId)['new']);
        Assert::assertNotEmpty($this->itemRow($itemId)['locked_for_faculty_at']);
    }

    public function explicitDeleteOfReadyItemReturnsLockConflict(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('delete-item');
        $itemId = $this->makeReady($submissionId, $this->firstItemId($submissionId), 'Processed title');
        $this->assertLockedRefusal(
            $I,
            $submissionId,
            $this->facultyToken,
            [['op' => 'delete_item', 'kind' => 'new', 'id' => $itemId]],
            [['kind' => 'new', 'id' => $itemId, 'title' => 'Processed title', 'reason' => 'delete', 'lock' => 'finished']]
        );
    }

    public function deletingFolderWithReadyItemReturnsFolderConflict(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('delete-folder');
        $folderName = 'Processed items';
        $folderId = $this->insertSaveFolder($submissionId, $folderName, 1);
        $itemId = $this->makeReady(
            $submissionId, $this->firstItemId($submissionId), 'Processed title', $folderName, 1
        );
        $this->assertLockedRefusal(
            $I,
            $submissionId,
            $this->facultyToken,
            [['op' => 'delete_folder', 'id' => $folderId]],
            [],
            [[
                'folder_id' => $folderId,
                'name' => $folderName,
                'reason' => 'folder_delete',
                'items' => [[
                    'kind' => 'new', 'id' => $itemId, 'title' => 'Processed title', 'lock' => 'finished',
                ]],
            ]]
        );
    }

    public function unlockedSiblingCanChangeBesideOmittedReadyItem(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('sibling');
        $readyId = $this->makeReady($submissionId, $this->firstItemId($submissionId), 'Processed title');
        $siblingId = $this->insertSaveNewItem($submissionId, null, null, 2);
        $this->setItem($siblingId, 'Unprocessed title');

        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->facultyToken);
        $I->sendJsonRequest('PUT', 'faculty-submission/update', $this->savePayload([[
            'op' => 'change_item', 'kind' => 'new', 'id' => $siblingId,
            'changes' => ['title' => 'Updated unprocessed title'],
        ]]), ['id' => $this->submissionUuid($submissionId)]);
        $I->seeResponseCodeIs(200);
        Assert::assertSame('Processed title', $this->itemTitle($readyId));
        Assert::assertSame('Updated unprocessed title', $this->itemTitle($siblingId));
    }

    public function staffCannotBypassReadyItemLockThroughFacultyUpdate(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('staff');
        $itemId = $this->makeReady($submissionId, $this->firstItemId($submissionId), 'Processed title');
        $this->assertLockedRefusal(
            $I,
            $submissionId,
            $this->staffToken,
            [[
                'op' => 'change_item', 'kind' => 'new', 'id' => $itemId,
                'changes' => ['title' => 'Changed by staff'],
            ]],
            [['kind' => 'new', 'id' => $itemId, 'title' => 'Processed title', 'reason' => 'edit', 'lock' => 'finished']]
        );
    }

    private function makeReady($submissionId, $itemId, $title, $folderName = null, $position = null)
    {
        $this->setItem($itemId, $title, $folderName, $position);
        $actor = ['username' => $this->prefix . 'staff', 'role' => 'staff'];
        $claim = (new \app\services\ItemClaimService())->claim('new', $itemId, $actor);
        Assert::assertSame(200, $claim['status_code']);
        $ready = (new \app\services\SubmissionPublicationStateService())->markReady(
            'new', $itemId, $actor, 'Synthetic API-119H6 ready item'
        );
        Assert::assertSame(200, $ready['status_code']);
        Assert::assertNotEmpty($this->itemRow($itemId)['locked_for_faculty_at']);
        return $itemId;
    }

    private function setItem($itemId, $title, $folderName = null, $position = null)
    {
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'material_type_id' => $this->materialTypeId('article'),
            'resource_data' => json_encode([
                'title' => $title, 'authors' => 'Synthetic Author', 'materialType' => 'article',
            ]),
            'folder_name' => $folderName,
            'position_in_folder' => $position,
        ], ['id' => $itemId])->execute();
    }

    private function itemRow($itemId)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM submission_new_resources WHERE id = :id', [':id' => $itemId]
        )->queryOne();
    }

    private function itemTitle($itemId)
    {
        return json_decode($this->itemRow($itemId)['resource_data'], true)['title'];
    }

    private function submissionUuid($submissionId)
    {
        return \Yii::$app->db->createCommand(
            'SELECT submission_uuid FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $submissionId]
        )->queryScalar();
    }

    private function savePayload(array $operations, ?array $submission = null)
    {
        $payload = ['format' => 'faculty-save-operations-v1', 'operations' => $operations];
        if ($submission !== null) {
            $payload['submission'] = $submission;
        }
        return $payload;
    }

    private function assertLockedRefusal(
        FunctionalTester $I,
        $submissionId,
        $token,
        array $operations,
        array $conflicts,
        array $folderConflicts = []
    ) {
        $before = $this->saveStateSnapshot($submissionId);
        $I->haveHttpHeader('Authorization', 'Bearer ' . $token);
        $I->sendJsonRequest('PUT', 'faculty-submission/update', $this->savePayload($operations), [
            'id' => $this->submissionUuid($submissionId),
        ]);
        $I->seeResponseCodeIs(409);
        $body = $I->grabJsonResponse();
        Assert::assertSame([
            'error_code' => 'item_locked',
            'message' => 'Some items can no longer be changed.',
            'reference' => $body['reference'],
            'conflicts' => $conflicts,
            'folder_conflicts' => $folderConflicts,
        ], $body);
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $body['reference']));
        Assert::assertSame($before, $this->saveStateSnapshot($submissionId));
    }
}
