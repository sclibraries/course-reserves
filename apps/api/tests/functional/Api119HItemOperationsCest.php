<?php

require_once __DIR__ . '/../_support/Api109FunctionalCest.php';

use app\models\FacultySubmission;
use app\models\SubmissionNewResource;
use app\services\FacultyFolderGrouping;
use app\services\FacultySaveApplier;
use app\services\FacultySaveContext;
use app\services\FacultySaveFields;
use app\services\FacultySubmissionItemsReader;
use PHPUnit\Framework\Assert;

class Api119HItemOperationsCest extends Api109FunctionalCest
{
    protected $prefix = 'test-api119h3-';

    private $templateId;
    private $templateTaskId;

    public function createMapsFacultyFieldsAndInitializesPublicationState(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('create');
        $sourceId = $this->createSource($this->materialTypeId('book'));
        $transaction = \Yii::$app->db->beginTransaction();
        $committed = false;
        try {
            $context = (new FacultySaveContext())->load($submissionId, date('Y-m-d H:i:s'));
            $result = (new FacultySaveApplier())->create($submissionId, $this->createData([
                'authors' => 'Synthetic Author',
                'publicationYear' => '2027',
                'journalTitle' => 'Synthetic Journal',
                'source_resource_id' => (string)$sourceId,
                'source_folio_instance_id' => 'opaque-instance-id',
                'instance_id' => 'opaque-instance-key',
                'instance_hrid' => 'opaque-instance-hrid',
                'holdings_id' => 'opaque-holdings-id',
                'barcode' => 'synthetic-barcode',
                'call_number' => 'Synthetic call number',
                'chapter_title' => 'Synthetic chapter',
                'copy' => 'Synthetic copy',
                'temporary_location_id' => 'opaque-temp-location',
                'permanent_location_id' => 'opaque-perm-location',
                'temporary_location' => ['id' => 'temp-location', 'name' => 'Temporary', 'code' => 'T-1'],
                'permanent_location' => ['id' => 'perm-location', 'name' => 'Permanent', 'code' => 'P-1'],
                'eds' => ['dbId' => 'synthetic-db', 'an' => 'synthetic-an', 'plink' => 'https://example.test/eds'],
                'is_reuse' => true,
            ]), null, $context);
            $transaction->commit();
            $committed = true;
        } finally {
            if (!$committed && $transaction->isActive) {
                $transaction->rollBack();
            }
        }

        $item = SubmissionNewResource::findOne($result['id']);
        $data = json_decode($item->resource_data, true);
        Assert::assertSame(1, (int)$item->is_reuse);
        Assert::assertSame('pending', $item->item_status);
        Assert::assertSame('medium', $item->priority);
        Assert::assertSame($this->materialTypeId('book'), (int)$item->material_type_id);
        Assert::assertSame('Synthetic Journal', $data['journal']);
        Assert::assertSame('book', $data['materialType']);
        Assert::assertSame('opaque-instance-key', $data['instanceId']);
        Assert::assertSame('opaque-instance-hrid', $data['instanceHrid']);
        Assert::assertSame('opaque-holdings-id', $data['holdingsId']);
        Assert::assertSame('Synthetic chapter', $data['chapterTitle']);
        Assert::assertSame('opaque-temp-location', $data['temporaryLocationId']);
        Assert::assertSame('opaque-perm-location', $data['permanentLocationId']);
        Assert::assertSame('Synthetic copy', $data['copy']);
        Assert::assertArrayNotHasKey('journalTitle', $data);
        Assert::assertArrayNotHasKey('instance_id', $data);
        Assert::assertSame('synthetic-barcode', $item->source_barcode);
        Assert::assertSame('Synthetic call number', $item->source_call_number);
        Assert::assertNull($item->claimed_by);
        Assert::assertNull($item->locked_for_faculty_at);
        Assert::assertSame('opaque-instance-id', $item->source_folio_instance_id);
        Assert::assertSame('Synthetic API-109 source', json_decode($item->source_snapshot_json, true)['title']);

        $state = \Yii::$app->db->createCommand(
            'SELECT draft_revision, workflow_revision FROM submission_publication_state '
            . 'WHERE item_kind = "new" AND item_id = :id', [':id' => $item->id]
        )->queryOne();
        Assert::assertSame(1, (int)$state['draft_revision']);
        Assert::assertSame(1, (int)$state['workflow_revision']);
        Assert::assertSame(0, $this->count('item_checklists', ['submission_item_id' => $item->id]));
        Assert::assertSame(0, $this->count('item_flow_runs', ['item_kind' => 'new', 'item_id' => $item->id]));
        Assert::assertSame(0, $this->count('item_history_review', ['item_id' => $item->id]));
        Assert::assertSame(0, $this->count('workflow_events', ['item_kind' => 'new', 'item_id' => $item->id]));

        $submission = FacultySubmission::findOne($submissionId);
        $representation = (new FacultySubmissionItemsReader())->forSubmissions(
            [$submission], date('Y-m-d H:i:s')
        )[$submissionId]['unfoldered_items'];
        $view = $this->findById($representation, $item->id);
        foreach ([
            'authors' => 'Synthetic Author', 'publicationYear' => '2027', 'journalTitle' => 'Synthetic Journal',
            'source_resource_id' => (string)$sourceId, 'source_folio_instance_id' => 'opaque-instance-id',
            'instance_id' => 'opaque-instance-key', 'instance_hrid' => 'opaque-instance-hrid',
            'holdings_id' => 'opaque-holdings-id', 'barcode' => 'synthetic-barcode',
            'call_number' => 'Synthetic call number', 'chapter_title' => 'Synthetic chapter',
            'copy' => 'Synthetic copy', 'temporary_location_id' => 'opaque-temp-location',
            'permanent_location_id' => 'opaque-perm-location',
            'temporary_location' => ['id' => 'temp-location', 'name' => 'Temporary', 'code' => 'T-1'],
            'permanent_location' => ['id' => 'perm-location', 'name' => 'Permanent', 'code' => 'P-1'],
            'eds' => ['dbId' => 'synthetic-db', 'an' => 'synthetic-an', 'plink' => 'https://example.test/eds'],
        ] as $field => $value) {
            Assert::assertSame($value, $view[$field], $field);
        }
    }

    public function appendsAndMovesByTheGroupedMixedKindOrder(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('placement');
        $db = \Yii::$app->db;
        $rootId = (int)$db->createCommand(
            'SELECT id FROM submission_new_resources WHERE submission_id = :id LIMIT 1', [':id' => $submissionId]
        )->queryScalar();
        $db->createCommand()->update('submission_new_resources', [
            'display_order' => 1,
        ], ['id' => $rootId])->execute();
        $folderId = $this->insertFolder($submissionId, 'Synthetic folder', 50);
        $folderNewId = $this->insertNewItem($submissionId, 'Synthetic folder', null, null);
        $sourceId = $this->createSource($this->materialTypeId('book'));
        $db->createCommand()->insert('submission_reuse_resources', [
            'submission_id' => $submissionId, 'source_resource_id' => $sourceId,
            'folder_name' => 'Synthetic folder', 'position_in_folder' => null, 'display_order' => null,
            'item_status' => 'pending',
        ])->execute();
        $reuseId = (int)$db->getLastInsertID();
        $db->createCommand()->insert('submission_reuse_resources', [
            'submission_id' => $submissionId, 'source_resource_id' => $sourceId,
            'folder_name' => 'Missing folder', 'position_in_folder' => null, 'display_order' => null,
            'item_status' => 'pending',
        ])->execute();
        $orphanReuseId = (int)$db->getLastInsertID();

        $transaction = $db->beginTransaction();
        $committed = false;
        try {
            $context = (new FacultySaveContext())->load($submissionId, date('Y-m-d H:i:s'));
            $shownBefore = [
                ['kind' => 'new', 'id' => $rootId], ['kind' => 'folder', 'id' => $folderId],
                ['kind' => 'reuse', 'id' => $orphanReuseId],
            ];
            Assert::assertSame($shownBefore, $this->mixedRoot($submissionId));
            $applier = new FacultySaveApplier();
            $root = $applier->create($submissionId, $this->createData([
                'barcode' => 'synthetic-manual-barcode', 'call_number' => 'Synthetic manual call number',
            ]), null, $context);
            $context = $this->updatedContext($context, $root);
            $context['items']['new'][$root['id']] = $root['item'];
            Assert::assertSame(array_merge($shownBefore, [['kind' => 'new', 'id' => $root['id']]]),
                $this->mixedRoot($submissionId));
            Assert::assertSame([
                ['kind' => 'new', 'id' => $rootId], ['kind' => 'reuse', 'id' => $orphanReuseId],
                ['kind' => 'new', 'id' => $root['id']],
            ], $this->grouped($submissionId, $folderId)['root']);
            Assert::assertSame(4, (int)$root['item']->display_order);
            Assert::assertContains([
                'kind' => 'folder', 'id' => $folderId, 'column' => 'display_order', 'value' => 2,
            ], $root['placement_updates']);
            Assert::assertContains([
                'kind' => 'reuse', 'id' => $orphanReuseId, 'column' => 'display_order', 'value' => 3,
            ], $root['placement_updates']);
            $rootData = json_decode($root['item']->resource_data, true);
            Assert::assertSame('synthetic-manual-barcode', $rootData['barcode']);
            Assert::assertSame('Synthetic manual call number', $rootData['callNumber']);
            Assert::assertNull($root['item']->source_barcode);
            Assert::assertNull($root['item']->source_call_number);

            $folder = $applier->create($submissionId, $this->createData(), $folderId, $context);
            $context = $this->updatedContext($context, $folder);
            $context['items']['new'][$folder['id']] = $folder['item'];
            Assert::assertSame(2, (int)$folder['item']->display_order);
            Assert::assertSame([
                ['kind' => 'new', 'id' => $folderNewId], ['kind' => 'reuse', 'id' => $reuseId],
                ['kind' => 'new', 'id' => $folder['id']],
            ], $this->grouped($submissionId, $folderId)['folderItems']);
            Assert::assertSame([
                ['kind' => 'new', 'id' => $folderNewId], ['kind' => 'reuse', 'id' => $reuseId],
            ], $this->refs($folder['placement_changes'], [$folder['id']]));

            $writeState = $this->publicationStateAndEvents($submissionId);
            $moveInto = $applier->move('new', $rootId, $folderId, $context);
            $context = $this->updatedContext($context, $moveInto);
            Assert::assertSame($writeState, $this->publicationStateAndEvents($submissionId));
            Assert::assertContains(['kind' => 'new', 'id' => $rootId], $moveInto['placement_changes']);
            Assert::assertSame([
                ['kind' => 'new', 'id' => $folderNewId], ['kind' => 'reuse', 'id' => $reuseId],
                ['kind' => 'new', 'id' => $folder['id']], ['kind' => 'new', 'id' => $rootId],
            ], $this->grouped($submissionId, $folderId)['folderItems']);

            $writeState = $this->publicationStateAndEvents($submissionId);
            $moveToRoot = $applier->move('new', $folderNewId, null, $context);
            $context = $this->updatedContext($context, $moveToRoot);
            Assert::assertSame($writeState, $this->publicationStateAndEvents($submissionId));
            Assert::assertContains(['kind' => 'new', 'id' => $folderNewId], $moveToRoot['placement_changes']);
            Assert::assertContains(['kind' => 'new', 'id' => $root['id']], $moveToRoot['placement_changes']);
            Assert::assertContains(['kind' => 'reuse', 'id' => $orphanReuseId], $moveToRoot['placement_changes']);
            Assert::assertSame([
                ['kind' => 'reuse', 'id' => $orphanReuseId], ['kind' => 'new', 'id' => $root['id']],
                ['kind' => 'new', 'id' => $folderNewId],
            ], $this->grouped($submissionId, $folderId)['root']);
            $moved = SubmissionNewResource::findOne($folderNewId);
            Assert::assertNull($moved->folder_name);
            Assert::assertNull($moved->position_in_folder);
            $transaction->commit();
            $committed = true;
        } finally {
            if (!$committed && $transaction->isActive) {
                $transaction->rollBack();
            }
        }
    }

    /** @dataProvider _operationErrorCases */
    public function rejectsInvalidOperationsBeforeWriting(FunctionalTester $I, \Codeception\Example $example)
    {
        $case = $example[0];
        $expectedCode = $example[1];
        $submissionId = $this->createSubmission('error-' . $case);
        $db = \Yii::$app->db;
        $itemId = (int)$db->createCommand(
            'SELECT id FROM submission_new_resources WHERE submission_id = :id LIMIT 1', [':id' => $submissionId]
        )->queryScalar();
        $sourceId = $this->createSource($this->materialTypeId('book'));
        $foreignId = null;
        $folderId = null;
        $reuseId = null;

        if (strpos($case, 'ambiguous') !== false) {
            $folderId = $this->insertFolder($submissionId, 'Duplicate folder', 1);
            $this->insertFolder($submissionId, 'Duplicate folder', 2);
            if (strpos($case, 'source') !== false) {
                $db->createCommand()->update('submission_new_resources', [
                    'folder_name' => 'Duplicate folder', 'position_in_folder' => null,
                ], ['id' => $itemId])->execute();
            }
        } elseif (strpos($case, 'reuse') !== false) {
            $db->createCommand()->insert('submission_reuse_resources', [
                'submission_id' => $submissionId, 'source_resource_id' => $sourceId,
            ])->execute();
            $reuseId = (int)$db->getLastInsertID();
        } elseif (strpos($case, 'foreign') !== false) {
            $foreignSubmissionId = $this->createSubmission('foreign-' . $case);
            $foreignId = (int)$db->createCommand(
                'SELECT id FROM submission_new_resources WHERE submission_id = :id LIMIT 1',
                [':id' => $foreignSubmissionId]
            )->queryScalar();
        }

        $transaction = $db->beginTransaction();
        try {
            $context = (new FacultySaveContext())->load($submissionId, date('Y-m-d H:i:s'));
            $before = $this->snapshot($submissionId);
            $foreignBefore = $foreignId === null ? null : $db->createCommand(
                'SELECT * FROM submission_new_resources WHERE id = :id', [':id' => $foreignId]
            )->queryOne();
            try {
                $applier = new FacultySaveApplier();
                if (strpos($case, 'create') !== false) {
                    $applier->create(
                        $submissionId, $this->createData(), $case === 'unknown_create' ? 999999 : $folderId, $context
                    );
                } elseif (strpos($case, 'delete') !== false) {
                    $kind = strpos($case, 'reuse') !== false ? 'reuse' : 'new';
                    $id = strpos($case, 'foreign') !== false ? $foreignId : ($kind === 'reuse' ? $reuseId : 999999);
                    $applier->delete($kind, $id, $context);
                } elseif (strpos($case, 'reuse') !== false) {
                    $applier->move('reuse', $reuseId, null, $context);
                } else {
                    $target = $case === 'unknown_move' ? 999999 : ($case === 'ambiguous_target_move' ? $folderId : null);
                    $applier->move('new', strpos($case, 'foreign') !== false ? $foreignId
                        : (strpos($case, 'missing') !== false ? 999999 : $itemId), $target, $context);
                }
                Assert::fail('Expected ' . $expectedCode . ' for ' . $case);
            } catch (\DomainException $exception) {
                Assert::assertSame($expectedCode, $exception->getMessage());
            }
            Assert::assertSame($before, $this->snapshot($submissionId));
            if ($foreignId !== null) {
                Assert::assertSame($foreignBefore, $db->createCommand(
                    'SELECT * FROM submission_new_resources WHERE id = :id', [':id' => $foreignId]
                )->queryOne());
            }
        } finally {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
        }
    }

    public function deleteRemovesStateAndCascadesButKeepsHistory(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('delete');
        $bookId = $this->materialTypeId('book');
        $sourceId = $this->createSource($bookId);
        $this->mapTypesToSameFlow([$bookId]);
        $db = \Yii::$app->db;
        $transaction = $db->beginTransaction();
        $committed = false;
        try {
            $context = (new FacultySaveContext())->load($submissionId, date('Y-m-d H:i:s'));
            $applier = new FacultySaveApplier();
            $created = $applier->create($submissionId, $this->createData([
                'source_resource_id' => (string)$sourceId,
            ]), null, $context);
            $itemId = $created['id'];
            $context['items']['new'][$itemId] = $created['item'];

            $this->templateId = $this->insertChecklistTemplate();
            $this->templateTaskId = $this->insertTemplateTask($this->templateId);
            $db->createCommand()->insert('item_checklists', [
                'submission_item_id' => $itemId, 'template_id' => $this->templateId,
            ])->execute();
            $checklistId = (int)$db->getLastInsertID();
            $db->createCommand()->insert('item_checklist_tasks', [
                'item_checklist_id' => $checklistId, 'template_task_id' => $this->templateTaskId,
            ])->execute();
            $db->createCommand()->insert('item_history_review', [
                'item_id' => $itemId, 'submission_id' => $submissionId, 'trace' => 'none',
                'flagged_at' => date('Y-m-d H:i:s'),
            ])->execute();
            $db->createCommand()->insert('item_flow_runs', [
                'item_kind' => 'new', 'item_id' => $itemId, 'flow_id' => $this->flowId, 'version' => 1,
                'finish_state' => 'active',
            ])->execute();
            $db->createCommand()->insert('workflow_events', [
                'submission_id' => $submissionId, 'item_id' => $itemId, 'item_kind' => 'new',
                'actor_username' => $this->prefix . 'staff', 'actor_role' => 'staff', 'event_type' => 'status_changed',
                'created_at' => date('Y-m-d H:i:s'),
            ])->execute();
            $db->createCommand()->insert('submission_communications', [
                'submission_id' => $submissionId, 'communication_type' => 'staff_to_staff',
                'message' => 'Synthetic retained message', 'sender_type' => 'staff',
                'sender_id' => $this->prefix . 'staff',
            ])->execute();

            Assert::assertSame([], $applier->delete('new', $itemId, $context)['placement_changes']);
            Assert::assertSame(0, $this->count('submission_new_resources', ['id' => $itemId]));
            Assert::assertSame(0, $this->count('submission_publication_state', [
                'item_kind' => 'new', 'item_id' => $itemId,
            ]));
            Assert::assertSame(0, $this->count('item_checklists', ['submission_item_id' => $itemId]));
            Assert::assertSame(0, $this->count('item_checklist_tasks', ['item_checklist_id' => $checklistId]));
            Assert::assertSame(0, $this->count('item_history_review', ['item_id' => $itemId]));
            Assert::assertSame(1, $this->count('item_flow_runs', ['item_kind' => 'new', 'item_id' => $itemId]));
            Assert::assertSame(1, $this->count('workflow_events', ['item_kind' => 'new', 'item_id' => $itemId]));
            Assert::assertSame(1, $this->count('submission_communications', [
                'submission_id' => $submissionId, 'message' => 'Synthetic retained message',
            ]));
            $transaction->commit();
            $committed = true;
        } finally {
            if (!$committed && $transaction->isActive) {
                $transaction->rollBack();
            }
        }
    }

    private function _operationErrorCases()
    {
        return [
            'unknown move target' => ['unknown_move', 'unknown_folder'],
            'unknown create target' => ['unknown_create', 'unknown_folder'],
            'ambiguous move target' => ['ambiguous_target_move', 'folder_ambiguous'],
            'ambiguous create target' => ['ambiguous_create', 'folder_ambiguous'],
            'ambiguous move source' => ['ambiguous_source_move', 'folder_ambiguous'],
            'legacy move' => ['reuse_move', 'item_read_only'],
            'legacy delete' => ['reuse_delete', 'item_read_only'],
            'missing move' => ['missing_move', 'item_not_found'],
            'foreign move' => ['foreign_move', 'item_not_found'],
            'missing delete' => ['missing_delete', 'item_not_found'],
            'foreign delete' => ['foreign_delete', 'item_not_found'],
        ];
    }

    public function _after(FunctionalTester $I)
    {
        if ($this->flowId) {
            $runs = \Yii::$app->db->createCommand(
                'SELECT id FROM item_flow_runs WHERE flow_id = :id', [':id' => $this->flowId]
            )->queryColumn();
            if ($runs) {
                \Yii::$app->db->createCommand()->delete('item_flow_step_results', ['run_id' => $runs])->execute();
                \Yii::$app->db->createCommand()->delete('item_flow_runs', ['id' => $runs])->execute();
            }
        }
        parent::_after($I);
        if ($this->templateTaskId) {
            \Yii::$app->db->createCommand()->delete('checklist_template_tasks', ['id' => $this->templateTaskId])->execute();
        }
        if ($this->templateId) {
            \Yii::$app->db->createCommand()->delete('checklist_templates', ['id' => $this->templateId])->execute();
        }
        $this->templateId = $this->templateTaskId = null;
    }

    private function createData(array $overrides = [])
    {
        return FacultySaveFields::item(array_merge([
            'title' => 'Synthetic operation item', 'material_type' => 'book',
        ], $overrides), true);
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
            'resource_data' => json_encode(['title' => 'Synthetic existing member', 'materialType' => 'book']),
            'folder_name' => $folderName, 'position_in_folder' => $position, 'display_order' => $order,
            'item_status' => 'pending',
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function grouped($submissionId, $folderId)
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
        $group = (new FacultyFolderGrouping())->group($folders, $items);
        $folder = array_values(array_filter($group['folders'], function ($entry) use ($folderId) {
            return (int)$entry['folder_id'] === (int)$folderId;
        }));
        return [
            'root' => $group['root'],
            'folderItems' => $folder ? $folder[0]['items'] : [],
        ];
    }

    private function mixedRoot($submissionId)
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
        $grouped = (new FacultyFolderGrouping())->group($folders, $items);
        $folderRows = array_column($folders, null, 'folder_id');
        $itemRows = [
            'new' => array_column($items['new'], null, 'id'),
            'reuse' => array_column($items['reuse'], null, 'id'),
        ];
        $members = [];
        foreach ($grouped['folders'] as $index => $folder) {
            $members[] = [
                'kind' => 'folder', 'id' => (int)$folder['folder_id'],
                'display_order' => $folderRows[$folder['folder_id']]['display_order'], 'stable_order' => $index,
            ];
        }
        foreach ($grouped['root'] as $index => $reference) {
            $members[] = $reference + [
                'display_order' => $itemRows[$reference['kind']][$reference['id']]['display_order'],
                'stable_order' => count($grouped['folders']) + $index,
            ];
        }
        usort($members, function ($left, $right) {
            if ($left['display_order'] === null || $right['display_order'] === null) {
                if ($left['display_order'] !== $right['display_order']) {
                    return $left['display_order'] === null ? 1 : -1;
                }
            } elseif ((int)$left['display_order'] !== (int)$right['display_order']) {
                return (int)$left['display_order'] <=> (int)$right['display_order'];
            }
            if ($left['kind'] !== $right['kind']) {
                return $left['kind'] === 'folder' ? -1 : 1;
            }
            return $left['stable_order'] <=> $right['stable_order'];
        });
        return array_map(function ($member) {
            return ['kind' => $member['kind'], 'id' => $member['id']];
        }, $members);
    }

    private function updatedContext(array $context, array $result)
    {
        foreach ($result['placement_updates'] as $update) {
            if ($update['kind'] === 'folder') {
                $context['folders'][$update['id']][$update['column']] = $update['value'];
            } elseif ($update['kind'] === 'new') {
                $context['items']['new'][$update['id']]->{$update['column']} = $update['value'];
            } else {
                $context['items']['reuse'][$update['id']][$update['column']] = $update['value'];
            }
        }
        return $context;
    }

    private function refs(array $references, array $excludeIds)
    {
        return array_values(array_filter($references, function ($reference) use ($excludeIds) {
            return !in_array($reference['id'], $excludeIds, true);
        }));
    }

    private function findById(array $items, $id)
    {
        foreach ($items as $item) {
            if ((int)$item['id'] === (int)$id) {
                return $item;
            }
        }
        Assert::fail('Expected represented item ' . $id . '.');
    }

    private function snapshot($submissionId)
    {
        $db = \Yii::$app->db;
        $snapshot = [];
        foreach (['submission_new_resources', 'submission_reuse_resources', 'submission_folders'] as $table) {
            $idColumn = $table === 'submission_folders' ? 'folder_id' : 'id';
            $snapshot[$table] = $db->createCommand(
                'SELECT * FROM ' . $table . ' WHERE submission_id = :id ORDER BY ' . $idColumn,
                [':id' => $submissionId]
            )->queryAll();
        }
        $snapshot['submission_publication_state'] = $db->createCommand(
            'SELECT * FROM submission_publication_state WHERE submission_id = :id ORDER BY item_kind, item_id',
            [':id' => $submissionId]
        )->queryAll();
        return $snapshot;
    }

    private function publicationStateAndEvents($submissionId)
    {
        $db = \Yii::$app->db;
        return [
            'state' => $db->createCommand(
                'SELECT * FROM submission_publication_state WHERE submission_id = :id ORDER BY item_kind, item_id',
                [':id' => $submissionId]
            )->queryAll(),
            'events' => $db->createCommand(
                'SELECT * FROM workflow_events WHERE submission_id = :id ORDER BY id', [':id' => $submissionId]
            )->queryAll(),
        ];
    }

    private function count($table, array $condition)
    {
        return (int)(new \yii\db\Query())->from($table)->where($condition)->count('*', \Yii::$app->db);
    }

    private function insertChecklistTemplate()
    {
        \Yii::$app->db->createCommand()->insert('checklist_templates', [
            'name' => $this->prefix . 'template-' . bin2hex(random_bytes(4)), 'format' => 'any', 'is_active' => 1,
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function insertTemplateTask($templateId)
    {
        \Yii::$app->db->createCommand()->insert('checklist_template_tasks', [
            'template_id' => $templateId, 'label' => 'Synthetic task', 'task_order' => 1, 'optional' => 0,
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }
}
