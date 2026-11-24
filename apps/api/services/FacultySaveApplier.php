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
        if (array_key_exists('material_type', $changes)) {
            $type = MaterialTypes::find()->where(['name' => $changes['material_type']])->one();
            $item->material_type_id = $type ? $type->material_type_id : null;
        }

        $this->validateItem($item, $result['resource_data']);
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

    private function validateItem(SubmissionNewResource $item, array $resourceData)
    {
        list($hasTitle, $title) = SubmissionBibliographicFieldAliases::firstPresent($resourceData, 'title');
        if (!$hasTitle) {
            $sourceSnapshot = json_decode($item->source_snapshot_json, true);
            if (isset($sourceSnapshot['title'])) {
                $resourceData['title'] = $sourceSnapshot['title'];
            }
        } else {
            $resourceData['title'] = $title;
        }
        list($hasUrl, $url) = $this->firstValue(
            $resourceData,
            SubmissionBibliographicFieldAliases::resourceDataFields()['url']
        );
        if ($hasUrl) {
            $resourceData['url'] = $url;
        }
        // The shared validator also requires course metadata; this path validates only this item.
        (new SubmissionPayloadService())->validate(
            ['courseCode' => 'item', 'courseTitle' => 'item', 'term' => 'item'],
            [['resource_data' => $resourceData]]
        );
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

    private function firstValue(array $data, array $keys)
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                return [true, $data[$key]];
            }
        }
        return [false, null];
    }
}
