<?php

namespace app\services;

use app\models\CourseOfferings;
use app\models\CourseResources;
use app\models\Courses;
use app\models\ResourceLinks;
use app\models\ResourceMetadata;
use app\models\Resources;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\ServerErrorHttpException;

/** Creates a resource with its links, metadata and offering link; the whole operation is one retrying owner. */
class CourseResourceCreateService
{
    public function create($courseId, $folioData, $body)
    {
        $courseId = PublicationDestinationLock::positiveId($courseId);
        $offeringId = PublicationDestinationLock::positiveId($body['offering_id'] ?? null);
        if ($offeringId === null) {
            if (!$courseId || !Courses::findOne($courseId)) {
                throw new NotFoundHttpException('Course not found.');
            }
            throw new BadRequestHttpException('A valid "offering_id" is required.');
        }

        [$resource, $offeringId, $links, $metadata] = Transactional::retrying(function () use (
            $courseId,
            $offeringId,
            $folioData,
            $body
        ) {
            (new PublicationDestinationLock())->lock(['offering_ids' => [$offeringId]]);
            $course = $courseId === null ? null : Courses::findBySql(
                'SELECT * FROM courses WHERE course_id = :id FOR UPDATE', [':id' => $courseId]
            )->one();
            if (!$course) {
                throw new NotFoundHttpException('Course not found.');
            }
            $offering = CourseOfferings::findBySql(
                'SELECT * FROM course_offerings WHERE offering_id = :id FOR UPDATE', [':id' => $offeringId]
            )->one();
            if (!$offering) {
                throw new NotFoundHttpException('Course offering not found.');
            }
            if ((int)$offering->course_id !== (int)$courseId) {
                throw new BadRequestHttpException('The selected offering does not belong to this course.');
            }
            $folioCourseId = $folioData['courseListingId'] ?? null;
            if (!$folioCourseId) {
                throw new BadRequestHttpException('A FOLIO course listing is required.');
            }
            if ((string)$offering->folio_course_id !== (string)$folioCourseId) {
                throw new BadRequestHttpException('The selected offering does not match the FOLIO course listing.');
            }
            if (!($body['title'] ?? null)) {
                throw new BadRequestHttpException('Resource "title" is required.');
            }

            $resource = new Resources();
            $resource->name = $body['title'];
            $resource->item_url = $body['link'] ?? null;
            $resource->description = $body['notes'] ?? null;
            $resource->material_type_id = $body['material_type_id'] ?? null;
            $resource->internal_note = $body['internal_note'] ?? null;
            $resource->external_note = $body['external_note'] ?? null;
            $resource->start_visibility = $body['start_visibility'] ?? null;
            $resource->end_visibility = $body['end_visibility'] ?? null;
            $resource->use_proxy = (int)($body['use_proxy'] ?? 0);
            $resource->folder_id = $body['folder'] ?? null;
            $this->saveResourceOrFail($resource);

            $links = $body['links'] ?? [];
            if (!empty($links) && is_array($links)) {
                (new ResourceMutationService())->replaceLinks($resource->resource_id, $links);
            }
            $this->saveMetadata($resource->resource_id, $body['metadata'] ?? []);

            $courseResource = new CourseResources();
            $courseResource->offering_id = $offering->offering_id;
            $courseResource->resource_id = $resource->resource_id;
            $courseResource->start_visibility = $resource->start_visibility;
            $courseResource->end_visibility = $resource->end_visibility;
            $courseResource->use_resource_visibility = (int)($body['use_resource_visibility'] ?? 0);
            $courseResource->primary_link_start_visibility = $body['primary_link_start_visibility'] ?? null;
            $courseResource->primary_link_end_visibility = $body['primary_link_end_visibility'] ?? null;
            $courseResource->use_primary_link_visibility = (int)($body['use_primary_link_visibility'] ?? 0);
            if (!$courseResource->validate([
                'resource_id', 'order', 'start_visibility', 'end_visibility', 'use_resource_visibility',
                'primary_link_start_visibility', 'primary_link_end_visibility', 'use_primary_link_visibility',
            ])) {
                throw new ServerErrorHttpException('Failed to link resource: ' . json_encode($courseResource->getErrors()));
            }
            if (!$courseResource->save(false)) {
                throw new ServerErrorHttpException('Failed to link resource: ' . json_encode($courseResource->getErrors()));
            }

            $links = ResourceLinks::findBySql(
                'SELECT * FROM resource_links WHERE resource_id = :id ORDER BY link_id FOR UPDATE',
                [':id' => $resource->resource_id]
            )->all();
            $displayLinks = ResourceLinks::findBySql(
                'SELECT * FROM resource_links WHERE resource_id = :id ORDER BY `order`, link_id FOR UPDATE',
                [':id' => $resource->resource_id]
            )->all();
            $metadata = ResourceMetadata::findBySql(
                'SELECT * FROM resource_metadata WHERE resource_id = :id ORDER BY metadata_id FOR UPDATE',
                [':id' => $resource->resource_id]
            )->all();
            $resource->populateRelation('links', $displayLinks);
            $resource->populateRelation('metadata', $metadata);
            return [$resource, $offering->offering_id, $links, $metadata];
        });

        return [
            'resource' => $resource,
            'course_offering' => $offeringId,
            'links' => $links,
            'metadata' => $metadata,
            'success' => true,
        ];
    }

    private function saveResourceOrFail(Resources $resource)
    {
        if (!(new ResourceMutationValidator())->validate($resource)) {
            throw new ServerErrorHttpException('Failed to create resource: ' . json_encode($resource->getErrors()));
        }
        if (!$resource->save(false)) {
            throw new ServerErrorHttpException('Failed to create resource: ' . json_encode($resource->getErrors()));
        }
    }

    private function saveMetadata($resourceId, $metadata)
    {
        foreach (is_array($metadata) ? $metadata : [] as $fieldName => $fieldValue) {
            if (is_string($fieldValue) && trim($fieldValue) === '') {
                continue;
            }
            $row = new ResourceMetadata();
            $row->resource_id = $resourceId;
            $row->field_name = $fieldName;
            $row->field_value = $fieldValue;
            $this->saveOrFail($row, 'Failed to save metadata: ');
        }
    }

    private function saveOrFail($model, $message)
    {
        if (!$model->save()) {
            throw new ServerErrorHttpException($message . json_encode($model->getErrors()));
        }
    }

}
