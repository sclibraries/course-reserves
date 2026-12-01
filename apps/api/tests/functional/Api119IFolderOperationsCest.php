<?php

require_once __DIR__ . '/../_support/Api109FunctionalCest.php';

use app\services\FacultyFolderGrouping;
use app\services\FacultySaveApplier;
use app\services\FacultySaveContext;
use app\services\FacultySaveService;
use app\services\ItemClaimExpiryService;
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
        list($kind, $locked, $op) = array_pad($example[0], 3, 'create_folder');
        $submissionId = $this->createSubmission(
            'name-clash-' . $op . '-' . $kind . ($locked ? '-locked' : '-unlocked')
        );
        $db = \Yii::$app->db;
        $name = $this->prefix . 'reserved folder';
        $sourceFolderId = $op === 'rename_folder'
            ? $this->insertFolder($submissionId, $this->prefix . 'rename source', 2)
            : null;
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

        $operation = $op === 'rename_folder'
            ? ['op' => $op, 'id' => $sourceFolderId, 'name' => $name]
            : ['op' => $op, 'client_key' => 'new-folder', 'name' => $name];
        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([$operation], ['course_title' => $this->prefix . 'changed header']));

        $reason = $kind === 'folder' ? 'duplicate' : 'orphan_name';
        Assert::assertSame(422, $result['status_code']);
        Assert::assertSame(['error_code', 'message', 'reference', 'folder_name', 'reason'], array_keys($result['body']));
        Assert::assertSame('folder_name_taken', $result['body']['error_code']);
        Assert::assertSame('A folder with this name cannot be created.', $result['body']['message']);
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
            'rename duplicate' => [['folder', false, 'rename_folder']],
            'rename to unlocked orphan' => [['new', false, 'rename_folder']],
            'rename to locked orphan' => [['new', true, 'rename_folder']],
            'rename to reuse orphan' => [['reuse', true, 'rename_folder']],
        ];
    }

    /** @dataProvider _folderOperationRefusalCases */
    public function refusesInvalidOrSharedFolderOperationsWithoutWrites(
        FunctionalTester $I,
        \Codeception\Example $example
    ) {
        list($operationName, $fixture, $errorCode, $status) = $example[0];
        $submissionId = $this->createSubmission('folder-refusal-' . $operationName . '-' . $fixture);
        $name = $this->prefix . 'Source Folder';
        $folderId = null;
        $foreignFolderBefore = null;
        if ($fixture === 'missing') {
            $folderId = (int)\Yii::$app->db->createCommand(
                'SELECT COALESCE(MAX(folder_id), 0) + 100 FROM submission_folders'
            )->queryScalar();
        } elseif ($fixture === 'foreign') {
            $foreignSubmission = $this->createSubmission('foreign-folder-' . $operationName);
            $folderId = $this->insertFolder($foreignSubmission, $name, 1);
            $foreignFolderBefore = $this->folderRow($folderId);
        } elseif ($fixture === 'ambiguous') {
            $folderId = $this->insertFolder($submissionId, $name, 1);
            $emptyId = $this->insertFolder($submissionId, $name, 2);
            if ($operationName === 'delete_folder') {
                $folderId = $emptyId;
            } else {
                $this->insertNewItem($submissionId, $name, 1, 1);
            }
        } else {
            $folderId = $this->insertFolder($submissionId, $name, 1);
            $this->insertFolder($submissionId, strtolower($name), 2);
        }

        $operation = ['op' => $operationName, 'id' => $folderId];
        if ($operationName === 'rename_folder') {
            $operation['name'] = $this->prefix . 'renamed folder';
        }
        $before = $this->folderState($submissionId);
        $queue = \Yii::$app->get('workflowNotificationQueue');
        $checkpoint = $queue->checkpoint();
        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([$operation], ['course_title' => $this->prefix . 'rolled back header']));

        Assert::assertSame($status, $result['status_code']);
        Assert::assertSame($errorCode, $result['body']['error_code']);
        Assert::assertSame([
            'unknown_folder' => 'The requested folder was not found.',
            'folder_ambiguous' => 'The requested folder name is ambiguous.',
            'folder_name_shared' => 'The requested folder shares a name with another folder.',
        ][$errorCode], $result['body']['message']);
        Assert::assertSame(['error_code', 'message', 'reference'], array_keys($result['body']));
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $result['body']['reference']));
        Assert::assertSame($before, $this->folderState($submissionId));
        Assert::assertSame($checkpoint, $queue->checkpoint());
        if ($foreignFolderBefore !== null) {
            Assert::assertSame($foreignFolderBefore, $this->folderRow($folderId));
        }
    }

    private function _folderOperationRefusalCases()
    {
        return [
            'missing folder on rename' => [['rename_folder', 'missing', 'unknown_folder', 422]],
            'foreign folder on rename' => [['rename_folder', 'foreign', 'unknown_folder', 422]],
            'missing folder on delete' => [['delete_folder', 'missing', 'unknown_folder', 422]],
            'foreign folder on delete' => [['delete_folder', 'foreign', 'unknown_folder', 422]],
            'ambiguous populated rename' => [['rename_folder', 'ambiguous', 'folder_ambiguous', 409]],
            'ambiguous empty folder delete' => [['delete_folder', 'ambiguous', 'folder_ambiguous', 409]],
            'case-shared rename' => [['rename_folder', 'shared', 'folder_name_shared', 409]],
            'case-shared delete' => [['delete_folder', 'shared', 'folder_name_shared', 409]],
        ];
    }

    /** @dataProvider _lockedFolderOperationCases */
    public function refusesLockedFolderMembersAndRollsBackExpiry(
        FunctionalTester $I,
        \Codeception\Example $example
    ) {
        list($operationName, $fixture) = $example[0];
        $submissionId = $this->createSubmission('folder-lock-' . $operationName . '-' . $fixture);
        $name = $this->prefix . 'locked folder';
        $folderId = $this->insertFolder($submissionId, $name, 1);
        $now = date('Y-m-d H:i:s');
        $items = [];
        if ($fixture === 'legacy') {
            $items[] = [
                'kind' => 'reuse',
                'id' => $this->insertReuseItem(
                    $submissionId, $this->createSource($this->materialTypeId('book')), $name, 1, 1
                ),
                'lock' => 'legacy',
            ];
        } elseif ($fixture === 'due-and-finished') {
            $dueId = $this->insertNewItem($submissionId, $name, 1, 1);
            $finishedId = $this->insertNewItem($submissionId, $name, 2, 1);
            $dueAt = date('Y-m-d H:i:s', strtotime($now) - ItemClaimExpiryService::hours() * 3600 - 60);
            $this->claimItem('new', $dueId, $dueAt);
            \Yii::$app->db->createCommand()->update('submission_new_resources', [
                'locked_for_faculty_at' => $now,
            ], ['id' => $finishedId])->execute();
            $items[] = ['kind' => 'new', 'id' => $finishedId, 'lock' => 'finished'];
        } else {
            $itemId = $this->insertNewItem($submissionId, $name, 1, 1);
            $this->claimItem('new', $itemId, date(
                'Y-m-d H:i:s', strtotime($now) - ItemClaimExpiryService::hours() * 3600 + 60
            ));
            $items[] = ['kind' => 'new', 'id' => $itemId, 'lock' => 'in_progress'];
        }

        $operation = ['op' => $operationName, 'id' => $folderId];
        if ($operationName === 'rename_folder') {
            $operation['name'] = $this->prefix . 'renamed folder';
        }
        $before = $this->folderState($submissionId);
        $queue = \Yii::$app->get('workflowNotificationQueue');
        $checkpoint = $queue->checkpoint();
        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([$operation], ['course_title' => $this->prefix . 'rolled back header']));

        $reason = $operationName === 'rename_folder' ? 'folder_rename' : 'folder_delete';
        Assert::assertSame(409, $result['status_code']);
        Assert::assertSame('item_locked', $result['body']['error_code']);
        Assert::assertSame(['error_code', 'message', 'reference', 'conflicts', 'folder_conflicts'],
            array_keys($result['body']));
        Assert::assertSame('Some items can no longer be changed.', $result['body']['message']);
        Assert::assertSame([], $result['body']['conflicts']);
        Assert::assertSame([[
            'folder_id' => $folderId,
            'name' => $name,
            'reason' => $reason,
            'items' => array_map(function ($item) {
                return [
                    'kind' => $item['kind'],
                    'id' => $item['id'],
                    'title' => $item['kind'] === 'reuse' ? 'Synthetic API-109 source' : $this->prefix . 'synthetic item',
                    'lock' => $item['lock'],
                ];
            }, $items),
        ]], $result['body']['folder_conflicts']);
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $result['body']['reference']));
        Assert::assertStringNotContainsString($this->prefix . 'staff', json_encode($result['body']));
        Assert::assertSame($before, $this->folderState($submissionId));
        Assert::assertSame($checkpoint, $queue->checkpoint());
    }

    private function _lockedFolderOperationCases()
    {
        return [
            'active claim blocks rename' => [['rename_folder', 'active']],
            'active claim blocks delete' => [['delete_folder', 'active']],
            'legacy reuse blocks rename' => [['rename_folder', 'legacy']],
            'legacy reuse blocks delete' => [['delete_folder', 'legacy']],
            'due expiry rolls back beside lasting lock' => [['delete_folder', 'due-and-finished']],
        ];
    }

    public function appliesRenameAndDeleteInPhasesAndReadsBackFinalMembership(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('mixed-rename-delete');
        $db = \Yii::$app->db;
        $renameName = $this->prefix . 'Rename source';
        $renameId = $this->insertFolder($submissionId, $renameName, 10);
        $renameFolderBefore = $this->folderRow($renameId);
        $renameFirst = $this->firstItemId($submissionId);
        $renameReuse = $this->insertNewItem($submissionId, $renameName, 2, 10);
        $orphanName = strtolower($renameName);
        $orphanId = $this->insertNewItem($submissionId, $orphanName, null, 5);
        $db->createCommand()->update('submission_new_resources', [
            'folder_name' => $renameName, 'position_in_folder' => 1, 'display_order' => 10,
        ], ['id' => $renameFirst])->execute();
        $db->createCommand()->update('submission_new_resources', ['is_reuse' => 1], ['id' => $renameReuse])->execute();

        $deletedName = $this->prefix . 'Delete source';
        $deletedFolderId = $this->insertFolder($submissionId, $deletedName, 20);
        $deletedFirst = $this->insertNewItem($submissionId, $deletedName, 1, 20);
        $deletedItem = $this->insertNewItem($submissionId, $deletedName, 2, 20);
        $deletedLast = $this->insertNewItem($submissionId, $deletedName, 3, 20);
        $reusedName = $this->prefix . 'reused name';
        $reusedFolderId = $this->insertFolder($submissionId, $reusedName, 30);
        $emptyRenameId = $this->insertFolder($submissionId, $this->prefix . 'empty old', 40);
        $noOpName = $this->prefix . 'no op';
        $noOpId = $this->insertFolder($submissionId, $noOpName, 50);

        $dueName = $this->prefix . 'due folder';
        $dueFolderId = $this->insertFolder($submissionId, $dueName, 60);
        $dueItem = $this->insertNewItem($submissionId, $dueName, 1, 60);
        $now = date('Y-m-d H:i:s');
        $dueAt = date('Y-m-d H:i:s', strtotime($now) - ItemClaimExpiryService::hours() * 3600 - 60);
        $this->claimItem('new', $dueItem, $dueAt);

        $ambiguousName = $this->prefix . 'ambiguous';
        $this->insertFolder($submissionId, $ambiguousName, 70);
        $this->insertFolder($submissionId, $ambiguousName, 80);
        $ambiguousItem = $this->insertNewItem($submissionId, $ambiguousName, 1, 70);

        $caseName = $this->prefix . 'Case variant';
        $caseTargetId = $this->insertFolder($submissionId, $caseName, 90);
        $this->insertFolder($submissionId, strtolower($caseName), 100);
        $caseMoveItem = $this->insertNewItem($submissionId, null, null, 110);
        $unrelatedDueItem = $this->insertNewItem($submissionId, null, null, 120);
        $this->claimItem('new', $unrelatedDueItem, $dueAt);
        $staleTimestamp = '2001-01-01 00:00:00';
        $db->createCommand()->update('faculty_submissions', ['updated_at' => $staleTimestamp], [
            'submission_id' => $submissionId,
        ])->execute();

        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([
            ['op' => 'delete_folder', 'id' => $deletedFolderId],
            ['op' => 'delete_item', 'kind' => 'new', 'id' => $deletedItem],
            ['op' => 'delete_folder', 'id' => $reusedFolderId],
            ['op' => 'rename_folder', 'id' => $renameId, 'name' => $this->prefix . 'Rename target'],
            ['op' => 'rename_folder', 'id' => $emptyRenameId, 'name' => $this->prefix . 'empty new'],
            ['op' => 'rename_folder', 'id' => $noOpId, 'name' => $noOpName],
            ['op' => 'delete_folder', 'id' => $dueFolderId],
            ['op' => 'create_folder', 'client_key' => 'recreated', 'name' => $reusedName],
            ['op' => 'change_item', 'kind' => 'new', 'id' => $renameFirst, 'changes' => ['title' => 'Renamed and edited']],
            ['op' => 'change_item', 'kind' => 'new', 'id' => $ambiguousItem, 'changes' => ['title' => 'Ambiguous content edit']],
            ['op' => 'move_item', 'kind' => 'new', 'id' => $caseMoveItem, 'to_folder' => ['id' => $caseTargetId]],
        ]));

        Assert::assertArrayNotHasKey('status_code', $result);
        $createdFolderId = $result['created']['recreated'];
        Assert::assertSame($reusedName, $this->folderRow($createdFolderId)['folder_name']);
        Assert::assertNull($this->folderRow($reusedFolderId));
        Assert::assertSame($this->prefix . 'Rename target', $this->folderRow($renameId)['folder_name']);
        Assert::assertSame($renameFolderBefore['display_order'], $this->folderRow($renameId)['display_order']);
        Assert::assertSame($renameFolderBefore['course_folder_id'], $this->folderRow($renameId)['course_folder_id']);
        Assert::assertSame($this->prefix . 'empty new', $this->folderRow($emptyRenameId)['folder_name']);
        Assert::assertSame($noOpName, $this->folderRow($noOpId)['folder_name']);
        Assert::assertNull($this->folderRow($deletedFolderId));
        Assert::assertNull($this->folderRow($dueFolderId));
        Assert::assertSame($orphanName, $this->itemRow('new', $orphanId)['folder_name']);
        Assert::assertNull($this->itemRow('new', $deletedItem));
        foreach ([$renameFirst, $renameReuse] as $id) {
            Assert::assertSame($this->prefix . 'Rename target', $this->itemRow('new', $id)['folder_name']);
        }
        Assert::assertSame(1, (int)$this->itemRow('new', $renameFirst)['position_in_folder']);
        Assert::assertSame(2, (int)$this->itemRow('new', $renameReuse)['position_in_folder']);
        foreach ([$deletedFirst, $deletedLast, $dueItem] as $id) {
            Assert::assertNull($this->itemRow('new', $id)['folder_name']);
            Assert::assertNull($this->itemRow('new', $id)['position_in_folder']);
            Assert::assertSame(2, (int)$this->state('new', $id)['draft_revision']);
        }
        Assert::assertSame($ambiguousName, $this->itemRow('new', $ambiguousItem)['folder_name']);
        Assert::assertSame($caseName, $this->itemRow('new', $caseMoveItem)['folder_name']);
        Assert::assertSame(1, (int)$this->itemRow('new', $caseMoveItem)['position_in_folder']);
        Assert::assertSame(2, (int)$this->state('new', $renameFirst)['draft_revision']);
        Assert::assertSame(2, (int)$this->state('new', $renameReuse)['draft_revision']);
        Assert::assertSame(2, (int)$this->state('new', $ambiguousItem)['draft_revision']);
        Assert::assertNotSame($staleTimestamp, $db->createCommand(
            'SELECT updated_at FROM faculty_submissions WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar());
        Assert::assertNull($this->itemRow('new', $dueItem)['claimed_by']);
        Assert::assertSame(1, $this->claimExpiredEventCount($dueItem));
        Assert::assertSame($this->prefix . 'staff', $this->itemRow('new', $unrelatedDueItem)['claimed_by']);
        Assert::assertSame(0, $this->claimExpiredEventCount($unrelatedDueItem));
        $grouping = $this->readGrouping($submissionId);
        Assert::assertSame([
            ['kind' => 'new', 'id' => $orphanId],
            ['kind' => 'new', 'id' => $unrelatedDueItem],
            ['kind' => 'new', 'id' => $deletedFirst],
            ['kind' => 'new', 'id' => $deletedLast],
            ['kind' => 'new', 'id' => $dueItem],
        ], $grouping['root']);
        Assert::assertSame([121, 122, 123], array_map(function ($id) {
            return (int)$this->itemRow('new', $id)['display_order'];
        }, [$deletedFirst, $deletedLast, $dueItem]));
        Assert::assertSame([
            ['kind' => 'new', 'id' => $renameFirst], ['kind' => 'new', 'id' => $renameReuse],
        ], $this->folderItems($grouping, $renameId));
    }

    public function refusesAnImplicitMoveOfAnUnrelatedLockedOrphan(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('implicit-locked-move');
        $folderName = $this->prefix . 'target folder';
        $this->insertFolder($submissionId, $folderName, 1);
        $editableId = $this->firstItemId($submissionId);
        $lockedNewId = $this->insertNewItem($submissionId, $this->prefix . 'new orphan', null, null);
        $sourceId = $this->createSource($this->materialTypeId('book'));
        $lockedReuseId = $this->insertReuseItem(
            $submissionId, $sourceId, $this->prefix . 'reuse orphan', null, null
        );
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'locked_for_faculty_at' => date('Y-m-d H:i:s'),
        ], ['id' => $lockedNewId])->execute();
        $before = $this->folderState($submissionId);

        $contexts = new class extends FacultySaveContext {
            public $loaded;

            public function load($submissionId, $now)
            {
                $this->loaded = parent::load($submissionId, $now);
                return $this->loaded;
            }
        };
        $applier = new class($contexts, $lockedNewId, $lockedReuseId, $folderName) extends FacultySaveApplier {
            private $contexts;
            private $lockedNewId;
            private $lockedReuseId;
            private $folderName;

            public function __construct($contexts, $lockedNewId, $lockedReuseId, $folderName)
            {
                $this->contexts = $contexts;
                $this->lockedNewId = $lockedNewId;
                $this->lockedReuseId = $lockedReuseId;
                $this->folderName = $folderName;
            }

            public function apply(\app\models\SubmissionNewResource $item, array $changes)
            {
                $result = parent::apply($item, $changes);
                $locked = $this->contexts->loaded['items']['new'][$this->lockedNewId];
                $locked->folder_name = $this->folderName;
                $locked->position_in_folder = 1;
                $locked->save(false);
                \Yii::$app->db->createCommand()->update('submission_reuse_resources', [
                    'folder_name' => $this->folderName, 'position_in_folder' => 1,
                ], ['id' => $this->lockedReuseId])->execute();
                return $result;
            }
        };
        $result = (new FacultySaveService($contexts, $applier))->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([
            ['op' => 'change_item', 'kind' => 'new', 'id' => $editableId, 'changes' => ['title' => 'Changed title']],
        ], ['course_title' => $this->prefix . 'changed header']));

        Assert::assertSame(409, $result['status_code']);
        Assert::assertSame(['error_code', 'message', 'reference', 'conflicts', 'folder_conflicts'],
            array_keys($result['body']));
        Assert::assertSame('item_locked', $result['body']['error_code']);
        Assert::assertSame('Some items can no longer be changed.', $result['body']['message']);
        Assert::assertSame([[
            'kind' => 'new', 'id' => $lockedNewId, 'title' => $this->prefix . 'synthetic item',
            'reason' => 'move', 'lock' => 'finished',
        ], [
            'kind' => 'reuse', 'id' => $lockedReuseId, 'title' => 'Synthetic API-109 source',
            'reason' => 'move', 'lock' => 'legacy',
        ]], $result['body']['conflicts']);
        Assert::assertSame([], $result['body']['folder_conflicts']);
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $result['body']['reference']));
        Assert::assertSame($before, $this->folderState($submissionId));
    }

    public function exactNoOpRenameDoesNotWriteOrTouchSubmission(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('folder-no-op');
        $name = $this->prefix . 'unchanged';
        $folderId = $this->insertFolder($submissionId, $name, 1);
        $staleTimestamp = '2001-01-01 00:00:00';
        \Yii::$app->db->createCommand()->update('faculty_submissions', ['updated_at' => $staleTimestamp], [
            'submission_id' => $submissionId,
        ])->execute();
        $before = $this->folderState($submissionId);

        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([['op' => 'rename_folder', 'id' => $folderId, 'name' => $name]]));

        Assert::assertArrayNotHasKey('status_code', $result);
        Assert::assertSame($before, $this->folderState($submissionId));
    }

    /** @dataProvider _emptyFolderTimestampCases */
    public function realEmptyFolderChangesTouchSubmissionWithoutPublicationChanges(
        FunctionalTester $I,
        \Codeception\Example $example
    ) {
        $operationName = $example[0][0];
        $submissionId = $this->createSubmission('empty-folder-' . $operationName);
        $name = $this->prefix . 'empty folder';
        $folderId = $this->insertFolder($submissionId, $name, 1);
        $beforeStateCount = (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM submission_publication_state WHERE submission_id = :id',
            [':id' => $submissionId]
        )->queryScalar();
        $staleTimestamp = '2001-01-01 00:00:00';
        \Yii::$app->db->createCommand()->update('faculty_submissions', ['updated_at' => $staleTimestamp], [
            'submission_id' => $submissionId,
        ])->execute();
        $operation = ['op' => $operationName, 'id' => $folderId];
        if ($operationName === 'rename_folder') {
            $operation['name'] = $this->prefix . 'empty renamed';
        }

        $result = (new FacultySaveService())->update($submissionId, [
            'username' => $this->prefix . 'faculty', 'role' => 'faculty',
        ], $this->payload([$operation]));

        Assert::assertArrayNotHasKey('status_code', $result);
        Assert::assertNotSame($staleTimestamp, \Yii::$app->db->createCommand(
            'SELECT updated_at FROM faculty_submissions WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar());
        Assert::assertSame($beforeStateCount, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM submission_publication_state WHERE submission_id = :id',
            [':id' => $submissionId]
        )->queryScalar());
        if ($operationName === 'delete_folder') {
            Assert::assertNull($this->folderRow($folderId));
        } else {
            Assert::assertSame($operation['name'], $this->folderRow($folderId)['folder_name']);
        }
    }

    private function _emptyFolderTimestampCases()
    {
        return [
            'empty rename' => [['rename_folder']],
            'empty delete' => [['delete_folder']],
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
        )->queryOne() ?: null;
    }

    private function folderRow($id)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM submission_folders WHERE folder_id = :id', [':id' => $id]
        )->queryOne() ?: null;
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

    private function folderState($submissionId)
    {
        $db = \Yii::$app->db;
        return [
            'submission' => $db->createCommand(
                'SELECT course_title, updated_at FROM faculty_submissions WHERE submission_id = :id',
                [':id' => $submissionId]
            )->queryOne(),
            'folders' => $db->createCommand(
                'SELECT * FROM submission_folders WHERE submission_id = :id ORDER BY folder_id',
                [':id' => $submissionId]
            )->queryAll(),
            'new' => $db->createCommand(
                'SELECT * FROM submission_new_resources WHERE submission_id = :id ORDER BY id',
                [':id' => $submissionId]
            )->queryAll(),
            'reuse' => $db->createCommand(
                'SELECT * FROM submission_reuse_resources WHERE submission_id = :id ORDER BY id',
                [':id' => $submissionId]
            )->queryAll(),
            'states' => $db->createCommand(
                'SELECT * FROM submission_publication_state WHERE submission_id = :id ORDER BY item_kind, item_id',
                [':id' => $submissionId]
            )->queryAll(),
            'events' => $db->createCommand(
                'SELECT * FROM workflow_events WHERE submission_id = :id ORDER BY id',
                [':id' => $submissionId]
            )->queryAll(),
        ];
    }

    private function claimItem($kind, $id, $lastActivity)
    {
        $table = $kind === 'new' ? 'submission_new_resources' : 'submission_reuse_resources';
        \Yii::$app->db->createCommand()->update($table, [
            'claimed_by' => $this->prefix . 'staff',
            'claimed_at' => $lastActivity,
            'last_activity_at' => $lastActivity,
            'item_status' => 'in_progress',
        ], ['id' => $id])->execute();
    }

    private function claimExpiredEventCount($itemId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE item_kind = "new" AND item_id = :id '
            . 'AND event_type = "claim_expired"', [':id' => $itemId]
        )->queryScalar();
    }
}
