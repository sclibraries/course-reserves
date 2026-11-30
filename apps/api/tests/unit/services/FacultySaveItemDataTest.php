<?php

use app\services\FacultySaveItemData;

class FacultySaveItemDataTest extends \Codeception\Test\Unit
{
    /** @dataProvider fieldMappings */
    public function testMapsFacultyFieldsToStoredFields(
        $field,
        $value,
        array $item,
        $storedKey,
        $column = null,
        array $removedAliases = []
    )
    {
        $result = (new FacultySaveItemData())->apply($item, [$field => $value]);

        if ($column === null) {
            $this->assertSame($value, $result['resource_data'][$storedKey]);
        } else {
            $this->assertSame($value, $result['columns'][$column]);
        }
        foreach ($removedAliases as $alias) {
            $this->assertArrayNotHasKey($alias, $result['resource_data']);
        }
        $this->assertSame([$field], $result['changed_fields']);
    }

    public function fieldMappings()
    {
        return [
            'journal title' => [
                'journalTitle', 'Synthetic Journal',
                ['resource_data' => json_encode(['journalTitle' => 'Old Journal'])], 'journal', null, ['journalTitle'],
            ],
            'material type' => [
                'material_type', 'article',
                [
                    'resource_data' => json_encode(['materialTypeKey' => 'book']),
                    'staff_material_type_id' => 4,
                ], 'materialType', null, ['materialTypeKey'],
            ],
            'faculty notes column' => [
                'faculty_notes', 'Synthetic note',
                ['resource_data' => '{}', 'faculty_notes' => null], null, 'faculty_notes',
            ],
            'assigned pages column' => [
                'assignedPages', '12-14',
                ['resource_data' => '{}', 'assigned_pages' => null], null, 'assigned_pages',
            ],
            'start date' => [
                'displayStartDate', '2027-01-02',
                ['resource_data' => json_encode(['startVisibility' => '2026-01-02'])], 'displayStartDate', null,
                ['startVisibility'],
            ],
            'end date null clear' => [
                'displayEndDate', null,
                ['resource_data' => json_encode(['endVisibility' => '2026-01-02'])], 'displayEndDate', null,
                ['endVisibility'],
            ],
            'ordinary field keeps its key' => [
                'title', 'Synthetic title',
                ['resource_data' => json_encode(['title' => 'Old title', 'name' => 'Old alias'])], 'title', null,
                ['name'],
            ],
            'field without shared aliases keeps its key' => [
                'oclcNumber', 'oclc-123',
                ['resource_data' => json_encode(['oclcNumber' => 'oclc-old'])], 'oclcNumber',
            ],
        ];
    }

    public function testRemovesFieldAliasesAndPreservesUnrelatedData()
    {
        $data = [
            'title' => 'Old title', 'name' => 'Old alias',
            'journalTitle' => 'Old journal', 'journal_title' => 'Another old journal', 'journal' => 'Old canonical',
            'fullTextUrl' => 'https://example.test/old', 'item_url' => 'https://example.test/older',
            'materialTypeKey' => 'book', 'material_type_key' => 'book', 'materialType' => 'book',
            'custom' => ['keep' => true],
        ];
        $result = (new FacultySaveItemData())->apply(['resource_data' => json_encode($data)], [
            'title' => 'New title', 'journalTitle' => 'New journal', 'url' => 'https://example.test/new',
            'material_type' => 'article',
        ]);

        foreach (['name', 'journalTitle', 'journal_title', 'fullTextUrl', 'item_url', 'materialTypeKey', 'material_type_key'] as $alias) {
            $this->assertArrayNotHasKey($alias, $result['resource_data']);
        }
        $this->assertSame('New title', $result['resource_data']['title']);
        $this->assertSame('New journal', $result['resource_data']['journal']);
        $this->assertSame('https://example.test/new', $result['resource_data']['url']);
        $this->assertSame('article', $result['resource_data']['materialType']);
        $this->assertSame(['keep' => true], $result['resource_data']['custom']);
    }

    public function testRemovesOnlyCorrectionsForChangedInputNamesAndClearsTypeOverride()
    {
        $result = (new FacultySaveItemData())->apply([
            'resource_data' => json_encode(['title' => 'Stored', 'publicationYear' => '2020']),
            'staff_corrections_json' => json_encode([
                'title' => 'Staff title', 'publication_year' => null, 'authors' => 'Keep correction',
            ]),
            'staff_material_type_id' => 7,
        ], ['title' => 'Faculty title', 'publicationYear' => '2026', 'material_type' => 'article']);

        $this->assertSame(['authors' => 'Keep correction'], $result['corrections']);
        $this->assertNull($result['columns']['staff_material_type_id']);
        $this->assertSame(['title', 'publicationYear', 'material_type'], $result['changed_fields']);
        $this->assertSame('Staff title', $result['before']['title']['correction']);
        $this->assertTrue($result['before']['title']['correction_present']);
        $this->assertNull($result['before']['publicationYear']['correction']);
        $this->assertTrue($result['before']['publicationYear']['correction_present']);
        $this->assertNull($result['after']['title']['correction']);
        $this->assertSame(7, $result['before']['material_type']['staff_material_type_id']);
    }

    /** @dataProvider noOriginalChangeCases */
    public function testNullOrSameOriginalWithoutCorrectionIsANoOp(array $resourceData, array $changes)
    {
        $result = (new FacultySaveItemData())->apply(['resource_data' => json_encode($resourceData)], $changes);

        $this->assertSame($resourceData, $result['resource_data']);
        $this->assertSame([], $result['changed_fields']);
        $this->assertFalse($result['resource_data_changed']);
        $this->assertFalse($result['corrections_changed']);
        $this->assertSame([], $result['columns']);
        $this->assertSame([], $result['before']);
        $this->assertSame([], $result['after']);
    }

    public function noOriginalChangeCases()
    {
        return [
            'same original' => [['title' => 'Same title', 'custom' => 'keep'], ['title' => 'Same title']],
            'null on missing field' => [['custom' => 'keep'], ['authors' => null]],
            'null on stored null' => [['authors' => null, 'custom' => 'keep'], ['authors' => null]],
        ];
    }
}
