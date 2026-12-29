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
        $prepared = (new PublishedEntryValues())->prepare($projection);
        if (($prepared['status'] ?? null) !== 200) {
            return $prepared;
        }
        $values = $prepared['values'];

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
            : (int)($item['position_in_folder'] ?? 999);
        if ($folder !== null) {
            $this->folderOrder->place($offeringId, $folder['id'], $folder['position']);
        }

        if ($projection['destination_class'] === 'print') {
            return $this->writePhysical($values, $identity, $offeringId, $folder, $order);
        }
        return $this->writeElectronic($projection, $values, $offeringId, $folder, $order);
    }

    private function writeElectronic(array $projection, array $values, $offeringId, $folder, $order)
    {
        $resource = new Resources();
        $resource->name = $values['title'];
        $resource->item_url = $values['url'];
        $resource->description = $values['description'];
        $resource->material_type_id = $projection['effective_material_type']['id'];
        $resource->external_note = $values['public_note'];
        $resource->assigned_pages = $values['assigned_pages'];
        $resource->start_visibility = $values['display_start_date'];
        $resource->end_visibility = $values['display_end_date'];
        $resource->use_proxy = $values['use_proxy'];
        $resource->use_primary_link_visibility = $values['use_primary_link_visibility'];
        $resource->primary_link_start_visibility = $values['primary_link_start_visibility'];
        $resource->primary_link_end_visibility = $values['primary_link_end_visibility'];
        if (!$resource->save(false)) {
            throw new \RuntimeException('The resource row could not be saved.');
        }

        foreach ($values['additional_links'] as $link) {
            $row = new ResourceLinks();
            $row->resource_id = $resource->resource_id;
            $row->url = $link['url'];
            $row->title = $link['title'];
            $row->description = $link['description'];
            $row->order = $link['order'];
            $row->use_proxy = $link['use_proxy'];
            $row->use_link_visibility = $link['use_link_visibility'];
            $row->start_visibility = $link['start_visibility'];
            $row->end_visibility = $link['end_visibility'];
            if (!$row->save()) {
                throw new \RuntimeException('A resource link row could not be saved.');
            }
        }

        $this->writeCitationMetadata($resource->resource_id, $values['bibliographic_metadata']);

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

    private function writePhysical(array $values, array $identity, $offeringId, $folder, $order)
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
            'display_name' => $values['title'],
            'public_note' => $values['public_note'],
            'assigned_pages' => $values['assigned_pages'],
            'start_visibility' => $values['display_start_date'],
            'end_visibility' => $values['display_end_date'],
            'use_visibility' => !empty($values['display_start_date']) || !empty($values['display_end_date']) ? 1 : 0,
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
        foreach ($metadata as $values) {
            $row = new ResourceMetadata();
            $row->resource_id = (int)$resourceId;
            $row->field_name = $values['field_name'];
            $row->field_value = $values['field_value'];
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
            'SELECT display_order FROM submission_folders '
            . 'WHERE submission_id = :submission AND folder_name = :name '
            . 'ORDER BY folder_id LIMIT 1 FOR UPDATE', [
                ':submission' => (int)$item['submission_id'],
                ':name' => $name,
            ]
        )->queryOne();
        $courseFolder = $this->scaffold->findOrCreateCourseFolder($name, true);
        return $courseFolder ? [
            'id' => (int)$courseFolder->folder_id,
            'position' => (int)($row['display_order'] ?? 999),
        ] : null;
    }

}
