<?php

namespace app\services;

/** Applies validated folder orders after the other operations in one faculty save. */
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
        $plans = [];
        $foldersById = array_column($context['grouping']['folders'], null, 'folder_id');
        foreach ($operations as $operation) {
            if ($operation['op'] !== 'reorder_folder') {
                continue;
            }
            $folderId = isset($operation['folder']['client_key'])
                ? (int)$created[$operation['folder']['client_key']] : (int)$operation['folder']['id'];
            $this->folders->validateTargets($context, [$folderId]);
            $folder = $foldersById[$folderId];
            $order = array_map(function ($entry) use ($created) {
                $reference = $entry['item'];
                return isset($reference['client_key'])
                    ? ['kind' => 'new', 'id' => (int)$created[$reference['client_key']]]
                    : ['kind' => $reference['kind'], 'id' => (int)$reference['id']];
            }, $operation['order']);
            if (!$this->sameMembers($folder['items'], $order)) {
                throw new \DomainException('order_stale');
            }
            if ($folder['items'] !== $order) {
                $plans[] = ['folder_id' => $folderId, 'before' => $folder['items'], 'after' => $order];
            }
        }

        $changes = [];
        foreach ($plans as $plan) {
            foreach ($plan['after'] as $index => $item) {
                if ($this->placement->writePlacement($item, 'position_in_folder', $index, $context) !== null) {
                    $changes[] = $item;
                }
            }
        }
        if ($plans) {
            $this->events->record(
                $submissionId, null, $actor, 'faculty_reordered', null,
                ['folders' => $this->eventFolders($plans, 'before')],
                ['folders' => $this->eventFolders($plans, 'after')]
            );
        }
        return ['changed' => (bool)$plans, 'placement_changes' => $changes];
    }

    private function sameMembers(array $current, array $requested)
    {
        $currentKeys = array_map([$this, 'identity'], $current);
        $requestedKeys = array_map([$this, 'identity'], $requested);
        $expected = $currentKeys;
        sort($expected, SORT_STRING);
        sort($requestedKeys, SORT_STRING);
        return $expected === $requestedKeys;
    }

    private function identity(array $reference)
    {
        return $reference['kind'] . ':' . (int)$reference['id'];
    }

    private function eventFolders(array $plans, $side)
    {
        return array_map(function ($plan) use ($side) {
            return ['folder_id' => $plan['folder_id'], 'items' => $plan[$side]];
        }, $plans);
    }
}
