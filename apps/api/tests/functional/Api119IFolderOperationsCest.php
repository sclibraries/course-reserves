<?php

require_once __DIR__ . '/../_support/Api109FunctionalCest.php';

use app\services\FacultyFolderGrouping;
use app\services\FacultySaveService;
use PHPUnit\Framework\Assert;

class Api119IFolderOperationsCest extends Api109FunctionalCest
{
    protected $prefix = 'test-api119i1a-';

    public function createsFolderBeforeForwardItemReferencesAndAppendsToMixedRoot(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('folder-create');
        $db = \Yii::$app->db;
        $rootNewId = $this->firstItemId($submissionId);
        $sourceId = $this->createSource($this->materialTypeId('book'));
        $duplicateName = $this->prefix . 'historical duplicate';
        $sourceName = $this->prefix . 'source folder';
        $folderA = $this->insertFolder($submissionId, $duplicateName, 40);
        $folderB = $this->insertFolder($submissionId, $duplicateName, 10);
        $sourceFolder = $this->insertFolder($submissionId, $sourceName, 30);
        $movingId = $this->insertNewItem($submissionId, $sourceName, 1, 30);
        $rootReuseId = $this->insertReuseItem($submissionId, $sourceId, null, null, 60);
        $orphanNewId = $this->insertNewItem($submissionId, $this->prefix . 'orphan new', null, 50);
        $orphanReuseId = $this->insertReuseItem(
            $submissionId, $sourceId, $this->prefix . 'orphan reuse', null, null
        );
        $db->createCommand()->update('submission_new_resources', [
            'folder_name' => null, 'position_in_folder' => null, 'display_order' => 20,
        ], ['id' => $rootNewId])->execute();
        $db->createCommand()->update('faculty_submissions', ['updated_at' => '2026-11-01 00:00:00'], [
            'submission_id' => $submissionId,
        ])->execute();
        $folderName = $this->prefix . 'new folder  ';

        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([
            [
                'op' => 'create_item', 'client_key' => 'new-item', 'folder' => ['client_key' => 'new-folder'],
                'data' => ['title' => $this->prefix . 'created item', 'material_type' => 'book'],
            ],
            ['op' => 'move_item', 'kind' => 'new', 'id' => $movingId, 'to_folder' => ['client_key' => 'new-folder']],
            [
                'op' => 'create_item', 'client_key' => 'root-item', 'folder' => null,
                'data' => ['title' => $this->prefix . 'root item', 'material_type' => 'book'],
            ],
            ['op' => 'create_folder', 'client_key' => 'new-folder', 'name' => $folderName],
        ]));

        Assert::assertArrayNotHasKey('status_code', $result);
        $folderId = $result['created']['new-folder'];
        $newItemId = $result['created']['new-item'];
        $rootCreatedId = $result['created']['root-item'];
        $folder = $this->folderRow($folderId);
        $newItem = $this->itemRow('new', $newItemId);
        $movedItem = $this->itemRow('new', $movingId);
        $rootCreated = $this->itemRow('new', $rootCreatedId);
        Assert::assertSame($folderName, $folder['folder_name']);
        Assert::assertSame(8, (int)$folder['display_order']);
        Assert::assertSame($folderName, $newItem['folder_name']);
        Assert::assertSame(1, (int)$newItem['position_in_folder']);
        Assert::assertSame($folderName, $movedItem['folder_name']);
        Assert::assertSame(2, (int)$movedItem['position_in_folder']);
        Assert::assertNull($rootCreated['folder_name']);
        Assert::assertNull($rootCreated['position_in_folder']);
        Assert::assertSame(9, (int)$rootCreated['display_order']);

        $grouped = $this->readGrouping($submissionId);
        Assert::assertSame([
            ['kind' => 'folder', 'id' => $folderB], ['kind' => 'folder', 'id' => $sourceFolder],
            ['kind' => 'folder', 'id' => $folderA], ['kind' => 'folder', 'id' => $folderId],
        ], array_map(function ($folder) {
            return ['kind' => 'folder', 'id' => (int)$folder['folder_id']];
        }, $grouped['folders']));
        Assert::assertSame([
            ['kind' => 'new', 'id' => $rootNewId], ['kind' => 'new', 'id' => $orphanNewId],
            ['kind' => 'reuse', 'id' => $rootReuseId], ['kind' => 'reuse', 'id' => $orphanReuseId],
            ['kind' => 'new', 'id' => $rootCreatedId],
        ], $grouped['root']);
        Assert::assertSame([
            ['kind' => 'new', 'id' => $newItemId], ['kind' => 'new', 'id' => $movingId],
        ], $this->folderItems($grouped, $folderId));
        Assert::assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9], [
            (int)$this->folderRow($folderB)['display_order'],
            (int)$this->itemRow('new', $rootNewId)['display_order'],
            (int)$this->folderRow($sourceFolder)['display_order'],
            (int)$this->folderRow($folderA)['display_order'],
            (int)$this->itemRow('new', $orphanNewId)['display_order'],
            (int)$this->itemRow('reuse', $rootReuseId)['display_order'],
            (int)$this->itemRow('reuse', $orphanReuseId)['display_order'],
            (int)$folder['display_order'],
            (int)$rootCreated['display_order'],
        ]);
        Assert::assertSame(2, (int)$this->state('reuse', $rootReuseId)['draft_revision']);

        $db->createCommand()->update('faculty_submissions', ['updated_at' => '2026-11-01 00:00:00'], [
            'submission_id' => $submissionId,
        ])->execute();
        $folderOnly = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([
            ['op' => 'create_folder', 'client_key' => 'timestamp-folder', 'name' => $this->prefix . 'timestamp folder'],
        ]));
        Assert::assertArrayNotHasKey('status_code', $folderOnly);
        Assert::assertNotSame('2026-11-01 00:00:00', $db->createCommand(
            'SELECT updated_at FROM faculty_submissions WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar());
    }

    /** @dataProvider _folderNameClashCases */
    public function refusesFolderNameClashesAndRollsBackHeaders(FunctionalTester $I, \Codeception\Example $example)
    {
        list($kind, $locked) = $example[0];
        $submissionId = $this->createSubmission('name-clash-' . $kind . ($locked ? '-locked' : '-unlocked'));
        $db = \Yii::$app->db;
        $name = $this->prefix . 'reserved folder';
        if ($kind === 'folder') {
            $this->insertFolder($submissionId, $name, 1);
        } elseif ($kind === 'new') {
            $itemId = $this->insertNewItem($submissionId, $name, null, null);
            if ($locked) {
                $db->createCommand()->update('submission_new_resources', [
                    'locked_for_faculty_at' => '2026-11-30 12:00:00',
                ], ['id' => $itemId])->execute();
            }
        } else {
            $this->insertReuseItem($submissionId, $this->createSource($this->materialTypeId('book')), $name, null, null);
        }

        $db->createCommand()->update('faculty_submissions', ['updated_at' => '2026-11-01 00:00:00'], [
            'submission_id' => $submissionId,
        ])->execute();
        $before = $db->createCommand(
            'SELECT course_title, updated_at FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $submissionId]
        )->queryOne();
        $folderCount = (int)$db->createCommand(
            'SELECT COUNT(*) FROM submission_folders WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar();

        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([
            ['op' => 'create_folder', 'client_key' => 'new-folder', 'name' => $name],
        ], ['course_title' => $this->prefix . 'changed header']));

        $reason = $kind === 'folder' ? 'duplicate' : 'orphan_name';
        Assert::assertSame(422, $result['status_code']);
        Assert::assertSame(['error_code', 'message', 'reference', 'folder_name', 'reason'], array_keys($result['body']));
        Assert::assertSame('folder_name_taken', $result['body']['error_code']);
        Assert::assertSame($name, $result['body']['folder_name']);
        Assert::assertSame($reason, $result['body']['reason']);
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $result['body']['reference']));
        Assert::assertSame($before, $db->createCommand(
            'SELECT course_title, updated_at FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $submissionId]
        )->queryOne());
        Assert::assertSame($folderCount, (int)$db->createCommand(
            'SELECT COUNT(*) FROM submission_folders WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar());
    }

    private function _folderNameClashCases()
    {
        return [
            'proposed duplicate' => [['folder', false]],
            'unlocked new orphan' => [['new', false]],
            'locked new orphan' => [['new', true]],
            'legacy reuse orphan' => [['reuse', true]],
        ];
    }

    private function payload(array $operations, ?array $submission = null)
    {
        $payload = ['format' => 'faculty-save-operations-v1', 'operations' => $operations];
        if ($submission !== null) {
            $payload['submission'] = $submission;
        }
        return $payload;
    }

    private function firstItemId($submissionId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT id FROM submission_new_resources WHERE submission_id = :id ORDER BY id LIMIT 1',
            [':id' => $submissionId]
        )->queryScalar();
    }

    private function insertFolder($submissionId, $name, $order)
    {
        \Yii::$app->db->createCommand()->insert('submission_folders', [
            'submission_id' => $submissionId, 'folder_name' => $name, 'display_order' => $order,
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function insertNewItem($submissionId, $folderName, $position, $order)
    {
        \Yii::$app->db->createCommand()->insert('submission_new_resources', [
            'submission_id' => $submissionId,
            'resource_data' => json_encode(['title' => $this->prefix . 'synthetic item', 'materialType' => 'book']),
            'folder_name' => $folderName, 'position_in_folder' => $position, 'display_order' => $order,
            'item_status' => 'pending',
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function insertReuseItem($submissionId, $sourceId, $folderName, $position, $order)
    {
        \Yii::$app->db->createCommand()->insert('submission_reuse_resources', [
            'submission_id' => $submissionId, 'source_resource_id' => $sourceId,
            'folder_name' => $folderName, 'position_in_folder' => $position, 'display_order' => $order,
            'item_status' => 'pending',
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function itemRow($kind, $id)
    {
        $table = $kind === 'new' ? 'submission_new_resources' : 'submission_reuse_resources';
        return \Yii::$app->db->createCommand(
            'SELECT * FROM ' . $table . ' WHERE id = :id', [':id' => $id]
        )->queryOne();
    }

    private function folderRow($id)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM submission_folders WHERE folder_id = :id', [':id' => $id]
        )->queryOne();
    }

    private function readGrouping($submissionId)
    {
        $db = \Yii::$app->db;
        $folders = $db->createCommand(
            'SELECT * FROM submission_folders WHERE submission_id = :id', [':id' => $submissionId]
        )->queryAll();
        $items = [
            'new' => $db->createCommand(
                'SELECT * FROM submission_new_resources WHERE submission_id = :id', [':id' => $submissionId]
            )->queryAll(),
            'reuse' => $db->createCommand(
                'SELECT * FROM submission_reuse_resources WHERE submission_id = :id', [':id' => $submissionId]
            )->queryAll(),
        ];
        return (new FacultyFolderGrouping())->group($folders, $items);
    }

    private function folderItems(array $grouped, $folderId)
    {
        foreach ($grouped['folders'] as $folder) {
            if ((int)$folder['folder_id'] === (int)$folderId) {
                return $folder['items'];
            }
        }
        Assert::fail('Expected grouped folder ' . $folderId . '.');
    }

    private function state($kind, $id)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM submission_publication_state WHERE item_kind = :kind AND item_id = :id',
            [':kind' => $kind, ':id' => $id]
        )->queryOne();
    }
}
