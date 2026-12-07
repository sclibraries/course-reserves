<?php

namespace app\services;

use Yii;

/** Reads current editable source fields for the resource mutation invalidation gate. */
class ResourceMutationFingerprint
{
    private const SOURCE_FIELDS = [
        'name', 'item_url', 'description', 'material_type_id', 'start_visibility', 'end_visibility', 'use_proxy',
        'use_primary_link_visibility', 'primary_link_start_visibility', 'primary_link_end_visibility',
    ];

    public function forResource($resourceId)
    {
        $fields = implode(', ', self::SOURCE_FIELDS);
        $resource = Yii::$app->db->createCommand(
            'SELECT ' . $fields . ' FROM resources WHERE resource_id = :id FOR UPDATE', [':id' => (int)$resourceId]
        )->queryOne();
        $metadata = Yii::$app->db->createCommand(
            'SELECT field_name, field_value FROM resource_metadata WHERE resource_id = :id '
            . 'ORDER BY field_name, field_value FOR UPDATE',
            [':id' => (int)$resourceId]
        )->queryAll();
        return ['resource' => $resource, 'metadata' => $metadata, 'links' => $this->links($resourceId)];
    }

    public function links($resourceId)
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT url, title, description, use_proxy, `order`, use_link_visibility, start_visibility, end_visibility '
            . 'FROM resource_links WHERE resource_id = :id '
            . 'ORDER BY `order`, url, title, description, use_proxy, use_link_visibility, start_visibility, '
            . 'end_visibility '
            . 'FOR UPDATE',
            [':id' => (int)$resourceId]
        )->queryAll();
        return array_map(function ($row) {
            $row['use_proxy'] = (int)$row['use_proxy'];
            $row['use_link_visibility'] = (int)$row['use_link_visibility'];
            $row['order'] = $row['order'] === null ? null : (int)$row['order'];
            return $row;
        }, $rows);
    }
}
