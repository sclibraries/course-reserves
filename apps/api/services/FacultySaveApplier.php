<?php

namespace app\services;

use app\models\MaterialTypes;
use app\models\SubmissionNewResource;

/** Applies faculty content and lifecycle changes using rows already held by the save context. */
class FacultySaveApplier
{
    public function create($submissionId, array $data, $folderId, array $context)
    {
        $item = new SubmissionNewResource();
        $item->submission_id = (int)$submissionId;
        $item->is_reuse = $data['is_reuse'] ? 1 : 0;
        $item->priority = $data['priority'];
        $item->item_status = 'pending';
        $this->createData($item, $data);

        $placement = new FacultySavePlacement();
        $placed = $placement->forCreate($item, $folderId, $context);
        // Input is normalized; model defaults would replace intentional NULL placement with 999.
        if (!$item->save(false)) {
            throw new \RuntimeException('Failed to create faculty item: ' . json_encode($item->errors));
        }
        (new SubmissionPublicationStateService())->lockForWrite('new', $item->id, $submissionId);
        $placed['changes'][] = ['kind' => 'new', 'id' => (int)$item->id];

        return [
            'id' => (int)$item->id, 'item' => $item,
            'placement_changes' => $placed['changes'], 'placement_updates' => $placed['updates'],
        ];
    }

    public function move($kind, $id, $folderId, array $context)
    {
        $item = $this->newItem($kind, $id, $context);
        $placed = (new FacultySavePlacement())->forMove($item, $folderId, $context);
        return ['placement_changes' => $placed['changes'], 'placement_updates' => $placed['updates']];
    }

    public function delete($kind, $id, array $context)
    {
        $item = $this->newItem($kind, $id, $context);
        (new SubmissionPublicationStateService())->remove($kind, $id);
        if ($item->delete() === false) {
            throw new \RuntimeException('Failed to delete faculty item: ' . json_encode($item->errors));
        }
        return ['placement_changes' => []];
    }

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

    private function createData(SubmissionNewResource $item, array $data)
    {
        $rules = FacultySaveFields::RULES['item'];
        $editable = array_filter($data, function ($field) use ($rules) {
            return empty($rules[$field]['create_only']);
        }, ARRAY_FILTER_USE_KEY);
        $result = (new FacultySaveItemData())->apply(['resource_data' => '[]'], $editable);
        $resource = $result['resource_data'];
        $keys = [
            'instance_id' => 'instanceId', 'instance_hrid' => 'instanceHrid',
            'holdings_id' => 'holdingsId',
            'chapter_title' => 'chapterTitle', 'temporary_location_id' => 'temporaryLocationId',
            'permanent_location_id' => 'permanentLocationId', 'temporary_location' => 'temporaryLocationObject',
            'permanent_location' => 'permanentLocationObject', 'eds' => 'eds', 'copy' => 'copy',
        ];
        foreach ($keys as $field => $key) {
            if (array_key_exists($field, $data)) {
                $resource[$key] = $data[$field];
            }
        }
        $item->source_resource_id = $data['source_resource_id'] ?? null;
        $item->source_folio_instance_id = $data['source_folio_instance_id'] ?? null;
        if ($item->is_reuse) {
            $item->source_barcode = $data['barcode'] ?? null;
            $item->source_call_number = $data['call_number'] ?? null;
        } else {
            if (array_key_exists('barcode', $data)) { $resource['barcode'] = $data['barcode']; }
            if (array_key_exists('call_number', $data)) { $resource['callNumber'] = $data['call_number']; }
        }
        $item->resource_data = json_encode($resource, JSON_UNESCAPED_SLASHES);
        foreach ($result['columns'] as $column => $value) {
            $item->$column = $value;
        }
        $type = MaterialTypes::find()->where(['name' => $data['material_type']])->one();
        $item->material_type_id = $type ? $type->material_type_id : null;
    }

    private function newItem($kind, $id, array $context)
    {
        if (!isset($context['items'][$kind][$id])) { throw new \DomainException('item_not_found'); }
        if ($kind !== 'new') { throw new \DomainException('item_read_only'); }
        return $context['items'][$kind][$id];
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
