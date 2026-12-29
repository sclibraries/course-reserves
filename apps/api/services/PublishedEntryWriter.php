<?php

namespace app\services;

use app\models\CourseResources;
use app\models\ResourceLinks;
use app\models\ResourceMetadata;
use app\models\Resources;
use Yii;

class PublishedEntryWriter
{
    private $folderOrder;
    private $scaffold;
    private $identity;

    public function __construct($folderOrder = null, $scaffold = null, $identity = null)
    {
        $this->folderOrder = $folderOrder ?: new CourseFolderOrder();
        $this->scaffold = $scaffold ?: new SubmissionCourseScaffoldService();
        $this->identity = $identity ?: new PhysicalResourceReferenceIdentity();
    }

    public function write($kind, array $item, array $projection, $offeringId)
    {
        $inputs = $projection['inputs'];
        $primaryLink = $projection['copy_inputs']['primary_link'];
        if (!$this->fits($projection)) {
            return ['status' => 422, 'body' => ['error_code' => 'publication_data_too_long']];
        }

        $identity = null;
        if ($projection['destination_class'] === 'print') {
            $identity = $this->identity->resolve($kind, $item);
            $exists = Yii::$app->db->createCommand(
                'SELECT reference_id FROM physical_resource_references '
                . 'WHERE external_resource_id = :external AND offering_id = :offering LIMIT 1 FOR UPDATE', [
                    ':external' => $identity['external_resource_id'],
                    ':offering' => (int)$offeringId,
                ]
            )->queryScalar();
            if ($exists !== false && $exists !== null) {
                return ['status' => 409, 'body' => ['error_code' => 'print_title_already_on_course']];
            }
        }

        $folder = $this->folder($item);
        $order = $folder === null
            ? (int)($item['display_order'] ?? 999)
            : (int)($item['position_in_folder'] ?? 0);
        if ($folder !== null) {
            $this->folderOrder->place($offeringId, $folder['id'], $folder['position']);
        }

        if ($projection['destination_class'] === 'print') {
            return $this->writePhysical($inputs, $identity, $offeringId, $folder, $order);
        }
        return $this->writeElectronic($projection, $inputs, $primaryLink, $offeringId, $folder, $order);
    }

    private function writeElectronic(array $projection, array $inputs, array $primaryLink, $offeringId, $folder, $order)
    {
        $resource = new Resources();
        $resource->name = $this->value($inputs['title'] ?? null);
        $resource->item_url = $this->value($inputs['url'] ?? null);
        $resource->description = $this->value($inputs['description'] ?? null);
        $resource->material_type_id = $projection['effective_material_type']['id'];
        $resource->external_note = $this->value($inputs['public_note'] ?? null);
        $resource->assigned_pages = $this->value($inputs['assigned_pages'] ?? null);
        $resource->start_visibility = $this->value($inputs['display_start_date'] ?? null);
        $resource->end_visibility = $this->value($inputs['display_end_date'] ?? null);
        $resource->use_proxy = (int)$primaryLink['use_proxy'];
        $resource->use_primary_link_visibility = (int)$primaryLink['use_primary_link_visibility'];
        $resource->primary_link_start_visibility = $primaryLink['primary_link_start_visibility'];
        $resource->primary_link_end_visibility = $primaryLink['primary_link_end_visibility'];
        if (!$resource->save(false)) {
            throw new \RuntimeException('The resource row could not be saved.');
        }

        foreach ($projection['copy_inputs']['additional_links'] as $link) {
            $row = new ResourceLinks();
            $row->resource_id = $resource->resource_id;
            $row->url = $link['url'];
            $row->title = $this->value($link['label']);
            $row->description = $this->value($link['description']);
            $row->order = (int)$link['order'];
            $row->use_proxy = (int)$link['use_proxy'];
            $row->use_link_visibility = (int)$link['use_link_visibility'];
            $row->start_visibility = $link['start_visibility'];
            $row->end_visibility = $link['end_visibility'];
            if (!$row->save()) {
                throw new \RuntimeException('A resource link row could not be saved.');
            }
        }

        $this->writeCitationMetadata(
            $resource->resource_id,
            $projection['copy_inputs']['bibliographic_metadata']
        );

        $entry = new CourseResources();
        $entry->offering_id = (int)$offeringId;
        $entry->resource_id = (int)$resource->resource_id;
        $entry->order = $order;
        $entry->folder_id = $folder === null ? null : $folder['id'];
        $entry->start_visibility = $resource->start_visibility;
        $entry->end_visibility = $resource->end_visibility;
        $entry->use_resource_visibility = $resource->start_visibility !== null || $resource->end_visibility !== null ? 1 : 0;
        $entry->primary_link_start_visibility = $resource->primary_link_start_visibility;
        $entry->primary_link_end_visibility = $resource->primary_link_end_visibility;
        $entry->use_primary_link_visibility = $resource->use_primary_link_visibility;
        if (!$entry->save(false)) {
            throw new \RuntimeException('The course resource row could not be saved.');
        }

        $resourceRow = Yii::$app->db->createCommand(
            'SELECT * FROM resources WHERE resource_id = :id', [':id' => (int)$resource->resource_id]
        )->queryOne();
        $entryRow = Yii::$app->db->createCommand(
            'SELECT * FROM course_resources WHERE course_resource_id = :id', [':id' => (int)$entry->course_resource_id]
        )->queryOne();
        return [
            'destination' => [
                'kind' => 'electronic',
                'resource_id' => (int)$resource->resource_id,
                'course_resource_id' => (int)$entry->course_resource_id,
                'offering_id' => (int)$offeringId,
                'shared' => false,
            ],
            'snapshot' => [
                'kind' => 'electronic',
                'resource' => $resourceRow,
                'course_resource' => $entryRow,
                'links' => Yii::$app->db->createCommand(
                    'SELECT * FROM resource_links WHERE resource_id = :id ORDER BY link_id',
                    [':id' => (int)$resource->resource_id]
                )->queryAll(),
                'metadata' => Yii::$app->db->createCommand(
                    'SELECT field_name, field_value FROM resource_metadata '
                    . 'WHERE resource_id = :id ORDER BY metadata_id', [':id' => (int)$resource->resource_id]
                )->queryAll(),
            ],
        ];
    }

    private function writePhysical(array $inputs, array $identity, $offeringId, $folder, $order)
    {
        $db = Yii::$app->db;
        $db->createCommand()->insert('physical_resource_references', [
            'external_resource_id' => $identity['external_resource_id'],
            'folio_instance_id' => $identity['folio_instance_id'],
            'legacy_identifier' => $identity['legacy_identifier'],
            'legacy_identifier_type' => $identity['legacy_identifier_type'],
            'identity_status' => $identity['identity_status'],
            'identity_provenance_json' => json_encode($identity['provenance'], JSON_UNESCAPED_SLASHES),
            'resource_type' => 'physical',
            'display_name' => (string)($inputs['title'] ?? ''),
            'public_note' => $this->value($inputs['public_note'] ?? null),
            'assigned_pages' => $this->value($inputs['assigned_pages'] ?? null),
            'start_visibility' => $this->value($inputs['display_start_date'] ?? null),
            'end_visibility' => $this->value($inputs['display_end_date'] ?? null),
            'use_visibility' => !empty($inputs['display_start_date']) || !empty($inputs['display_end_date']) ? 1 : 0,
            'offering_id' => (int)$offeringId,
            'order' => $order,
            'folder_id' => $folder === null ? null : $folder['id'],
        ])->execute();
        $referenceId = (int)$db->getLastInsertID();
        $reference = $db->createCommand(
            'SELECT * FROM physical_resource_references WHERE reference_id = :id', [':id' => $referenceId]
        )->queryOne();
        return [
            'destination' => [
                'kind' => 'physical',
                'physical_reference_id' => $referenceId,
                'offering_id' => (int)$offeringId,
                'external_resource_id' => $identity['external_resource_id'],
                'shared' => false,
            ],
            'snapshot' => ['kind' => 'physical', 'reference' => $reference],
        ];
    }

    private function writeCitationMetadata($resourceId, array $metadata)
    {
        $fields = [
            'authors' => 'author',
            'publisher' => 'publisher',
            'publicationYear' => 'publication_date',
            'isbn' => 'isbn',
            'issn' => 'issn',
            'doi' => 'doi',
            'journalTitle' => 'journal_title',
            'volume' => 'volume',
            'issue' => 'issue',
            'edition' => 'edition',
            'pages' => 'pages',
        ];
        foreach ($fields as $field => $name) {
            $value = $metadata[$field] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            $row = new ResourceMetadata();
            $row->resource_id = (int)$resourceId;
            $row->field_name = $name;
            $row->field_value = (string)$value;
            if (!$row->save()) {
                throw new \RuntimeException('A resource metadata row could not be saved.');
            }
        }
    }

    private function folder(array $item)
    {
        $name = trim((string)($item['folder_name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $row = Yii::$app->db->createCommand(
            'SELECT course_folder_id, display_order FROM submission_folders '
            . 'WHERE submission_id = :submission AND folder_name = :name '
            . 'ORDER BY folder_id LIMIT 1 FOR UPDATE', [
                ':submission' => (int)$item['submission_id'],
                ':name' => $name,
            ]
        )->queryOne();
        if ($row && $row['course_folder_id'] !== null) {
            return ['id' => (int)$row['course_folder_id'], 'position' => (int)($row['display_order'] ?? 999)];
        }
        $courseFolder = $this->scaffold->findOrCreateCourseFolder($name, true);
        return $courseFolder ? [
            'id' => (int)$courseFolder->folder_id,
            'position' => (int)($row['display_order'] ?? 999),
        ] : null;
    }

    private function fits(array $projection)
    {
        $inputs = $projection['inputs'];
        $links = $projection['copy_inputs']['additional_links'];
        $metadata = $projection['copy_inputs']['bibliographic_metadata'];
        if (!($projection['destination_class'] === 'print'
            ? $this->fitsBytes($inputs['title'] ?? null, 65535)
            : $this->fitsChars($inputs['title'] ?? null, 1025))
            || !$this->fitsChars($inputs['url'] ?? null, 2048)
            || !$this->fitsBytes($inputs['description'] ?? null, 65535)
            || !$this->fitsBytes($inputs['public_note'] ?? null,
                $projection['destination_class'] === 'print' ? 65535 : 16777215)
            || !$this->fitsBytes($inputs['assigned_pages'] ?? null, 65535)
            || !$this->fitsDate($inputs['display_start_date'] ?? null)
            || !$this->fitsDate($inputs['display_end_date'] ?? null)
            || !$this->fitsDate($projection['copy_inputs']['primary_link']['primary_link_start_visibility'])
            || !$this->fitsDate($projection['copy_inputs']['primary_link']['primary_link_end_visibility'])) {
            return false;
        }
        foreach ($links as $link) {
            if (!$this->fitsChars($link['url'] ?? null, 2048)
                || !$this->fitsChars($link['label'] ?? null, 255)
                || !$this->fitsBytes($link['description'] ?? null, 65535)
                || !$this->fitsDate($link['start_visibility'] ?? null)
                || !$this->fitsDate($link['end_visibility'] ?? null)) {
                return false;
            }
        }
        foreach ($metadata as $value) {
            if (!$this->fitsBytes($value, 65535)) {
                return false;
            }
        }
        return true;
    }

    private function fitsChars($value, $limit)
    {
        return $value === null || (is_scalar($value) && mb_strlen((string)$value, 'UTF-8') <= $limit);
    }

    private function fitsBytes($value, $limit)
    {
        return $value === null || (is_scalar($value) && strlen((string)$value) <= $limit);
    }

    private function fitsDate($value)
    {
        if ($value === null || $value === '') {
            return true;
        }
        if (!is_string($value)) {
            return false;
        }
        $date = \DateTime::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function value($value)
    {
        return $value === null ? null : (string)$value;
    }
}
