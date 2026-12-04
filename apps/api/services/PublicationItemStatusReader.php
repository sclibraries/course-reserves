<?php

namespace app\services;

use Yii;
use yii\db\Query;

/** Reads current ownership and attachment status for staff publication behaviour. */
class PublicationItemStatusReader
{
    public function forItem($kind, $itemId, $current = false)
    {
        $key = $kind . ':' . (int)$itemId;
        $statuses = $this->forItems([['kind' => $kind, 'id' => $itemId]], $current);
        return $statuses[$key] ?? null;
    }

    public function isAttached($kind, $itemId, &$status = null)
    {
        $status = $this->forItem($kind, $itemId, true);
        return ($status['mode'] ?? null) === 'attached';
    }

    public function forItems(array $items, $current = false)
    {
        if ($current) {
            self::requireTransaction();
        }

        $idsByKind = ['new' => [], 'reuse' => []];
        foreach ($items as $item) {
            $kind = $item['kind'] ?? null;
            $itemId = (int)($item['id'] ?? 0);
            if (isset($idsByKind[$kind]) && $itemId > 0) {
                $idsByKind[$kind][] = $itemId;
            }
        }
        foreach ($idsByKind as $kind => $ids) {
            $idsByKind[$kind] = array_values(array_unique($ids));
        }
        if (!$idsByKind['new'] && !$idsByKind['reuse']) {
            return [];
        }

        $itemCondition = ['or'];
        foreach (['new', 'reuse'] as $kind) {
            if ($idsByKind[$kind]) {
                $itemCondition[] = ['owner_item_kind' => $kind, 'owner_item_id' => $idsByKind[$kind]];
            }
        }
        $statuses = [];
        $owners = self::command((new Query())
            ->select([
                'owner_item_kind', 'owner_item_id', 'owner_live', 'retired_at',
                'course_resource_id', 'physical_reference_id',
            ])
            ->from('publication_destinations')
            ->where($itemCondition), $current)->queryAll();
        foreach ($owners as $row) {
            if ((int)$row['owner_live'] === 1 && self::hasCurrentPointer($row)) {
                $key = $row['owner_item_kind'] . ':' . (int)$row['owner_item_id'];
                $statuses[$key] = ['mode' => 'owned'];
            }
        }

        $attachmentCondition = ['or'];
        foreach (['new', 'reuse'] as $kind) {
            if ($idsByKind[$kind]) {
                $attachmentCondition[] = ['a.item_kind' => $kind, 'a.item_id' => $idsByKind[$kind]];
            }
        }
        $attachments = self::command((new Query())
            ->select([
                'item_kind' => 'a.item_kind', 'item_id' => 'a.item_id', 'live' => 'a.live',
                'destination_id' => 'd.id', 'attached_snapshot_json' => 'a.attached_snapshot_json',
                'owner_item_kind' => 'd.owner_item_kind', 'owner_item_id' => 'd.owner_item_id',
                'owner_live' => 'd.owner_live', 'retired_at' => 'd.retired_at',
                'course_resource_id' => 'd.course_resource_id', 'physical_reference_id' => 'd.physical_reference_id',
            ])
            ->from(['a' => 'publication_attachments'])
            ->innerJoin(['d' => 'publication_destinations'], 'd.id = a.destination_id')
            ->where($attachmentCondition), $current)->queryAll();
        foreach ($attachments as $row) {
            if ((int)$row['live'] !== 1 || !self::hasCurrentPointer($row)) {
                continue;
            }
            $key = $row['item_kind'] . ':' . (int)$row['item_id'];
            $owner = (int)$row['owner_live'] === 1 && $row['owner_item_kind'] !== null
                && $row['owner_item_id'] !== null
                ? ['kind' => $row['owner_item_kind'], 'id' => (int)$row['owner_item_id']]
                : null;
            $statuses[$key] = [
                'mode' => 'attached',
                'destination_id' => (int)$row['destination_id'],
                'owner_item' => $owner,
                'snapshot' => json_decode($row['attached_snapshot_json'], true),
            ];
        }
        return $statuses;
    }

    public static function hasCurrentPointer(array $row)
    {
        return $row['retired_at'] === null
            && ($row['course_resource_id'] !== null || $row['physical_reference_id'] !== null);
    }

    public static function command(Query $query, $current)
    {
        $command = $query->createCommand();
        if ($current) {
            $params = $command->params;
            $command->setSql($command->getSql() . ' FOR UPDATE');
            $command->bindValues($params);
        }
        return $command;
    }

    public static function requireTransaction()
    {
        $transaction = Yii::$app->db->getTransaction();
        if ($transaction === null || !$transaction->isActive) {
            throw new \LogicException('Current evidence reads require an active transaction.');
        }
    }
}
