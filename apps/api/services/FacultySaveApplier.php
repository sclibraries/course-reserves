<?php

namespace app\services;

use app\models\MaterialTypes;
use app\models\SubmissionNewResource;

/** Applies faculty content changes to one already-locked new item. */
class FacultySaveApplier
{
    public function apply(SubmissionNewResource $item, array $changes)
    {
        $attributes = $item->getAttributes();
        $beforeSnapshot = PublicationDraftSnapshot::fromNewItem($attributes);
        $result = (new FacultySaveItemData())->apply($attributes, $changes);

        if ($result['resource_data_changed']) {
            $item->resource_data = json_encode($result['resource_data'], JSON_UNESCAPED_SLASHES);
        }
        if ($result['corrections_changed']) {
            $item->staff_corrections_json = json_encode($result['corrections'], JSON_UNESCAPED_SLASHES);
        }
        foreach ($result['columns'] as $column => $value) {
            $item->$column = $value;
        }
        if (in_array('material_type', $result['changed_fields'], true)) {
            $type = MaterialTypes::find()->where(['name' => $changes['material_type']])->one();
            $item->material_type_id = $type ? $type->material_type_id : null;
        }

        $afterSnapshot = PublicationDraftSnapshot::fromNewItem($item->getAttributes());
        $publicationFields = $this->changedFields($beforeSnapshot, $afterSnapshot);
        if (in_array('oclcNumber', $result['changed_fields'], true)) {
            $publicationFields[] = 'oclcNumber';
        }
        $publicationFields = array_values(array_unique($publicationFields));

        if ($item->getDirtyAttributes() && !$item->save()) {
            throw new \RuntimeException('Failed to save faculty item changes: ' . json_encode($item->errors));
        }

        return [
            'changed_fields' => $result['changed_fields'],
            'publication_fields' => $publicationFields,
            'before' => $result['before'],
            'after' => $result['after'],
        ];
    }

    private function changedFields(array $before, array $after)
    {
        $fields = [];
        foreach (array_keys($before + $after) as $key) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if (is_array($old) && is_array($new)) {
                $fields = array_merge($fields, $this->changedFields($old, $new));
            } elseif (!array_key_exists($key, $before) || !array_key_exists($key, $after) || $old !== $new) {
                $fields[] = $key;
            }
        }
        return $fields;
    }

}
