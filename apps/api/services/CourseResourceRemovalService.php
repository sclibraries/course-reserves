<?php

namespace app\services;

use Yii;
use app\models\CourseResources;
use app\models\Courses;
use app\models\Resources;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\ServerErrorHttpException;

/** Coordinates staff resource unlink, resource deletion and course deletion with publication destinations. */
class CourseResourceRemovalService
{
    private $registry;
    private $reset;
    private $locks;
    private $probe;
    private $coordinator;

    public function __construct($registry = null, $reset = null, $locks = null, $probe = null)
    {
        $this->registry = $registry ?: new PublicationDestinationRegistry();
        $this->reset = $reset ?: new PublicationRemovalReset();
        $this->locks = $locks ?: new PublicationDestinationLock();
        $this->probe = $probe ?: new NullPublicationDestinationProbe();
        $this->coordinator = new PublicationRemovalCoordinator($this->registry, $this->reset);
    }

    public function unlink($courseResourceId, array $actor)
    {
        $courseResourceId = $this->positiveId($courseResourceId);
        $attempt = 0;
        return Transactional::retrying(function () use ($courseResourceId, $actor, &$attempt) {
            $attempt++;
            $this->probe->checkpoint('attempt_started', $attempt);
            $offeringId = Yii::$app->db->createCommand(
                'SELECT offering_id FROM course_resources WHERE course_resource_id = :id',
                [':id' => (int)$courseResourceId]
            )->queryScalar();
            if ($offeringId === false) {
                throw new NotFoundHttpException('Link not found.');
            }
            $this->probe->checkpoint('discovered', $attempt);
            $this->locks->lock(['offering_ids' => [(int)$offeringId]]);
            $this->probe->checkpoint('locked', $attempt);
            $link = CourseResources::findBySql(
                'SELECT * FROM course_resources WHERE course_resource_id = :id FOR UPDATE',
                [':id' => (int)$courseResourceId]
            )->one();
            if (!$link) {
                throw new NotFoundHttpException('Link not found.');
            }
            if ((int)$link->offering_id !== (int)$offeringId) {
                throw new ItemAssociationChanged('The course resource moved during removal.');
            }

            $destinationIds = Yii::$app->db->createCommand(
                'SELECT id FROM publication_destinations WHERE course_resource_id = :id ORDER BY id FOR UPDATE',
                [':id' => (int)$courseResourceId]
            )->queryColumn();
            $this->coordinator->retireAndReset(
                $destinationIds, $actor, 'Could not retire publication destinations.'
            );
            if (!$link->delete()) {
                throw new ServerErrorHttpException('Failed to unlink resource from course.');
            }
            return [
                'success' => true,
                'message' => 'Resource unlinked from course successfully.',
            ];
        });
    }

    public function deleteCourse($courseId)
    {
        $attempt = 0;
        return Transactional::retrying(function () use ($courseId, &$attempt) {
            $attempt++;
            $this->probe->checkpoint('attempt_started', $attempt);
            $offeringIds = Yii::$app->db->createCommand(
                'SELECT offering_id FROM course_offerings WHERE course_id = :id ORDER BY offering_id',
                [':id' => (int)$courseId]
            )->queryColumn();
            $this->probe->checkpoint('discovered', $attempt);
            $this->locks->lock(['offering_ids' => $offeringIds]);
            $this->probe->checkpoint('locked', $attempt);
            $course = Courses::findBySql(
                'SELECT * FROM courses WHERE course_id = :id FOR UPDATE', [':id' => (int)$courseId]
            )->one();
            if (!$course) {
                throw new NotFoundHttpException('Course not found.');
            }

            $currentOfferingIds = Yii::$app->db->createCommand(
                'SELECT offering_id FROM course_offerings WHERE course_id = :id ORDER BY offering_id FOR UPDATE',
                [':id' => (int)$courseId]
            )->queryColumn();
            $this->requireDiscovered($currentOfferingIds, $offeringIds);
            $this->lockEntryChildren($currentOfferingIds);
            $destinations = $this->destinationsForOfferings($currentOfferingIds);
            if ($destinations && $this->hasLivePublication($destinations)) {
                return false;
            }
            $this->coordinator->retireMany(
                $this->destinationIds($destinations), 'Could not retire course destinations.'
            );
            if (!$course->delete()) {
                throw new ServerErrorHttpException('Failed to delete course.');
            }
            return true;
        });
    }

    public function deleteResource($id, array $actor)
    {
        return Transactional::retrying(function () use ($id, $actor) {
            $offeringIds = Yii::$app->db->createCommand(
                'SELECT offering_id FROM course_resources WHERE resource_id = :id ORDER BY offering_id',
                [':id' => (int)$id]
            )->queryColumn();
            $this->locks->lock(['offering_ids' => $offeringIds]);
            if (!$this->lockResource($id)) {
                throw new NotFoundHttpException('Resource not found');
            }
            $resource = Resources::findOne($id);
            if (!$resource) {
                throw new NotFoundHttpException('Resource not found');
            }
            $courseResources = Yii::$app->db->createCommand(
                'SELECT course_resource_id, offering_id FROM course_resources WHERE resource_id = :id '
                . 'ORDER BY offering_id, course_resource_id FOR UPDATE',
                [':id' => (int)$id]
            )->queryAll();
            $knownOfferings = array_map('intval', $offeringIds);
            $courseResourceIds = [];
            foreach ($courseResources as $courseResource) {
                if (!in_array((int)$courseResource['offering_id'], $knownOfferings, true)) {
                    throw new ItemAssociationChanged('The resource offerings changed during removal.');
                }
                $courseResourceIds[] = (int)$courseResource['course_resource_id'];
            }
            $destinationIds = [];
            if ($courseResourceIds) {
                $params = [];
                $slots = SqlInList::placeholders($courseResourceIds, 'course_resource', $params);
                $destinationIds = Yii::$app->db->createCommand(
                    'SELECT id FROM publication_destinations WHERE course_resource_id IN (' . $slots . ') '
                    . 'ORDER BY id FOR UPDATE',
                    $params
                )->queryColumn();
            }
            $items = $this->coordinator->retireAndReset(
                $destinationIds, $actor, 'Could not retire resource publication destinations.'
            );
            $resource->sourceInvalidationUsesCurrentRows = true;
            $resource->skipSourceInvalidationItems = $items;
            if (!$resource->delete()) {
                throw new BadRequestHttpException('Failed to delete resource.');
            }
            return true;
        });
    }

    private function destinationsForOfferings(array $offeringIds)
    {
        if (!$offeringIds) {
            return [];
        }
        $params = [];
        $slots = SqlInList::placeholders($offeringIds, 'offering', $params);
        return Yii::$app->db->createCommand(
            'SELECT id, owner_live FROM publication_destinations WHERE offering_id IN (' . $slots . ') '
            . 'ORDER BY id FOR UPDATE',
            $params
        )->queryAll();
    }

    private function lockEntryChildren(array $offeringIds)
    {
        if (!$offeringIds) {
            return;
        }
        $params = [];
        $slots = SqlInList::placeholders($offeringIds, 'offering', $params);
        $tables = [
            'course_resources' => 'course_resource_id',
            'physical_resource_references' => 'reference_id',
        ];
        foreach ($tables as $table => $key) {
            Yii::$app->db->createCommand(
                'SELECT `' . $key . '` FROM `' . $table . '` WHERE offering_id IN (' . $slots . ') '
                . 'ORDER BY `' . $key . '` FOR UPDATE',
                $params
            )->queryColumn();
        }
    }

    private function hasLivePublication(array $destinations)
    {
        $destinationIds = $this->destinationIds($destinations);
        foreach ($destinations as $destination) {
            if ((int)$destination['owner_live'] === 1) {
                return true;
            }
        }
        $params = [];
        $slots = SqlInList::placeholders($destinationIds, 'destination', $params);
        $attachments = Yii::$app->db->createCommand(
            'SELECT id FROM publication_attachments WHERE destination_id IN (' . $slots . ') AND live = 1 '
            . 'ORDER BY id FOR UPDATE',
            $params
        )->queryColumn();
        return (bool)$attachments;
    }

    private function destinationIds(array $destinations)
    {
        $ids = [];
        foreach ($destinations as $destination) {
            $ids[] = (int)$destination['id'];
        }
        return $ids;
    }

    private function requireDiscovered(array $current, array $discovered)
    {
        $known = array_map('intval', $discovered);
        foreach ($current as $id) {
            if (!in_array((int)$id, $known, true)) {
                throw new ItemAssociationChanged('The course offerings changed during removal.');
            }
        }
    }

    private function lockResource($resourceId)
    {
        return Yii::$app->db->createCommand(
            'SELECT resource_id FROM resources WHERE resource_id = :id FOR UPDATE',
            [':id' => (int)$resourceId]
        )->queryScalar();
    }

    private function positiveId($value)
    {
        if ((!is_int($value) && !is_string($value))
            || (is_string($value) && !preg_match('/^[0-9]+$/', $value))) {
            throw new NotFoundHttpException('Link not found.');
        }
        $normalized = is_string($value) ? ltrim($value, '0') : $value;
        $id = filter_var($normalized, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new NotFoundHttpException('Link not found.');
        }
        return (int)$id;
    }
}
