<?php

namespace app\services;

use Yii;

/** Finds items affected by shared flow and access-path mapping writes and invalidates them under lock. */
class SubmissionPublicationInvalidator
{
    private $publication;
    private $itemLock;
    private $candidateRows;

    public function __construct($items = null, $publication = null)
    {
        $items = $items ?: new ItemClaimRepository();
        $this->publication = $publication ?: Yii::$container->get(SubmissionPublicationStateService::class);
        $this->itemLock = new ItemWriteLock($items);
        $this->candidateRows = new SubmissionPublicationCandidateRows();
    }

    public function materialTypes(array $materialTypeIds)
    {
        $ids = array_values(array_unique(array_map('intval', $materialTypeIds)));
        if (!$ids) {
            return;
        }
        $rows = $this->candidateRows->materialTypes($ids);
        $this->invalidateRows($rows, false, null, [], true);
    }

    public function accessPaths(array $accessPaths)
    {
        $paths = array_values(array_unique(array_filter($accessPaths, 'is_string')));
        if (!$paths) {
            return;
        }
        $rows = $this->candidateRows->accessPaths($paths);
        $this->invalidateRows($rows, false, null, [], true);
    }

    public function unpinnedFlowItems($flowId)
    {
        $rows = $this->candidateRows->unpinnedFlowItems($flowId);
        $this->invalidateRows($rows, false, null, [], true);
    }

    public function sourceResource($resourceId, $publishingItem = null, array $excludedItems = [])
    {
        $resourceId = SourceResourceId::canonical($resourceId);
        if ($resourceId === null) {
            return;
        }
        Transactional::run(function () use ($resourceId, $publishingItem, $excludedItems) {
            $rows = $this->currentSourceResourceRows($resourceId);
            $this->invalidateRows($rows, true, $publishingItem, $excludedItems, true);
        });
    }

    public function sourceResourceCurrent($resourceId, array $excludedItems = [], $publishingItem = null)
    {
        $resourceId = SourceResourceId::canonical($resourceId);
        if ($resourceId === null) {
            return;
        }
        Transactional::run(function () use ($resourceId, $excludedItems, $publishingItem) {
            // These rows identify movements to retry; only the locking read below selects writes.
            $discoveredRows = $this->sourceResourceRows($resourceId);
            $excluded = $this->excludedItemKeys(true, $publishingItem, $excludedItems);
            $prelockedRows = [];
            foreach ($discoveredRows as $row) {
                $key = $row['kind'] . ':' . (int)$row['id'];
                if (isset($excluded[$key])) {
                    continue;
                }
                $locked = $this->itemLock->lock($row['kind'], $row['id']);
                if ($locked['missing'] === null) {
                    $prelockedRows[$key] = $locked;
                }
            }

            $rows = $this->currentSourceResourceRows($resourceId);
            $this->invalidateRows($rows, true, $publishingItem, $excludedItems, true, $prelockedRows);
        });
    }

    private function sourceResourceRows($resourceId)
    {
        return Yii::$app->db->createCommand(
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
    }

    private function currentSourceResourceRows($resourceId)
    {
        $newRows = Yii::$app->db->createCommand(
            'SELECT item.id, item.submission_id FROM faculty_submissions s STRAIGHT_JOIN '
            . 'submission_new_resources item ON item.submission_id = s.submission_id '
            . 'WHERE item.source_resource_id = :new_id '
            . 'AND BINARY item.source_resource_id = BINARY :new_id_exact '
            . 'ORDER BY s.submission_id, item.id FOR UPDATE',
            [':new_id' => (string)$resourceId, ':new_id_exact' => (string)$resourceId]
        )->queryAll();
        $reuseRows = Yii::$app->db->createCommand(
            'SELECT item.id, item.submission_id FROM faculty_submissions s STRAIGHT_JOIN '
            . 'submission_reuse_resources item ON item.submission_id = s.submission_id '
            . 'WHERE item.source_resource_id = :reuse_id '
            . 'ORDER BY s.submission_id, item.id FOR UPDATE',
            [':reuse_id' => (int)$resourceId]
        )->queryAll();
        $rows = [];
        foreach (['new' => $newRows, 'reuse' => $reuseRows] as $kind => $items) {
            foreach ($items as $row) {
                $rows[] = [
                    'kind' => $kind, 'id' => (int)$row['id'],
                    'submission_id' => (int)$row['submission_id'],
                ];
            }
        }
        return $rows;
    }

    private function excludedItemKeys($draft, $publishingItem, array $excludedItems)
    {
        $excluded = [];
        foreach ($excludedItems as $item) {
            if (in_array($item['kind'] ?? null, ['new', 'reuse'], true) && (int)($item['id'] ?? 0) > 0) {
                $excluded[$item['kind'] . ':' . (int)$item['id']] = true;
            }
        }
        if ($draft && is_array($publishingItem)
            && in_array($publishingItem['kind'] ?? null, ['new', 'reuse'], true)
            && (int)($publishingItem['id'] ?? 0) > 0
        ) {
            $excluded[$publishingItem['kind'] . ':' . (int)$publishingItem['id']] = true;
        }
        return $excluded;
    }

    private function invalidateRows(
        array $rows,
        $draft = false,
        $publishingItem = null,
        array $excludedItems = [],
        $currentRows = false,
        array $prelockedRows = []
    )
    {
        $excluded = $this->excludedItemKeys($draft, $publishingItem, $excludedItems);
        foreach ($rows as $row) {
            $key = $row['kind'] . ':' . (int)$row['id'];
            if (isset($excluded[$key])) {
                continue;
            }
            $locked = $prelockedRows[$key] ?? ($currentRows
                ? $this->itemLock->lockDiscovered($row['kind'], $row['id'], $row['submission_id'])
                : $this->itemLock->lock($row['kind'], $row['id']));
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

}
