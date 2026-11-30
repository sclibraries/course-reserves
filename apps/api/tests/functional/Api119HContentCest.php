<?php

require_once __DIR__ . '/../_support/Api109FunctionalCest.php';

use PHPUnit\Framework\Assert;
use app\models\SubmissionNewResource;
use app\services\FacultySaveApplier;

class Api119HContentCest extends Api109FunctionalCest
{
    public function appliesContentChangesAndLeavesUntouchedItemsAlone(FunctionalTester $I)
    {
        $submissionId = $this->createSubmission('content-applier');
        $db = \Yii::$app->db;
        $itemId = (int)$db->createCommand(
            'SELECT id FROM submission_new_resources WHERE submission_id = :id LIMIT 1', [':id' => $submissionId]
        )->queryScalar();
        $db->createCommand()->update('submission_new_resources', [
            'resource_data' => json_encode([
                'title' => 'Stored title', 'name' => 'Old title alias',
                'publicationYear' => '2020', 'publication_year' => 'Old year alias',
                'journalTitle' => 'Old journal', 'journal_title' => 'Another old journal', 'journal' => 'Old canonical',
                'fullTextUrl' => 'https://example.test/old', 'item_url' => 'https://example.test/older',
                'materialTypeKey' => 'book', 'material_type_key' => 'book', 'materialType' => 'book',
                'oclcNumber' => 'oclc-old', 'unrelated' => 'keep me',
            ]),
            'material_type_id' => $this->materialTypeId('book'),
            'staff_material_type_id' => $this->materialTypeId('ebook'),
            'staff_corrections_json' => json_encode([
                'title' => 'Staff title', 'publication_year' => '1999', 'authors' => 'Keep correction',
            ]),
        ], ['id' => $itemId])->execute();
        $db->createCommand()->insert('submission_new_resources', [
            'submission_id' => $submissionId,
            'resource_data' => json_encode(['title' => 'Untouched sibling']),
            'item_status' => 'pending',
        ])->execute();
        $siblingId = (int)$db->getLastInsertID();
        $siblingBefore = $this->row($siblingId);
        $db->createCommand()->insert('submission_new_resources', [
            'submission_id' => $submissionId,
            'resource_data' => json_encode(['title' => '', 'url' => 'ftp://example.test/disallowed']),
            'item_status' => 'pending',
        ])->execute();
        $invalidContentId = (int)$db->getLastInsertID();

        $changes = [
            'title' => 'Faculty title', 'publicationYear' => '2026', 'material_type' => 'article',
            'journalTitle' => 'Synthetic journal', 'url' => 'https://example.test/new',
            'displayStartDate' => '2027-01-02', 'displayEndDate' => null,
            'pages' => '15-18', 'oclcNumber' => 'oclc-new',
            'faculty_notes' => 'Synthetic faculty note', 'assignedPages' => '15-18',
        ];
        $itemClass = get_class(new class extends SubmissionNewResource {
            public $saveCalls = 0;
            public $saveSucceeds = true;

            public function save($runValidation = true, $attributeNames = null)
            {
                $this->saveCalls++;
                if (!$this->saveSucceeds) {
                    return false;
                }
                return parent::save($runValidation, $attributeNames);
            }
        });
        $item = $itemClass::findOne($itemId);
        $applier = new FacultySaveApplier();
        $result = $applier->apply($item, $changes);

        Assert::assertSame(1, $item->saveCalls);
        Assert::assertSame([
            'title', 'publicationYear', 'material_type', 'journalTitle', 'url', 'displayStartDate',
            'pages', 'oclcNumber', 'faculty_notes', 'assignedPages',
        ], $result['changed_fields']);
        Assert::assertContains('title', $result['publication_fields']);
        Assert::assertContains('display_start_date', $result['publication_fields']);
        Assert::assertContains('oclcNumber', $result['publication_fields']);
        Assert::assertSame('Staff title', $result['before']['title']['correction']);
        Assert::assertSame('article', $result['after']['material_type']['original']);
        $stored = $this->row($itemId);
        $data = json_decode($stored['resource_data'], true);
        Assert::assertSame('Synthetic journal', $data['journal']);
        Assert::assertSame('https://example.test/new', $data['url']);
        Assert::assertSame('article', $data['materialType']);
        Assert::assertSame('2027-01-02', $data['displayStartDate']);
        Assert::assertArrayNotHasKey('displayEndDate', $data);
        Assert::assertSame('2026', $data['publicationYear']);
        Assert::assertSame('15-18', $data['pages']);
        Assert::assertSame('keep me', $data['unrelated']);
        foreach ([
            'name', 'publication_year', 'journalTitle', 'journal_title', 'fullTextUrl', 'item_url',
            'materialTypeKey', 'material_type_key',
        ] as $alias) {
            Assert::assertArrayNotHasKey($alias, $data);
        }
        Assert::assertSame('Synthetic faculty note', $stored['faculty_notes']);
        Assert::assertSame('15-18', $stored['assigned_pages']);
        Assert::assertSame($this->materialTypeId('article'), (int)$stored['material_type_id']);
        Assert::assertNull($stored['staff_material_type_id']);
        Assert::assertSame(['authors' => 'Keep correction'], json_decode($stored['staff_corrections_json'], true));
        Assert::assertSame($siblingBefore, $this->row($siblingId));

        $staleTimestamp = '2001-01-01 00:00:00';
        $db->createCommand()->update('submission_new_resources', ['updated_at' => $staleTimestamp], ['id' => $itemId]);
        $item->refresh();
        $item->saveCalls = 0;
        $rowBeforeNoOp = $this->row($itemId);
        $noOp = $applier->apply($item, $changes);
        Assert::assertSame(['changed_fields' => [], 'publication_fields' => [], 'before' => [], 'after' => []], $noOp);
        Assert::assertSame(0, $item->saveCalls);
        Assert::assertSame($rowBeforeNoOp, $this->row($itemId));

        $failedItem = $itemClass::findOne($itemId);
        $failedItem->saveSucceeds = false;
        try {
            $applier->apply($failedItem, ['faculty_notes' => 'Synthetic failed write']);
            Assert::fail('Expected a failed item save to throw.');
        } catch (\RuntimeException $exception) {
            Assert::assertNotSame('', $exception->getMessage());
        }
        Assert::assertSame($rowBeforeNoOp, $this->row($itemId));

        $notesOnly = $applier->apply($item, ['faculty_notes' => 'Notes without publication change']);
        Assert::assertSame(['faculty_notes'], $notesOnly['changed_fields']);
        Assert::assertSame([], $notesOnly['publication_fields']);
        Assert::assertSame($siblingBefore, $this->row($siblingId));

        $invalidItem = SubmissionNewResource::findOne($invalidContentId);
        $invalidChange = $applier->apply($invalidItem, ['faculty_notes' => 'Notes despite stored content']);
        $storedInvalidItem = $this->row($invalidContentId);
        Assert::assertSame(['faculty_notes'], $invalidChange['changed_fields']);
        Assert::assertSame([], $invalidChange['publication_fields']);
        Assert::assertSame('', json_decode($storedInvalidItem['resource_data'], true)['title']);
        Assert::assertSame('ftp://example.test/disallowed', json_decode($storedInvalidItem['resource_data'], true)['url']);
        Assert::assertSame('Notes despite stored content', $storedInvalidItem['faculty_notes']);
    }

    private function row($id)
    {
        return SubmissionNewResource::find()->where(['id' => $id])->asArray()->one();
    }
}
