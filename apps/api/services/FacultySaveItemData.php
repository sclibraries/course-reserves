<?php

namespace app\services;

/** Maps normalized faculty changes onto one new-item row's stored fields. */
class FacultySaveItemData
{
    public const FIELD_TARGETS = [
        'authors' => ['resource' => 'authors'],
        'publisher' => ['resource' => 'publisher'],
        'publicationYear' => ['resource' => 'publicationYear'],
        'isbn' => ['resource' => 'isbn'],
        'issn' => ['resource' => 'issn'],
        'doi' => ['resource' => 'doi'],
        'edition' => ['resource' => 'edition'],
        'oclcNumber' => ['resource' => 'oclcNumber'],
        'volume' => ['resource' => 'volume'],
        'issue' => ['resource' => 'issue'],
        'pages' => ['resource' => 'pages'],
        'url' => ['resource' => 'url'],
        'displayStartDate' => ['resource' => 'displayStartDate'],
        'displayEndDate' => ['resource' => 'displayEndDate'],
        'journalTitle' => ['resource' => 'journal'],
        'material_type' => ['resource' => 'materialType'],
        'instance_id' => ['resource' => 'instanceId'],
        'instance_hrid' => ['resource' => 'instanceHrid'],
        'holdings_id' => ['resource' => 'holdingsId'],
        'chapter_title' => ['resource' => 'chapterTitle'],
        'copy' => ['resource' => 'copy'],
        'temporary_location_id' => ['resource' => 'temporaryLocationId'],
        'permanent_location_id' => ['resource' => 'permanentLocationId'],
        'temporary_location' => ['resource' => 'temporaryLocationObject'],
        'permanent_location' => ['resource' => 'permanentLocationObject'],
        'eds' => ['resource' => 'eds'],
        'barcode' => ['resource' => 'barcode'],
        'call_number' => ['resource' => 'callNumber'],
        'faculty_notes' => ['column' => 'faculty_notes'],
        'assignedPages' => ['column' => 'assigned_pages'],
    ];

    public static function resourceDataKey($field)
    {
        return self::FIELD_TARGETS[$field]['resource'] ?? null;
    }

    public function apply(array $item, array $changes)
    {
        $resourceData = $this->decode($item['resource_data']);
        $corrections = $this->decode($item['staff_corrections_json'] ?? null);
        $originalData = $resourceData;
        $originalCorrections = $corrections;
        $columns = $changedFields = $before = $after = [];
        $resourceFields = SubmissionBibliographicFieldAliases::resourceDataFields();

        foreach ($changes as $field => $value) {
            $target = self::FIELD_TARGETS[$field] ?? [];
            $column = $target['column'] ?? null;
            $storageField = $target['resource'] ?? $column ?? $field;
            $correctionField = $this->correctionField($field, $column, $resourceFields);
            $aliases = array_unique(array_merge(
                $resourceFields[$correctionField] ?? [],
                SubmissionBibliographicFieldAliases::FIELDS[$field] ?? [],
                $field === 'material_type' ? ['materialTypeKey', 'material_type_key', 'materialType'] : [],
                [$storageField]
            ));
            list($resourceData, $itemColumns, $originalChanged, $oldOriginal) = $this->changeOriginal(
                $item, $resourceData, $value, $storageField, $column, $aliases
            );
            list($corrections, $correctionChanged, $hasCorrection, $oldCorrection, $override) =
                $this->removeCorrection($item, $corrections, $field, $correctionField);
            $columns = array_merge($columns, $itemColumns);
            if ($field === 'material_type') {
                $columns['staff_material_type_id'] = null;
            }
            if (!$originalChanged && !$correctionChanged) {
                continue;
            }

            $changedFields[] = $field;
            $before[$field] = ['original' => $oldOriginal, 'correction' => $oldCorrection,
                'correction_present' => $hasCorrection];
            $after[$field] = ['original' => $value, 'correction' => null, 'correction_present' => false];
            if ($field === 'material_type') {
                $before[$field]['staff_material_type_id'] = $override;
                $after[$field]['staff_material_type_id'] = null;
            }
        }

        return [
            'resource_data' => $resourceData, 'columns' => $columns, 'corrections' => $corrections,
            'changed_fields' => $changedFields, 'before' => $before, 'after' => $after,
            'resource_data_changed' => $resourceData !== $originalData,
            'corrections_changed' => $corrections !== $originalCorrections,
        ];
    }

    private function correctionField($field, $column, array $resourceFields)
    {
        foreach ($resourceFields as $input => $aliases) {
            if (in_array($field, $aliases, true)) { return $input; }
        }
        return $column ?? $field;
    }

    private function changeOriginal(array $item, array $data, $value, $storage, $column, array $aliases)
    {
        $old = $column === null ? $this->firstValue($data, $aliases) : ($item[$column] ?? null);
        if ($value === null && $old === null) { return [$data, [], false, null]; }
        if ($column !== null) { return [$data, [$column => $value], $old !== $value, $old]; }

        $before = array_intersect_key($data, array_flip($aliases));
        foreach ($aliases as $alias) { if ($alias !== $storage) { unset($data[$alias]); } }
        $data[$storage] = $value;
        return [$data, [], $before !== array_intersect_key($data, array_flip($aliases)), $old];
    }

    private function removeCorrection(array $item, array $corrections, $field, $input)
    {
        $present = array_key_exists($input, $corrections);
        $value = $corrections[$input] ?? null;
        unset($corrections[$input]);
        $override = $field === 'material_type' ? ($item['staff_material_type_id'] ?? null) : null;
        return [$corrections, $present || ($override !== null && $override !== ''), $present, $value, $override];
    }

    private function firstValue(array $data, array $aliases)
    {
        foreach ($aliases as $alias) {
            if (array_key_exists($alias, $data)) { return $data[$alias]; }
        }
        return null;
    }

    private function decode($value)
    {
        if (is_string($value)) { $value = json_decode($value, true); }
        return is_array($value) ? $value : [];
    }
}
