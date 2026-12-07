<?php

namespace app\services;

use Yii;
use app\models\CourseResources;
use yii\web\BadRequestHttpException;
use yii\web\ServerErrorHttpException;

/** Reorders electronic course resources and refreshes their attached snapshots. */
class CourseResourceOrderService
{
    private $db;
    private $destinationLocks;
    private $destinationLookup;
    private $registry;
    private $probe;

    public function __construct(
        $destinationLocks = null,
        $destinationLookup = null,
        $registry = null,
        $probe = null,
        $db = null
    ) {
        $this->db = $db ?: Yii::$app->db;
        $this->destinationLocks = $destinationLocks ?: new PublicationDestinationLock();
        $this->destinationLookup = $destinationLookup ?: new PublicationDestinationLookup($this->db);
        $this->probe = $probe ?: new NullPublicationDestinationProbe();
        $this->registry = $registry ?: new PublicationDestinationRegistry(
            $this->db,
            $this->destinationLocks,
            null,
            $this->probe
        );
    }

    /** Request ids are course_resource_id values, regardless of their offering. */
    public function reorderCourseResources(array $resources)
    {
        return $this->reorder($this->entries($resources, 'course_resource_id', false), false, null);
    }

    /** Request ids are resource_id values scoped to the supplied offering. */
    public function reorderOfferingResources($offeringId, array $resources)
    {
        return $this->reorder($this->entries($resources, 'resource_id', true), true, $offeringId);
    }

    private function entries(array $resources, $idField, $castOrder)
    {
        $entries = [];
        foreach ($resources as $resource) {
            if (!is_array($resource)) {
                continue;
            }
            $rawId = $resource[$idField] ?? null;
            $order = $resource['order'] ?? null;
            if (!$rawId || $order === null) {
                continue;
            }
            $id = PublicationDestinationLock::positiveId($rawId);
            if ($id !== null) {
                $entries[] = ['id' => $id, 'order' => $castOrder ? (int)$order : $order];
            }
        }
        return $entries;
    }

    private function reorder(array $entries, $byResource, $offeringId)
    {
        if (!$entries) {
            return ['success' => true];
        }

        $ids = array_values(array_unique(array_column($entries, 'id')));
        $attempt = 0;
        return Transactional::retrying(function () use (&$attempt, $entries, $ids, $byResource, $offeringId) {
            $attempt++;
            $this->probe->checkpoint('attempt_started', $attempt);
            $offeringIds = [$offeringId];
            if (!$byResource) {
                $discovered = $this->courseResources($ids, false, null, false);
                $offeringIds = array_map(function ($row) {
                    return (int)$row->offering_id;
                }, $discovered);
            }
            $offeringIds = PublicationDestinationLock::ids($offeringIds);
            $this->probe->checkpoint('discovered', $attempt);
            $this->destinationLocks->lock(['offering_ids' => $offeringIds]);

            $rows = $this->courseResources($ids, $byResource, $offeringId, true);
            foreach ($rows as $row) {
                if (!in_array((int)$row->offering_id, $offeringIds, true)) {
                    throw new ItemAssociationChanged('The course resource offering changed during reorder.');
                }
            }
            $byId = [];
            foreach ($rows as $row) {
                $byId[(int)($byResource ? $row->resource_id : $row->course_resource_id)] = $row;
            }
            $courseResourceIds = array_map(function ($row) {
                return (int)$row->course_resource_id;
            }, $rows);
            $destinationIds = $this->destinationLookup->forCourseResources($courseResourceIds);
            $this->probe->checkpoint('locked', $attempt);

            foreach ($entries as $entry) {
                if (!isset($byId[$entry['id']])) {
                    continue;
                }
                $row = $byId[$entry['id']];
                $row->order = $entry['order'];
                if (!$row->validate(['order']) || !$row->save(false)) {
                    $message = 'Failed to update order for course resource: ' . (int)$row->course_resource_id;
                    if ($byResource) {
                        throw new BadRequestHttpException(json_encode($row->errors));
                    }
                    throw new ServerErrorHttpException($message);
                }
            }

            $this->registry->refresh($destinationIds);
            $this->probe->checkpoint('before_commit', $attempt);
            return ['success' => true];
        });
    }

    private function courseResources(array $ids, $byResource, $offeringId, $locking)
    {
        $params = [];
        $column = $byResource ? 'resource_id' : 'course_resource_id';
        $slots = SqlInList::placeholders($ids, 'resource', $params);
        $where = '`' . $column . '` IN (' . $slots . ')';
        if ($byResource) {
            $where = 'offering_id = :offering_id AND ' . $where;
            $params[':offering_id'] = $offeringId;
        }
        return CourseResources::findBySql(
            'SELECT * FROM course_resources WHERE ' . $where
            . ' ORDER BY course_resource_id' . ($locking ? ' FOR UPDATE' : ''),
            $params
        )->all();
    }
}
