<?php

namespace app\services;

use Yii;
use app\models\CourseResources;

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
        $orders = [];
        foreach ($resources as $resource) {
            if (!is_array($resource)) {
                continue;
            }
            $rawId = $resource['course_resource_id'] ?? null;
            $order = $resource['order'] ?? null;
            if (!$rawId || $order === null) {
                continue;
            }
            $id = PublicationDestinationLock::positiveId($rawId);
            if ($id !== null) {
                $orders[$id] = $order;
            }
        }

        return $this->reorder($orders, false, null);
    }

    /** Request ids are resource_id values scoped to the supplied offering. */
    public function reorderOfferingResources($offeringId, array $resources)
    {
        $orders = [];
        foreach ($resources as $resource) {
            if (!is_array($resource) || !isset($resource['resource_id'], $resource['order'])) {
                continue;
            }
            $id = PublicationDestinationLock::positiveId($resource['resource_id']);
            if ($id !== null) {
                $orders[$id] = (int)$resource['order'];
            }
        }

        return $this->reorder($orders, true, $offeringId);
    }

    private function reorder(array $orders, $byResource, $offeringId)
    {
        if (!$orders) {
            return ['success' => true];
        }

        $attempt = 0;
        return Transactional::retrying(function () use (&$attempt, $orders, $byResource, $offeringId) {
            $attempt++;
            $this->probe->checkpoint('attempt_started', $attempt);
            $discovered = $this->courseResources($orders, $byResource, $offeringId, false);
            $offeringIds = [];
            foreach ($discovered as $row) {
                $offeringIds[] = (int)$row->offering_id;
            }
            if ($byResource) {
                $offeringIds[] = $offeringId;
            }
            $offeringIds = PublicationDestinationLock::ids($offeringIds);
            $this->probe->checkpoint('discovered', $attempt);
            $this->destinationLocks->lock(['offering_ids' => $offeringIds]);

            $rows = $this->courseResources($orders, $byResource, $offeringId, true);
            foreach ($rows as $row) {
                if (!in_array((int)$row->offering_id, $offeringIds, true)) {
                    throw new ItemAssociationChanged('The course resource offering changed during reorder.');
                }
            }
            $courseResourceIds = array_map(function ($row) {
                return (int)$row->course_resource_id;
            }, $rows);
            $destinationIds = $this->destinationLookup->forCourseResources($courseResourceIds);
            $this->probe->checkpoint('locked', $attempt);

            foreach ($rows as $row) {
                $id = (int)$row->course_resource_id;
                $lookupId = $byResource ? (int)$row->resource_id : $id;
                if (!array_key_exists($lookupId, $orders)) {
                    continue;
                }
                $row->order = $orders[$lookupId];
                if (!$row->validate(['order']) || !$row->save(false)) {
                    throw new \RuntimeException('Failed to update order for course resource: ' . $id);
                }
            }

            $this->registry->refresh($destinationIds);
            $this->probe->checkpoint('before_commit', $attempt);
            return ['success' => true];
        });
    }

    private function courseResources(array $orders, $byResource, $offeringId, $locking)
    {
        $params = [];
        $column = $byResource ? 'resource_id' : 'course_resource_id';
        $slots = SqlInList::placeholders(array_keys($orders), 'resource', $params);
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
