<?php

namespace app\services;

/** Applies validated folder and root orders after the other operations in one faculty save. */
class FacultyReorderOperations
{
    private $folders;
    private $placement;
    private $events;

    public function __construct($folders = null, $placement = null, $events = null)
    {
        $this->folders = $folders ?: new FacultyFolderOperations();
        $this->placement = $placement ?: new FacultySavePlacement();
        $this->events = $events ?: new WorkflowEventLog();
    }

    public function apply($submissionId, array $operations, array $created, array $context, array $actor)
    {
        $plans = ['folders' => [], 'root' => null];
        $foldersById = array_column($context['grouping']['folders'], null, 'folder_id');
        foreach ($operations as $operation) {
            if ($operation['op'] === 'reorder_folder') {
                $target = $this->resolve($operation['folder'], $created);
                $this->folders->validateTargets($context, [$target['id']]);
                $folder = $foldersById[$target['id']];
                $order = $this->resolveOrder($operation['order'], $created);
                if (!$this->sameMembers($folder['items'], $order)) {
                    throw new \DomainException('order_stale');
                }
                if ($folder['items'] !== $order) {
                    $plans['folders'][] = [
                        'folder_id' => $target['id'], 'before' => $folder['items'], 'after' => $order,
                    ];
                }
            } elseif ($operation['op'] === 'reorder_root') {
                $current = $this->placement->rootMembers(
                    $context['grouping']['root'], $context['grouping'], $context
                );
                $order = $this->resolveOrder($operation['order'], $created);
                if (!$this->sameMembers($current, $order)) {
                    throw new \DomainException('order_stale');
                }
                if ($current !== $order) {
                    $plans['root'] = ['before' => $current, 'after' => $order];
                }
            }
        }

        $changes = [];
        foreach ($plans['folders'] as $plan) {
            $this->writeOrder($plan['after'], 'position_in_folder', $context, $changes);
        }
        if ($plans['root'] !== null) {
            $this->writeOrder($plans['root']['after'], 'display_order', $context, $changes);
            $folderOrders = [];
            foreach ($plans['root']['after'] as $index => $member) {
                if ($member['kind'] === 'folder') {
                    $folderOrders[$member['id']] = $index;
                }
            }
            foreach ($context['grouping']['folders'] as $folder) {
                $this->writeOrder(
                    $folder['items'], 'display_order', $context, $changes, $folderOrders[$folder['folder_id']]
                );
            }
        }

        if ($plans['folders'] || $plans['root'] !== null) {
            $before = ['folders' => $this->eventFolders($plans['folders'], 'before')];
            $after = ['folders' => $this->eventFolders($plans['folders'], 'after')];
            if ($plans['root'] !== null) {
                $before['root'] = $plans['root']['before'];
                $after['root'] = $plans['root']['after'];
            }
            $this->events->record($submissionId, null, $actor, 'faculty_reordered', null, $before, $after);
        }
        return ['changed' => (bool)$plans['folders'] || $plans['root'] !== null, 'placement_changes' => $changes];
    }

    private function resolveOrder(array $order, array $created)
    {
        return array_map(function ($entry) use ($created) {
            $isItem = isset($entry['item']);
            return $this->resolve($entry[$isItem ? 'item' : 'folder'], $created, $isItem ? 'new' : 'folder');
        }, $order);
    }

    private function resolve(array $reference, array $created, $kind = 'folder')
    {
        return [
            'kind' => isset($reference['kind']) ? $reference['kind'] : $kind,
            'id' => isset($reference['client_key'])
                ? (int)$created[$reference['client_key']] : (int)$reference['id'],
        ];
    }

    private function sameMembers(array $current, array $requested)
    {
        $currentKeys = array_map([$this, 'identity'], $current);
        $requestedKeys = array_map([$this, 'identity'], $requested);
        sort($currentKeys, SORT_STRING);
        sort($requestedKeys, SORT_STRING);
        return $currentKeys === $requestedKeys;
    }

    private function identity(array $reference)
    {
        return $reference['kind'] . ':' . (int)$reference['id'];
    }

    private function writeOrder(array $order, $column, array &$context, array &$changes, $rank = null)
    {
        foreach ($order as $index => $member) {
            if ($this->placement->writePlacement($member, $column, $rank === null ? $index : $rank, $context) !== null
                && $member['kind'] !== 'folder') {
                $changes[] = $member;
            }
        }
    }

    private function eventFolders(array $plans, $side)
    {
        return array_map(function ($plan) use ($side) {
            return ['folder_id' => $plan['folder_id'], 'items' => $plan[$side]];
        }, $plans);
    }
}
