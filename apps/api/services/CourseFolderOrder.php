<?php

namespace app\services;

use Yii;

/** Stores per-offering folder positions and builds the matching public folder list. */
class CourseFolderOrder
{
    public function forOffering($offeringId)
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT folder_id, `position` FROM course_folder_order '
            . 'WHERE offering_id = :offering_id ORDER BY folder_id',
            [':offering_id' => $offeringId]
        )->queryAll();

        $positions = [];
        foreach ($rows as $row) {
            $positions[(int)$row['folder_id']] = (int)$row['position'];
        }

        return $positions;
    }

    /** The caller owns the transaction and locks the offering before placing a folder. */
    public function place($offeringId, $folderId, $position)
    {
        $transaction = Yii::$app->db->getTransaction();
        if ($transaction === null || !$transaction->isActive) {
            throw new \LogicException('Course folder order must be placed inside the caller transaction.');
        }

        $positions = $this->readForUpdate($offeringId);
        if (!$positions) {
            $this->seedLegacyFolders($offeringId);
            $positions = $this->readForUpdate($offeringId);
        }

        $folderId = (int)$folderId;
        if (isset($positions[$folderId])) {
            return $positions[$folderId];
        }

        Yii::$app->db->createCommand()->insert('course_folder_order', [
            'offering_id' => $offeringId,
            'folder_id' => $folderId,
            'position' => $position,
        ])->execute();

        return (int)$position;
    }

    public function foldersForOffering($offeringId, array $resources)
    {
        $folders = [];
        $looseItems = [];
        foreach ($resources as $resource) {
            if (isset($resource['folder_id']) && $resource['folder_id'] !== ''
                && isset($resource['folder_name'])
            ) {
                $folderId = (int)$resource['folder_id'];
                $folders[$folderId] = [
                    'folder_id' => $folderId,
                    'name' => $resource['folder_name'],
                    'position' => null,
                ];
            } else {
                $looseItems[] = ['order' => $resource['order'] ?? null];
            }
        }

        if (!$folders) {
            return [];
        }

        $positions = $this->forOffering($offeringId);
        foreach ($folders as $folderId => &$folder) {
            if (isset($positions[$folderId])) {
                $folder['position'] = $positions[$folderId];
            }
        }
        unset($folder);

        $ordered = self::sortEntries(array_values($folders), $looseItems);
        $result = [];
        foreach ($ordered as $entry) {
            if ($entry['entry_type'] === 'folder') {
                unset($entry['entry_type']);
                $result[] = $entry;
            }
        }

        return $result;
    }

    public static function sortEntries(array $folders, array $looseItems)
    {
        foreach ($folders as &$folder) {
            $folder['entry_type'] = 'folder';
        }
        unset($folder);
        foreach ($looseItems as &$item) {
            $item['entry_type'] = 'item';
        }
        unset($item);

        $entries = array_merge($folders, $looseItems);
        usort($entries, [self::class, 'compareEntries']);

        return $entries;
    }

    private function readForUpdate($offeringId)
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT folder_id, `position` FROM course_folder_order '
            . 'WHERE offering_id = :offering_id ORDER BY folder_id FOR UPDATE',
            [':offering_id' => $offeringId]
        )->queryAll();

        $positions = [];
        foreach ($rows as $row) {
            $positions[(int)$row['folder_id']] = (int)$row['position'];
        }

        return $positions;
    }

    private function seedLegacyFolders($offeringId)
    {
        Yii::$app->db->createCommand(
            'INSERT INTO course_folder_order (offering_id, folder_id, position) '
            . 'SELECT :offering_id, live.folder_id, MIN(COALESCE(live.item_order, 999)) '
            . 'FROM ('
            . 'SELECT COALESCE(cr.folder_id, r.folder_id) AS folder_id, cr.`order` AS item_order '
            . 'FROM course_resources cr JOIN resources r ON r.resource_id = cr.resource_id '
            . 'JOIN folders f ON f.folder_id = COALESCE(cr.folder_id, r.folder_id) '
            . 'WHERE cr.offering_id = :electronic_offering_id '
            . 'UNION ALL '
            . 'SELECT pr.folder_id, pr.`order` AS item_order '
            . 'FROM physical_resource_references pr JOIN folders f ON f.folder_id = pr.folder_id '
            . 'WHERE pr.offering_id = :physical_offering_id'
            . ') live GROUP BY live.folder_id',
            [
                ':offering_id' => $offeringId,
                ':electronic_offering_id' => $offeringId,
                ':physical_offering_id' => $offeringId,
            ]
        )->execute();
    }

    private static function compareEntries($left, $right)
    {
        $leftPosition = self::entryPosition($left);
        $rightPosition = self::entryPosition($right);
        if ($leftPosition !== $rightPosition) {
            return $leftPosition < $rightPosition ? -1 : 1;
        }

        if ($left['entry_type'] !== $right['entry_type']) {
            return $left['entry_type'] === 'item' ? -1 : 1;
        }

        if ($left['entry_type'] === 'folder') {
            $byName = strcmp(
                mb_strtolower((string)$left['name'], 'UTF-8'),
                mb_strtolower((string)$right['name'], 'UTF-8')
            );
            if ($byName !== 0) {
                return $byName;
            }
            return (int)$left['folder_id'] <=> (int)$right['folder_id'];
        }

        return 0;
    }

    private static function entryPosition($entry)
    {
        if ($entry['entry_type'] === 'folder') {
            return $entry['position'] === null ? PHP_INT_MAX : (int)$entry['position'];
        }

        return !isset($entry['order']) ? 999 : (int)$entry['order'];
    }
}
