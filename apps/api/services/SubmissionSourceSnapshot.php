<?php

namespace app\services;

use Yii;

/** Captures the versioned, allowlisted source inputs a course-specific copy needs. */
class SubmissionSourceSnapshot
{
    public const VERSION = 3;

    private const PRIVATE_METADATA_FIELDS = [
        'internalnote', 'internalnotes', 'staffnote', 'staffnotes', 'librarynote', 'librarynotes',
        'facultynote', 'facultynotes', 'privatenote', 'privatenotes',
    ];

    public static function capture($resourceId)
    {
        $resourceId = SourceResourceId::canonical($resourceId);
        if ($resourceId === null) {
            return null;
        }
        $source = Yii::$app->db->createCommand(
            'SELECT name, item_url, description, material_type_id, start_visibility, end_visibility, use_proxy, '
            . 'use_primary_link_visibility, primary_link_start_visibility, primary_link_end_visibility '
            . 'FROM resources WHERE resource_id = :id LIMIT 1 LOCK IN SHARE MODE',
            [':id' => $resourceId]
        )->queryOne();
        if (!$source) {
            return null;
        }

        return [
            'version' => self::VERSION,
            'title' => $source['name'],
            'url' => $source['item_url'],
            'description' => $source['description'],
            'material_type_id' => $source['material_type_id'] === null ? null : (int)$source['material_type_id'],
            'display_start_date' => $source['start_visibility'],
            'display_end_date' => $source['end_visibility'],
            'use_proxy' => (int)$source['use_proxy'],
            'copy_inputs' => [
                'primary_link' => [
                    'url' => $source['item_url'],
                    'use_proxy' => (int)$source['use_proxy'],
                    'use_primary_link_visibility' => (int)$source['use_primary_link_visibility'],
                    'primary_link_start_visibility' => $source['primary_link_start_visibility'],
                    'primary_link_end_visibility' => $source['primary_link_end_visibility'],
                ],
                'additional_links' => self::additionalLinks($resourceId),
                'bibliographic_metadata' => self::bibliographicMetadata($resourceId),
                'public_metadata' => self::publicMetadata($resourceId),
            ],
        ];
    }

    public static function emptySnapshot()
    {
        return [
            'version' => self::VERSION,
            'copy_inputs' => [
                'primary_link' => [
                    'url' => null,
                    'use_proxy' => 0,
                    'use_primary_link_visibility' => 0,
                    'primary_link_start_visibility' => null,
                    'primary_link_end_visibility' => null,
                ],
                'additional_links' => [],
                'bibliographic_metadata' => array_fill_keys(
                    array_keys(SubmissionBibliographicFieldAliases::FIELDS), null
                ),
                'public_metadata' => [],
            ],
        ];
    }

    private static function additionalLinks($resourceId)
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT url, title, description, `order`, use_proxy, use_link_visibility, start_visibility, end_visibility '
            . 'FROM resource_links WHERE resource_id = :id ORDER BY `order`, url, title, link_id LOCK IN SHARE MODE',
            [':id' => (int)$resourceId]
        )->queryAll();
        return array_map(function ($row) {
            return [
                'url' => $row['url'],
                'label' => $row['title'],
                'description' => $row['description'],
                'order' => $row['order'] === null ? null : (int)$row['order'],
                'use_proxy' => (int)$row['use_proxy'],
                'use_link_visibility' => (int)$row['use_link_visibility'],
                'start_visibility' => $row['start_visibility'],
                'end_visibility' => $row['end_visibility'],
            ];
        }, $rows);
    }

    private static function publicMetadata($resourceId)
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT field_name, field_value FROM resource_metadata WHERE resource_id = :resource_id '
            . 'ORDER BY metadata_id LOCK IN SHARE MODE',
            [':resource_id' => (int)$resourceId]
        )->queryAll();
        $rows = array_filter($rows, function ($row) {
            $name = strtolower(str_replace(['_', '-', ' '], '', $row['field_name']));
            return !in_array($name, self::PRIVATE_METADATA_FIELDS, true);
        });
        return array_values(array_map(function ($row) {
            return [
                'field_name' => $row['field_name'],
                'field_value' => $row['field_value'],
                'field' => SubmissionBibliographicFieldAliases::canonicalForName($row['field_name']),
            ];
        }, $rows));
    }

    private static function bibliographicMetadata($resourceId)
    {
        $fieldNames = SubmissionBibliographicFieldAliases::allAliases();
        $holders = [];
        $params = [':resource_id' => (int)$resourceId];
        foreach (array_values(array_unique($fieldNames)) as $index => $fieldName) {
            $holder = ':field_' . $index;
            $holders[] = $holder;
            $params[$holder] = $fieldName;
        }
        $rows = Yii::$app->db->createCommand(
            'SELECT field_name, field_value FROM resource_metadata WHERE resource_id = :resource_id '
            . 'AND field_name IN (' . implode(', ', $holders) . ') ORDER BY field_name, field_value LOCK IN SHARE MODE',
            $params
        )->queryAll();
        $values = [];
        foreach ($rows as $row) {
            $values[$row['field_name']] = $row['field_value'];
        }
        return SubmissionBibliographicFieldAliases::canonicalize($values);
    }
}
