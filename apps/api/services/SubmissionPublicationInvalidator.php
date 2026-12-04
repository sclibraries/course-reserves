<?php

namespace app\services;

use Yii;

/** Finds items affected by shared flow and access-path mapping writes and invalidates them under lock. */
class SubmissionPublicationInvalidator
{
    private $publication;
    private $itemLock;

    public function __construct($items = null, $publication = null)
    {
        $items = $items ?: new ItemClaimRepository();
        $this->publication = $publication ?: Yii::$container->get(SubmissionPublicationStateService::class);
        $this->itemLock = new ItemWriteLock($items);
    }

    public function materialTypes(array $materialTypeIds)
    {
        $ids = array_values(array_unique(array_map('intval', $materialTypeIds)));
        if (!$ids) {
            return;
        }
        $params = [];
        $newHolders = $this->inList($ids, 'new_type_', $params);
        $reuseHolders = $this->inList($ids, 'reuse_type_', $params);
        $newSourceId = SourceResourceId::sqlValue('item.source_resource_id');
        $newType = EffectiveMaterialType::sql('item', 'source');
        $reuseType = EffectiveMaterialType::sql('item', 'source');
        $rows = Yii::$app->db->createCommand(
            'SELECT "new" AS kind, item.id, item.submission_id FROM submission_new_resources item '
            . 'LEFT JOIN resources source ON source.resource_id = ' . $newSourceId . ' '
            . 'WHERE ' . $newType . ' IN (' . $newHolders . ') UNION ALL '
            . 'SELECT "reuse" AS kind, item.id, item.submission_id FROM submission_reuse_resources item '
            . 'LEFT JOIN resources source ON source.resource_id = item.source_resource_id '
            . 'WHERE ' . $reuseType . ' IN (' . $reuseHolders . ') ORDER BY kind, id',
            $params
        )->queryAll();
        $this->invalidateRows($rows);
    }

    public function accessPaths(array $accessPaths)
    {
        $paths = array_values(array_unique(array_filter($accessPaths, 'is_string')));
        if (!$paths) {
            return;
        }
        $params = [];
        $newHolders = $this->inList($paths, 'new_path_', $params);
        $reuseHolders = $this->inList($paths, 'reuse_path_', $params);
        $rows = Yii::$app->db->createCommand(
            'SELECT "new" AS kind, id, submission_id FROM submission_new_resources '
            . 'WHERE access_path IN (' . $newHolders . ') UNION ALL '
            . 'SELECT "reuse" AS kind, id, submission_id FROM submission_reuse_resources '
            . 'WHERE access_path IN (' . $reuseHolders . ') ORDER BY kind, id',
            $params
        )->queryAll();
        $this->invalidateRows($rows);
    }

    public function unpinnedFlowItems($flowId)
    {
        $newType = EffectiveMaterialType::sql('item', 'source');
        $reuseType = EffectiveMaterialType::sql('item', 'source');
        $newSourceId = SourceResourceId::sqlValue('item.source_resource_id');
        $rows = Yii::$app->db->createCommand(
            'SELECT "new" AS kind, item.id, item.submission_id FROM submission_new_resources item '
            . 'LEFT JOIN resources source ON source.resource_id = ' . $newSourceId . ' '
            . 'INNER JOIN material_type_flows mapping ON mapping.material_type_id = ' . $newType . ' '
            . 'WHERE mapping.flow_id = :flow_id AND NOT EXISTS (SELECT 1 FROM item_flow_runs run '
            . 'WHERE run.item_kind = "new" AND run.item_id = item.id) UNION ALL '
            . 'SELECT "reuse" AS kind, item.id, item.submission_id FROM submission_reuse_resources item '
            . 'LEFT JOIN resources source ON source.resource_id = item.source_resource_id '
            . 'INNER JOIN material_type_flows mapping ON mapping.material_type_id = ' . $reuseType . ' '
            . 'WHERE mapping.flow_id = :flow_id AND NOT EXISTS (SELECT 1 FROM item_flow_runs run '
            . 'WHERE run.item_kind = "reuse" AND run.item_id = item.id) ORDER BY kind, id',
            [':flow_id' => (int)$flowId]
        )->queryAll();
        $this->invalidateRows($rows);
    }

    public function sourceResource($resourceId, $publishingItem = null, array $excludedItems = [])
    {
        $resourceId = SourceResourceId::canonical($resourceId);
        if ($resourceId === null) {
            return;
        }
        Transactional::run(function () use ($resourceId, $publishingItem, $excludedItems) {
            $rows = Yii::$app->db->createCommand(
                'SELECT "new" AS kind, item.id, item.submission_id FROM submission_new_resources item '
                . 'WHERE item.source_resource_id = :new_id '
                . 'AND BINARY item.source_resource_id = BINARY :new_id_exact UNION ALL '
                . 'SELECT "reuse" AS kind, id, submission_id FROM submission_reuse_resources '
                . 'WHERE source_resource_id = :reuse_id ORDER BY kind, id',
                [
                    ':new_id' => (string)$resourceId,
                    ':new_id_exact' => (string)$resourceId,
                    ':reuse_id' => (int)$resourceId,
                ]
            )->queryAll();
            $this->invalidateRows($rows, true, $publishingItem, $excludedItems);
        });
    }

    private function invalidateRows(array $rows, $draft = false, $publishingItem = null, array $excludedItems = [])
    {
        $excluded = [];
        foreach ($excludedItems as $item) {
            if (in_array($item['kind'] ?? null, ['new', 'reuse'], true) && (int)($item['id'] ?? 0) > 0) {
                $excluded[$item['kind'] . ':' . (int)$item['id']] = true;
            }
        }
        foreach ($rows as $row) {
            if ($draft && is_array($publishingItem)
                && ($publishingItem['kind'] ?? null) === $row['kind']
                && (int)($publishingItem['id'] ?? 0) === (int)$row['id']) {
                continue;
            }
            if (isset($excluded[$row['kind'] . ':' . (int)$row['id']])) {
                continue;
            }
            $locked = $this->itemLock->lock($row['kind'], $row['id']);
            if ($locked['missing'] !== null) {
                continue;
            }
            $submissionId = $locked['submission_id'];
            if ($draft) {
                $this->publication->invalidateDraft($row['kind'], $row['id'], $submissionId);
            } else {
                $this->publication->invalidateContext($row['kind'], $row['id'], $submissionId);
            }
        }
    }

    private function inList(array $values, $prefix, array &$params)
    {
        $placeholders = [];
        foreach ($values as $index => $value) {
            $placeholder = ':' . $prefix . $index;
            $placeholders[] = $placeholder;
            $params[$placeholder] = $value;
        }
        return implode(', ', $placeholders);
    }
}
