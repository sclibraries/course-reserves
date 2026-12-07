<?php

namespace app\services;

use yii\db\Expression;

/** Handles ownership, attachment and destination lifecycle transitions. */
class PublicationDestinationRegistryLifecycle extends PublicationDestinationRegistryStore
{
    public function release(array $item)
    {
        $key = $this->itemKey($item);
        return PublicationDestinationTransaction::run(function ($attempt) use ($key) {
            $owner = $key ? $this->ownerForItem($key) : null;
            $anchor = $owner ? ['destination_ids' => [$owner['id']]] : $this->itemAnchor($key);
            $this->lockFirst($attempt, $this->discoverCourse($owner), $anchor);
            $released = $key && $this->db->createCommand()->update('publication_destinations', [
                'owner_live' => null,
                'ownership_source' => 'released',
            ], ['owner_item_kind' => $key['kind'], 'owner_item_id' => $key['id'], 'owner_live' => 1])->execute() > 0;
            return $this->success(['released' => $released]);
        }, $this->probe);
    }

    public function retire($destinationId)
    {
        return PublicationDestinationTransaction::run(function ($attempt) use ($destinationId) {
            $course = $this->discoverCourse($this->destination($destinationId));
            $this->lockFirst($attempt, $course, ['destination_ids' => [$destinationId]]);
            $destination = $this->destination($destinationId, true);
            if (!$destination) {
                return $this->error('destination_missing');
            }
            if ($destination['retired_at'] !== null) {
                return $this->success(['destination' => $destination]);
            }
            return $this->success(['destination' => $this->retireRow($destination)]);
        }, $this->probe);
    }

    /** Retires destinations in one coordinated removal transaction and returns their live item keys. */
    public function retireMany(array $destinationIds)
    {
        $ids = PublicationDestinationLock::ids($destinationIds);
        if (!$ids) {
            return $this->success(['destination_ids' => [], 'items' => []]);
        }

        return PublicationDestinationTransaction::run(function ($attempt) use ($ids) {
            $params = [];
            $slots = SqlInList::placeholders($ids, 'id', $params);
            $offeringIds = $this->db->createCommand(
                'SELECT DISTINCT offering_id FROM publication_destinations WHERE id IN (' . $slots . ') '
                . 'AND offering_id IS NOT NULL ORDER BY offering_id',
                $params
            )->queryColumn();
            $this->probe->checkpoint('discovered', $attempt);
            $this->lock->lock(['offering_ids' => $offeringIds]);
            $this->probe->checkpoint('locked', $attempt);

            $rows = $this->db->createCommand(
                'SELECT * FROM publication_destinations WHERE id IN (' . $slots . ') '
                . 'ORDER BY id FOR UPDATE',
                $params
            )->queryAll();
            $retiredIds = [];
            $items = [];
            foreach ($rows as $destination) {
                if ($destination['retired_at'] !== null) {
                    continue;
                }
                $owner = $this->ownerKey($destination);
                if ($owner) {
                    $items[$owner['kind'] . ':' . $owner['id']] = $owner;
                }
                foreach ($this->liveAttachments($destination['id']) as $attachment) {
                    $key = ['kind' => $attachment['item_kind'], 'id' => (int)$attachment['item_id']];
                    $items[$key['kind'] . ':' . $key['id']] = $key;
                }
                $retiredIds[] = (int)$destination['id'];
                $this->retireRow($destination);
            }

            return $this->success([
                'destination_ids' => $retiredIds,
                'items' => array_values($items),
            ]);
        }, $this->probe);
    }

    private function retireRow(array $destination)
    {
        $values = [
            'course_resource_id' => null,
            'physical_reference_id' => null,
            'owner_live' => null,
            'retired_at' => new Expression('CURRENT_TIMESTAMP'),
        ];
        if ($destination['owner_item_kind'] !== null && $destination['owner_item_id'] !== null) {
            $values['ownership_source'] = 'released';
        }
        $this->db->createCommand()->update('publication_destinations', $values, [
            'id' => (int)$destination['id'],
        ])->execute();
        $this->detachWhere(['destination_id' => (int)$destination['id']]);
        return $this->destination($destination['id']);
    }

    public function detach(array $item)
    {
        $key = $this->itemKey($item);
        return PublicationDestinationTransaction::run(function ($attempt) use ($key) {
            $attachment = $key ? $this->attachmentForItem($key) : null;
            $destination = $attachment ? $this->destination($attachment['destination_id']) : null;
            $anchor = $attachment ? ['destination_ids' => [$attachment['destination_id']]] : $this->itemAnchor($key);
            $this->lockFirst($attempt, $this->discoverCourse($destination), $anchor);
            $detached = $key && $this->detachWhere(['item_kind' => $key['kind'], 'item_id' => $key['id']]) > 0;
            return $this->success(['detached' => $detached]);
        }, $this->probe);
    }

    public function follow($destinationId, array $newPointer)
    {
        $pointer = $this->pointerKey($newPointer);
        return PublicationDestinationTransaction::run(function ($attempt) use ($destinationId, $pointer) {
            $course = $this->discoverCourse($this->destination($destinationId), $pointer);
            $this->lockFirst($attempt, $course, ['destination_ids' => [$destinationId]]);
            $destination = $this->destination($destinationId, true);
            $entry = $pointer ? $this->loadPointer($pointer) : null;
            if (!$destination || !$entry) {
                return $this->error('destination_missing');
            }
            if ($this->isRetired($destination)) {
                return $this->error('destination_retired');
            }
            $attachments = $this->liveAttachments($destination['id']);
            $error = $this->followError($destination, $entry, $attachments);
            if ($error !== null) {
                return $this->error($error);
            }
            if ($this->samePointer($destination, $pointer)) {
                return $this->success(['destination' => $destination]);
            }
            $conflict = $this->destinationForPointer($pointer, true);
            if ($conflict && (int)$conflict['id'] !== (int)$destination['id']) {
                return $this->error('destination_occupied');
            }

            $this->probe->checkpoint('before_insert', $attempt, ['table' => 'publication_destinations']);
            $this->db->createCommand()->update('publication_destinations', [
                'destination_kind' => $pointer['kind'],
                'course_resource_id' => $pointer['kind'] === 'electronic' ? $pointer['id'] : null,
                'physical_reference_id' => $pointer['kind'] === 'physical' ? $pointer['id'] : null,
                'offering_id' => $entry['row']['offering_id'],
            ], ['id' => $destination['id']])->execute();
            if ($attachments) {
                $this->db->createCommand()->update('publication_attachments', [
                    'attached_snapshot_json' => $this->snapshotJson($entry['snapshot']),
                ], ['destination_id' => $destination['id'], 'live' => 1])->execute();
            }
            return $this->success(['destination' => $this->destination($destination['id'])]);
        }, $this->probe);
    }

    /** Refreshes live attachment snapshots without changing publication state or attachment history. */
    public function refresh(array $destinationIds)
    {
        PublicationItemStatusReader::requireTransaction();
        $ids = PublicationDestinationLock::ids($destinationIds);
        return PublicationDestinationTransaction::run(function () use ($ids) {
            $updated = 0;
            foreach ($ids as $id) {
                $destination = $this->destination($id, true);
                if (!$destination || !PublicationItemStatusReader::hasCurrentPointer($destination)) {
                    continue;
                }
                $pointer = $this->pointerKey($destination);
                $entry = $pointer ? $this->loadPointer($pointer) : null;
                if ($entry === null) {
                    continue;
                }

                $snapshot = $this->snapshotJson($entry['snapshot']);
                foreach ($this->liveAttachments($id) as $attachment) {
                    if ($attachment['attached_snapshot_json'] === $snapshot) {
                        continue;
                    }
                    $updated += $this->db->createCommand()->update('publication_attachments', [
                        'attached_snapshot_json' => $snapshot,
                    ], ['id' => (int)$attachment['id']])->execute();
                }
            }
            return $updated;
        }, $this->probe);
    }

    /** Checks all item offerings first, then physical identity for the live owner. */
    private function followError(array $destination, array $entry, array $attachments)
    {
        $offering = $entry['row']['offering_id'];
        if (empty($destination['offering_id']) || empty($offering) || (int)$destination['offering_id'] !== (int)$offering) {
            return 'offering_mismatch';
        }
        $keys = array_map(function ($attachment) {
            return ['kind' => $attachment['item_kind'], 'id' => (int)$attachment['item_id']];
        }, $attachments);
        $ownerKey = $this->ownerKey($destination);
        $items = $this->loadItems($ownerKey ? array_merge($keys, [$ownerKey]) : $keys);
        foreach ($items as $item) {
            $error = $this->offeringError($item['row'], $offering, $destination['offering_id']);
            if ($error !== null) {
                return $error;
            }
        }
        $ownerItems = $ownerKey ? array_filter($items, function ($item) use ($ownerKey) {
            return $item['kind'] === $ownerKey['kind'] && $item['id'] === $ownerKey['id'];
        }) : [];
        $error = $this->physicalError($ownerItems, $entry);
        if ($error !== null) {
            return $error;
        }
        foreach ($keys as $key) {
            if ($this->ownerForItem($key, true)) {
                return 'item_already_owns';
            }
        }
        return $ownerKey && $this->attachmentForItem($ownerKey, true) ? 'item_already_attached' : null;
    }

    private function detachWhere(array $condition)
    {
        return $this->db->createCommand()->update('publication_attachments', [
            'live' => null,
            'detached_at' => new Expression('CURRENT_TIMESTAMP'),
        ], $condition + ['live' => 1])->execute();
    }
}
