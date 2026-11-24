<?php

namespace app\services;

/** Maps normalized faculty changes onto one new-item row's stored fields. */
class FacultySaveItemData
{
    private const FIELD_TARGETS = [
        'journalTitle' => ['resource' => 'journal'],
        'material_type' => ['resource' => 'materialType'],
        'faculty_notes' => ['column' => 'faculty_notes'],
        'assignedPages' => ['column' => 'assigned_pages'],
        'displayStartDate' => ['resource' => 'displayStartDate'],
        'displayEndDate' => ['resource' => 'displayEndDate'],
    ];

    public function apply(array $item, array $changes)
    {
        $resourceData = $this->decode($item['resource_data']);
        $corrections = $this->decode($item['staff_corrections_json'] ?? null);
        $originalData = $resourceData;
        $originalCorrections = $corrections;
        $columns = [];
        $changedFields = [];
        $before = [];
        $after = [];
        $resourceDataFields = SubmissionBibliographicFieldAliases::resourceDataFields();

        foreach ($changes as $field => $value) {
            $target = self::FIELD_TARGETS[$field] ?? [];
            $column = $target['column'] ?? null;
            $storageField = $target['resource'] ?? $column ?? $field;
            $canonical = array_key_exists($field, SubmissionBibliographicFieldAliases::FIELDS) ? $field : null;
            $correctionField = $canonical !== null
                ? (SubmissionBibliographicFieldAliases::inputField($canonical) ?? $canonical)
                : ($field === 'assignedPages' ? $storageField : $field);
            foreach ($resourceDataFields as $inputField => $fieldAliases) {
                if (in_array($field, $fieldAliases, true)) {
                    $correctionField = $inputField;
                    break;
                }
            }
            $aliases = SubmissionBibliographicFieldAliases::FIELDS[$field] ?? [];
            foreach ([$correctionField, $storageField] as $inputField) {
                $aliases = array_merge($aliases, $resourceDataFields[$inputField] ?? []);
            }
            if ($field === 'material_type') {
                $aliases = array_merge($aliases, ['materialTypeKey', 'material_type_key', 'materialType']);
            }
            $aliases = array_values(array_unique(array_merge($aliases, [$storageField])));
            $originalAliases = array_intersect_key($resourceData, array_flip($aliases));
            $oldOriginal = $this->firstValue($resourceData, $aliases);
            if ($column === null) {
                foreach ($aliases as $alias) {
                    if ($alias !== $storageField) {
                        unset($resourceData[$alias]);
                    }
                }
                $resourceData[$storageField] = $value;
                $newOriginal = $value;
                $originalChanged = $originalAliases !== array_intersect_key($resourceData, array_flip($aliases));
            } else {
                $columns[$column] = $value;
                $oldOriginal = $item[$column] ?? null;
                $newOriginal = $value;
                $originalChanged = $oldOriginal !== $value;
            }

            $correctionPresent = array_key_exists($correctionField, $corrections);
            $correctionChanged = $correctionPresent;
            $oldCorrection = $corrections[$correctionField] ?? null;
            unset($corrections[$correctionField]);
            $override = null;
            if ($field === 'material_type') {
                $override = $item['staff_material_type_id'] ?? null;
                $columns['staff_material_type_id'] = null;
                $correctionChanged = $correctionChanged || ($override !== null && $override !== '');
            }

            if (!$originalChanged && !$correctionChanged) {
                continue;
            }
            $changedFields[] = $field;
            $before[$field] = [
                'original' => $oldOriginal,
                'correction' => $oldCorrection,
                'correction_present' => $correctionPresent,
            ];
            $after[$field] = ['original' => $newOriginal, 'correction' => null, 'correction_present' => false];
            if ($field === 'material_type') {
                $before[$field]['staff_material_type_id'] = $override;
                $after[$field]['staff_material_type_id'] = null;
            }
        }

        return [
            'resource_data' => $resourceData,
            'columns' => $columns,
            'corrections' => $corrections,
            'changed_fields' => $changedFields,
            'before' => $before,
            'after' => $after,
            'resource_data_changed' => $resourceData !== $originalData,
            'corrections_changed' => $corrections !== $originalCorrections,
        ];
    }

    private function firstValue(array $data, array $aliases)
    {
        foreach ($aliases as $alias) {
            if (array_key_exists($alias, $data)) {
                return $data[$alias];
            }
        }
        return null;
    }

    private function decode($value)
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        return is_array($value) ? $value : [];
    }
}
