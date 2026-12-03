<?php

require_once __DIR__ . '/../_support/Api109FunctionalCest.php';

use PHPUnit\Framework\Assert;
use app\models\SubmissionNewResource;
use app\services\FacultySaveService;

class Api109EffectiveMaterialTypeCest extends Api109FunctionalCest
{
    public function staffDisplayCorrectionKeepsCurrentRunOpenAndClearsManualReadiness(FunctionalTester $I)
    {
        $bookId = $this->materialTypeId('book');
        $this->mapTypesToSameFlow([$bookId]);
        $submissionId = $this->createSubmission('staff-display-correction');
        $itemId = (int)\Yii::$app->db->createCommand(
            'SELECT id FROM submission_new_resources WHERE submission_id = :id LIMIT 1',
            [':id' => $submissionId]
        )->queryScalar();
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'material_type_id' => $bookId,
            'resource_data' => json_encode(['title' => 'Synthetic display item', 'materialType' => 'book']),
        ], ['id' => $itemId])->execute();

        $this->request($I, 'GET', 'workflow-flow/item-flow', [], ['kind' => 'new', 'id' => $itemId]);
        $I->seeResponseCodeIs(200);
        $run = $this->latestRun('new', $itemId);
        $this->claim($I, 'new', $itemId);
        $this->request($I, 'POST', 'workflow-publication/ready', [
            'reason' => 'Synthetic readiness before display correction',
        ], ['kind' => 'new', 'id' => $itemId]);
        $I->seeResponseCodeIs(200);
        $before = $this->revisionRow($itemId);

        $this->request($I, 'PUT', 'workflow-item-details/update', [
            'public_note' => 'Synthetic student-facing note',
        ], ['kind' => 'new', 'id' => $itemId]);
        $I->seeResponseCodeIs(200);

        $after = $this->revisionRow($itemId);
        $currentRun = $this->latestRun('new', $itemId);
        Assert::assertSame((int)$before['draft_revision'] + 1, (int)$after['draft_revision']);
        Assert::assertSame((int)$before['workflow_revision'], (int)$after['workflow_revision']);
        Assert::assertSame('ready', $before['state']);
        Assert::assertNull($after['readiness_source']);
        Assert::assertSame((int)$run['id'], (int)$currentRun['id']);
        Assert::assertNull($currentRun['closed_at']);
        Assert::assertSame((int)$after['draft_revision'], (int)$currentRun['draft_revision']);
    }

    public function facultyFullSaveRecordsOneStrongestChangePerItem(FunctionalTester $I)
    {
        $bookId = $this->materialTypeId('book');
        $this->mapTypesToSameFlow([$bookId]);

        list($submissionId, $itemId) = $this->createBookItem('faculty-folder-title', $bookId, 'Original folder');
        $folderId = (int)\Yii::$app->db->createCommand(
            'SELECT folder_id FROM submission_folders WHERE submission_id = :id LIMIT 1',
            [':id' => $submissionId]
        )->queryScalar();
        $this->request($I, 'GET', 'workflow-flow/item-flow', [], ['kind' => 'new', 'id' => $itemId]);
        $I->seeResponseCodeIs(200);
        $before = $this->revisionRow($itemId);
        $oldRun = $this->latestRun('new', $itemId);
        $actor = ['username' => $this->prefix . 'faculty', 'role' => 'faculty'];
        $displayUpdate = (new FacultySaveService())->update($submissionId, $actor, [
            'format' => 'faculty-save-operations-v1',
            'operations' => [[
                'op' => 'change_item', 'kind' => 'new', 'id' => $itemId,
                'changes' => ['assignedPages' => '2-4'],
            ]],
        ]);
        Assert::assertArrayHasKey('submission', $displayUpdate);
        $afterDisplay = $this->revisionRow($itemId);
        $displayRun = $this->latestRunById($oldRun['id']);
        Assert::assertSame((int)$before['draft_revision'] + 1, (int)$afterDisplay['draft_revision']);
        Assert::assertSame((int)$before['workflow_revision'], (int)$afterDisplay['workflow_revision']);
        Assert::assertSame('2-4', \Yii::$app->db->createCommand(
            'SELECT assigned_pages FROM submission_new_resources WHERE id = :id', [':id' => $itemId]
        )->queryScalar());
        Assert::assertNull($displayRun['closed_at']);
        Assert::assertSame((int)$afterDisplay['draft_revision'], (int)$displayRun['draft_revision']);

        $before = $afterDisplay;
        $result = (new FacultySaveService())->update($submissionId, $actor, [
            'format' => 'faculty-save-operations-v1',
            'operations' => [
                ['op' => 'rename_folder', 'id' => $folderId, 'name' => 'Renamed folder'],
                ['op' => 'change_item', 'kind' => 'new', 'id' => $itemId, 'changes' => [
                    'title' => 'Synthetic changed title',
                ]],
            ],
        ]);
        Assert::assertArrayHasKey('submission', $result);
        $after = $this->revisionRow($itemId);
        $saved = \Yii::$app->db->createCommand(
            'SELECT resource_data, folder_name FROM submission_new_resources WHERE id = :id',
            [':id' => $itemId]
        )->queryOne();
        Assert::assertSame('Synthetic changed title', json_decode($saved['resource_data'], true)['title']);
        Assert::assertSame('Renamed folder', $saved['folder_name']);
        Assert::assertSame('Renamed folder', \Yii::$app->db->createCommand(
            'SELECT folder_name FROM submission_folders WHERE folder_id = :id', [':id' => $folderId]
        )->queryScalar());
        Assert::assertSame((int)$before['draft_revision'] + 1, (int)$after['draft_revision']);
        Assert::assertSame((int)$before['workflow_revision'] + 1, (int)$after['workflow_revision']);
        Assert::assertNull($this->latestRunById($oldRun['id'])['closed_at']);

        $this->request($I, 'GET', 'workflow-flow/item-flow', [], ['kind' => 'new', 'id' => $itemId]);
        $I->seeResponseCodeIs(200);
        Assert::assertSame('superseded', $this->latestRunById($oldRun['id'])['finish_state']);
        Assert::assertCount(2, $this->runs('new', $itemId));
    }

    public function effectiveTypeAndCorrectionsInvalidateOnceAndRestartTheSameFlow(FunctionalTester $I)
    {
        $articleId = $this->materialTypeId('article');
        $bookId = $this->materialTypeId('book');
        Assert::assertGreaterThan(0, $articleId);
        Assert::assertGreaterThan(0, $bookId);
        $this->mapTypesToSameFlow([$articleId, $bookId]);
        $submissionId = $this->createSubmission('same-flow');
        $itemId = (int)\Yii::$app->db->createCommand(
            'SELECT id FROM submission_new_resources WHERE submission_id = :id LIMIT 1',
            [':id' => $submissionId]
        )->queryScalar();
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'material_type_id' => $articleId,
            'resource_data' => json_encode([
                'title' => 'Faculty title',
                'url' => 'https://faculty.example.test/article',
                'materialType' => 'article',
                'material_type_id' => $articleId,
            ]),
            'access_path' => 'ill',
        ], ['id' => $itemId])->execute();

        $this->request($I, 'GET', 'workflow-flow/item-flow', [], ['kind' => 'new', 'id' => $itemId]);
        $I->seeResponseCodeIs(200);
        $this->claim($I, 'new', $itemId);
        $this->request($I, 'GET', 'workflow-publication/state', [], ['kind' => 'new', 'id' => $itemId]);
        $I->seeResponseCodeIs(200);
        $beforeRevision = (int)$this->response($I)['publication']['revision']['draft'];
        $oldRun = $this->latestRun('new', $itemId);
        Assert::assertNotEmpty($oldRun);

        $this->request($I, 'PUT', 'workflow-item-details/update', [
            'effective_material_type_id' => $bookId,
            'corrections' => ['title' => 'Course-only correction', 'url' => null],
        ], ['kind' => 'new', 'id' => $itemId]);
        $I->seeResponseCodeIs(200);
        Assert::assertSame($bookId, $this->response($I)['item']['effective_material_type_id']);
        Assert::assertNull($this->response($I)['item']['access_path']);
        $this->request($I, 'GET', 'workflow-publication/state', [], ['kind' => 'new', 'id' => $itemId]);
        Assert::assertSame($beforeRevision + 1, (int)$this->response($I)['publication']['revision']['draft']);

        $this->request($I, 'GET', 'workflow-publication/projection', [], ['kind' => 'new', 'id' => $itemId]);
        $projection = $this->response($I)['projection'];
        Assert::assertSame('Course-only correction', $projection['inputs']['title']);
        Assert::assertNull($projection['inputs']['url']);
        Assert::assertSame('print', $projection['destination_class']);

        $runs = $this->runs('new', $itemId);
        Assert::assertSame('superseded', $runs[0]['finish_state']);
        Assert::assertSame((int)$oldRun['id'], (int)$runs[0]['id']);
        Assert::assertSame((int)$this->flowId, (int)$runs[0]['flow_id']);
        $this->request($I, 'GET', 'workflow-flow/item-flow', [], ['kind' => 'new', 'id' => $itemId]);
        $I->seeResponseCodeIs(200);
        $runs = $this->runs('new', $itemId);
        Assert::assertCount(2, $runs);
        Assert::assertSame((int)$this->flowId, (int)$runs[1]['flow_id']);
        Assert::assertSame($beforeRevision + 1, (int)$runs[1]['draft_revision']);
        Assert::assertNull($runs[1]['closed_at']);

        $noOpAuditCount = $this->detailAuditCount('new', $itemId);
        $this->request($I, 'PUT', 'workflow-item-details/update', [
            'effective_material_type_id' => $bookId,
            'corrections' => ['title' => 'Course-only correction', 'url' => null],
        ], ['kind' => 'new', 'id' => $itemId]);
        $I->seeResponseCodeIs(200);
        Assert::assertSame($noOpAuditCount, $this->detailAuditCount('new', $itemId));

        $this->request($I, 'POST', 'workflow-publication/ready', [
            'reason' => 'Synthetic readiness before faculty correction',
        ], ['kind' => 'new', 'id' => $itemId]);
        $I->seeResponseCodeIs(200);
        $before = $this->saveStateSnapshot($submissionId);
        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], [
            'format' => 'faculty-save-operations-v1',
            'operations' => [[
                'op' => 'change_item', 'kind' => 'new', 'id' => $itemId,
                'changes' => ['material_type' => 'article'],
            ]],
        ]);
        Assert::assertSame(409, $result['status_code']);
        Assert::assertSame('item_locked', $result['body']['error_code']);
        Assert::assertSame([[
            'kind' => 'new', 'id' => $itemId, 'title' => 'Faculty title',
            'reason' => 'edit', 'lock' => 'finished',
        ]], $result['body']['conflicts']);
        Assert::assertSame([], $result['body']['folder_conflicts']);
        Assert::assertSame($before, $this->saveStateSnapshot($submissionId));
        $itemJson = SubmissionNewResource::findOne($itemId)->toArray([], ['materialType']);
        Assert::assertSame($bookId, (int)$itemJson['material_type_id']);
        Assert::assertSame('book', $itemJson['resource_data']['materialType']);
        Assert::assertArrayNotHasKey('staff_material_type_id', $itemJson);
        Assert::assertArrayNotHasKey('staff_corrections_json', $itemJson);
        $this->assertNoDestination('new', $itemId);
    }

    private function createBookItem($suffix, $bookId, $folderName = null)
    {
        $submissionId = $this->createSubmission($suffix);
        $itemId = (int)\Yii::$app->db->createCommand(
            'SELECT id FROM submission_new_resources WHERE submission_id = :id LIMIT 1',
            [':id' => $submissionId]
        )->queryScalar();
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'material_type_id' => $bookId,
            'resource_data' => json_encode(['title' => 'Synthetic original title', 'materialType' => 'book']),
            'folder_name' => $folderName,
            'position_in_folder' => $folderName === null ? null : 1,
        ], ['id' => $itemId])->execute();
        if ($folderName !== null) {
            \Yii::$app->db->createCommand()->insert('submission_folders', [
                'submission_id' => $submissionId,
                'folder_name' => $folderName,
                'display_order' => 1,
            ])->execute();
        }
        return [$submissionId, $itemId];
    }

    private function revisionRow($itemId)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM submission_publication_state WHERE item_kind = "new" AND item_id = :id',
            [':id' => $itemId]
        )->queryOne();
    }

    private function latestRunById($runId)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM item_flow_runs WHERE id = :id', [':id' => $runId]
        )->queryOne();
    }
}
