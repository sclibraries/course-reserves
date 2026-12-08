<?php

namespace app\services;

use Yii;
use app\models\ResourceLinks;
use app\models\ResourceMetadata;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\UnprocessableEntityHttpException;

/** Applies resource and child-row edits atomically, then invalidates dependent drafts once. */
class ResourceMutationService
{
    private $invalidator;
    private $destinationLocks;
    private $mutationLock;
    private $registry;
    private $removalReset;
    private $fingerprint;
    private $validator;
    private $probe;

    public function __construct(
        $invalidator = null,
        $destinationLocks = null,
        $registry = null,
        $removalReset = null,
        $probe = null
    ) {
        $this->invalidator = $invalidator ?: new SubmissionPublicationInvalidator();
        $this->destinationLocks = $destinationLocks ?: new PublicationDestinationLock();
        $this->registry = $registry ?: new PublicationDestinationRegistry();
        $this->removalReset = $removalReset ?: new PublicationRemovalReset();
        $this->fingerprint = new ResourceMutationFingerprint();
        $this->validator = new ResourceMutationValidator();
        $this->probe = $probe ?: new NullPublicationDestinationProbe();
        $this->mutationLock = new ResourceMutationLock($this->destinationLocks, null, $this->probe);
    }

    public function update($id, array $data, $publishingItem = null)
    {
        $attempt = 0;
        return Transactional::retrying(function () use ($id, $data, $publishingItem, &$attempt) {
            $attempt++;
            $this->probe->checkpoint('attempt_started', $attempt);
            // An empty id (null, '', 0) means every association, as before; any other value must name one.
            $courseResourceRequested = !empty($data['course_resource_id']);
            $courseResourceId = $courseResourceRequested ? $data['course_resource_id'] : null;
            $locked = $this->mutationLock->lock($id, $courseResourceId, $attempt, $courseResourceRequested);
            $resource = $locked['resource'];
            if (!$resource) {
                throw new NotFoundHttpException('Resource not found');
            }
            $before = $this->fingerprint->forResource($id);
            $metadataData = $data['metadata'] ?? [];
            $linksData = $data['links'] ?? [];
            if (!is_array($metadataData) || !is_array($linksData)) {
                throw new BadRequestHttpException('Metadata and links must be arrays.');
            }
            $visibilityData = $this->visibilityData($data);
            unset(
                $data['metadata'], $data['links'], $data['course_resource_id'], $data['start_visibility'],
                $data['end_visibility'], $data['use_resource_visibility'], $data['primary_link_start_visibility'],
                $data['primary_link_end_visibility'], $data['use_primary_link_visibility']
            );
            $this->normalizeResourceFields($data);

            $resource->suppressSourceInvalidation = true;
            $resource->attributes = $data;
            $saved = $this->validator->validate($resource) && $resource->save(false);
            $resource->suppressSourceInvalidation = false;
            if (!$saved) {
                throw new BadRequestHttpException('Failed to save resource: ' . json_encode($resource->errors));
            }
            $this->saveVisibility(
                $id,
                $locked['course_resources'],
                $locked['course_resource_id'],
                $locked['course_resource_requested'],
                $visibilityData
            );
            $this->saveMetadata($id, $metadataData);
            $this->replaceLinks($id, $linksData);
            $links = ResourceLinks::findBySql(
                'SELECT * FROM resource_links WHERE resource_id = :id ORDER BY `order` FOR UPDATE',
                [':id' => (int)$id]
            )->all();
            $metadata = ResourceMetadata::findBySql(
                'SELECT * FROM resource_metadata WHERE resource_id = :id FOR UPDATE',
                [':id' => (int)$id]
            )->all();
            if ($before !== $this->fingerprint->forResource($id)) {
                $this->invalidator->sourceResourceCurrent($id, [], $publishingItem);
            }
            $this->registry->refresh($locked['destination_ids']);

            $result = [
                'resource' => $resource,
                'links' => $links,
                'metadata' => $metadata,
            ];
            $this->probe->checkpoint('before_commit', $attempt);
            return $result;
        });
    }

    public function addLink($resourceId, array $data)
    {
        $attempt = 0;
        return Transactional::retrying(function () use ($resourceId, $data, &$attempt) {
            $attempt++;
            $this->probe->checkpoint('attempt_started', $attempt);
            $locked = $this->mutationLock->lock($resourceId, null, $attempt);
            if (!$locked['resource']) {
                throw new NotFoundHttpException('Resource not found');
            }
            $link = new ResourceLinks();
            $link->load($data, '');
            $link->resource_id = $resourceId;
            if (!$link->order) {
                $lastLink = Yii::$app->db->createCommand(
                    'SELECT `order` FROM resource_links WHERE resource_id = :id ORDER BY `order` DESC '
                    . 'LIMIT 1 FOR UPDATE',
                    [':id' => (int)$resourceId]
                )->queryScalar();
                $link->order = $lastLink === false ? 1 : (int)$lastLink + 1;
            }
            $saved = $link->save();
            if ($saved) {
                $this->invalidator->sourceResourceCurrent($resourceId);
                $this->registry->refresh($locked['destination_ids']);
            }
            $this->probe->checkpoint('before_commit', $attempt);
            return $saved ? $link : $link->errors;
        });
    }

    public function deleteLink($id)
    {
        $attempt = 0;
        return Transactional::retrying(function () use ($id, &$attempt) {
            $attempt++;
            $this->probe->checkpoint('attempt_started', $attempt);
            $link = ResourceLinks::findOne($id);
            if (!$link) {
                throw new NotFoundHttpException('Link not found');
            }
            $resourceId = (int)$link->resource_id;
            $locked = $this->mutationLock->lock($resourceId, null, $attempt);
            $link = ResourceLinks::findBySql(
                'SELECT * FROM resource_links WHERE link_id = :id FOR UPDATE', [':id' => (int)$id]
            )->one();
            if (!$link) {
                throw new NotFoundHttpException('Link not found');
            }
            if ((int)$link->resource_id !== $resourceId) {
                throw new ItemAssociationChanged('The resource link moved while it was being deleted.');
            }
            if ($link->delete()) {
                $this->invalidator->sourceResourceCurrent($resourceId);
                $this->registry->refresh($locked['destination_ids']);
            }
            $this->probe->checkpoint('before_commit', $attempt);
            return ['success' => true];
        });
    }

    public function delete($id, array $actor)
    {
        return (new CourseResourceRemovalService(
            $this->registry,
            $this->removalReset,
            $this->destinationLocks
        ))->deleteResource($id, $actor);
    }

    private function visibilityData(array $data)
    {
        $visibility = [];
        foreach (['start_visibility', 'end_visibility', 'primary_link_start_visibility', 'primary_link_end_visibility'] as $field) {
            if (array_key_exists($field, $data)) {
                $visibility[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        foreach (['use_resource_visibility', 'use_primary_link_visibility'] as $field) {
            if (isset($data[$field])) {
                $visibility[$field] = $data[$field] ? 1 : 0;
            }
        }
        return $visibility;
    }

    private function normalizeResourceFields(array &$data)
    {
        foreach (['folder' => 'folder_id', 'title' => 'name', 'link' => 'item_url', 'notes' => 'description'] as $from => $to) {
            if (isset($data[$from])) {
                $data[$to] = $data[$from];
                unset($data[$from]);
            }
        }
        if (isset($data['use_proxy'])) {
            $data['use_proxy'] = $data['use_proxy'] ? 1 : 0;
        }
    }

    private function saveVisibility(
        $resourceId,
        array $lockedCourseResources,
        $courseResourceId,
        $courseResourceRequested,
        array $visibility
    )
    {
        if (!$visibility || ($courseResourceRequested && $courseResourceId === null)) {
            return;
        }
        foreach ($lockedCourseResources as $courseResource) {
            if ($courseResourceRequested
                ? (int)$courseResource->course_resource_id !== (int)$courseResourceId
                : (int)$courseResource->resource_id !== (int)$resourceId
            ) {
                continue;
            }
            $courseResource->attributes = $visibility;
            if (!$courseResource->save()) {
                throw new BadRequestHttpException(
                    'Failed to save course-resource visibility: ' . json_encode($courseResource->errors)
                );
            }
        }
    }

    private function saveMetadata($resourceId, array $metadata)
    {
        foreach ($metadata as $field => $value) {
            if ($value === null || $value === '') {
                ResourceMetadata::deleteAll(['resource_id' => $resourceId, 'field_name' => $field]);
                continue;
            }
            if (!is_string($value)) {
                throw new UnprocessableEntityHttpException(
                    'Invalid value for metadata field "' . $field . '".'
                );
            }
            $meta = ResourceMetadata::findBySql(
                'SELECT * FROM resource_metadata WHERE resource_id = :resource AND field_name = :field FOR UPDATE',
                [':resource' => (int)$resourceId, ':field' => $field]
            )->one();
            if (!$meta) {
                $meta = new ResourceMetadata();
                $meta->resource_id = $resourceId;
                $meta->field_name = $field;
            }
            $meta->field_value = $value;
            if (!$meta->save()) {
                throw new BadRequestHttpException('Failed to save metadata: ' . json_encode($meta->errors));
            }
        }
    }

    public function replaceLinks($resourceId, array $links)
    {
        $desired = [];
        foreach ($links as $index => $data) {
            if (!is_array($data)) {
                throw new BadRequestHttpException('Each resource link must be an object.');
            }
            if (empty($data['url'])) {
                continue;
            }
            $desired[] = [
                'url' => $data['url'],
                'title' => $data['title'] ?? null,
                'description' => $data['description'] ?? null,
                'use_proxy' => !empty($data['use_proxy']) ? 1 : 0,
                'order' => $index + 1,
                'use_link_visibility' => !empty($data['use_link_visibility']) ? 1 : 0,
                'start_visibility' => !empty($data['start_visibility']) ? $data['start_visibility'] : null,
                'end_visibility' => !empty($data['end_visibility']) ? $data['end_visibility'] : null,
            ];
        }
        if ($desired === $this->fingerprint->links($resourceId)) {
            return;
        }
        ResourceLinks::deleteAll(['resource_id' => $resourceId]);
        foreach ($desired as $values) {
            $link = new ResourceLinks();
            $link->setAttributes(array_merge(['resource_id' => $resourceId], $values), false);
            if (!(new ResourceMutationValidator())->validate($link)) {
                throw new BadRequestHttpException('Failed to save link: ' . json_encode($link->errors));
            }
            if (!$link->save(false)) {
                throw new BadRequestHttpException('Failed to save link: ' . json_encode($link->errors));
            }
        }
    }
}
