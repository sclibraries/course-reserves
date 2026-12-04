<?php

namespace app\services;

use Yii;
use app\models\CourseResources;
use app\models\Courses;
use yii\web\NotFoundHttpException;
use yii\web\ServerErrorHttpException;

/** Coordinates staff unlink and course deletion with publication destinations. */
class CourseResourceRemovalService
{
    private $registry;
    private $reset;
    private $locks;
    private $probe;

    public function __construct($registry = null, $reset = null, $locks = null, $probe = null)
    {
        $this->registry = $registry ?: new PublicationDestinationRegistry();
        $this->reset = $reset ?: new PublicationRemovalReset();
        $this->locks = $locks ?: new PublicationDestinationLock();
        $this->probe = $probe ?: new NullPublicationDestinationProbe();
    }

    public function unlink($courseResourceId, array $actor)
    {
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
            $items = $this->retire($destinationIds);
            $this->reset->reset($items, $actor);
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
        return Transactional::retrying(function () use ($courseId) {
            $offeringIds = Yii::$app->db->createCommand(
                'SELECT offering_id FROM course_offerings WHERE course_id = :id ORDER BY offering_id',
                [':id' => (int)$courseId]
            )->queryColumn();
            $this->locks->lock(['offering_ids' => $offeringIds]);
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
            $destinationIds = $this->destinationsForOfferings($currentOfferingIds);
            if ($destinationIds && $this->hasLivePublication($destinationIds)) {
                return false;
            }
            $this->reset->reset($this->retire($destinationIds), $this->staffActor());
            if (!$course->delete()) {
                throw new ServerErrorHttpException('Failed to delete course.');
            }
            return true;
        });
    }

    private function destinationsForOfferings(array $offeringIds)
    {
        if (!$offeringIds) {
            return [];
        }
        list($slots, $params) = $this->inList($offeringIds, 'offering');
        return Yii::$app->db->createCommand(
            'SELECT id FROM publication_destinations WHERE offering_id IN (' . $slots . ') ORDER BY id FOR UPDATE',
            $params
        )->queryColumn();
    }

    private function lockEntryChildren(array $offeringIds)
    {
        if (!$offeringIds) {
            return;
        }
        list($slots, $params) = $this->inList($offeringIds, 'offering');
        foreach (['course_resources' => 'course_resource_id', 'physical_resource_references' => 'reference_id'] as $table => $key) {
            Yii::$app->db->createCommand(
                'SELECT `' . $key . '` FROM `' . $table . '` WHERE offering_id IN (' . $slots . ') '
                . 'ORDER BY `' . $key . '` FOR UPDATE',
                $params
            )->queryColumn();
        }
    }

    private function hasLivePublication(array $destinationIds)
    {
        list($slots, $params) = $this->inList($destinationIds, 'destination');
        $owner = Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM publication_destinations WHERE id IN (' . $slots . ') AND owner_live = 1',
            $params
        )->queryScalar();
        if ((int)$owner > 0) {
            return true;
        }
        $attachments = Yii::$app->db->createCommand(
            'SELECT id FROM publication_attachments WHERE destination_id IN (' . $slots . ') AND live = 1 '
            . 'ORDER BY id FOR UPDATE',
            $params
        )->queryColumn();
        return (bool)$attachments;
    }

    private function retire(array $destinationIds)
    {
        $result = $this->registry->retireMany($destinationIds);
        if (($result['status'] ?? null) !== 200) {
            throw new \RuntimeException('Could not retire publication destinations.');
        }
        return $result['body']['items'];
    }

    private function staffActor()
    {
        $identity = Yii::$app->user->identity;
        return [
            'username' => (string)($identity->username ?? $identity->id ?? ''),
            'role' => (string)($identity->role ?? 'staff'),
        ];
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

    private function inList(array $values, $prefix)
    {
        $slots = [];
        $params = [];
        foreach (array_values($values) as $index => $value) {
            $slot = ':' . $prefix . $index;
            $slots[] = $slot;
            $params[$slot] = (int)$value;
        }
        return [implode(', ', $slots), $params];
    }
}
