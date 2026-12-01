<?php

namespace app\services;

/** Refuses implicit container changes to items that cannot be moved. */
class FacultyMembershipCheck
{
    private $contexts;
    private $conflicts;

    public function __construct($contexts = null, $conflicts = null)
    {
        $this->contexts = $contexts ?: new FacultySaveContext();
        $this->conflicts = $conflicts ?: new FacultyItemLockConflict();
    }

    public function snapshot(array $context, $now)
    {
        $containers = $context['grouping']['containers'];
        $folders = array_column($context['grouping']['folders'], null, 'folder_id');
        $predicate = new FacultyItemLockPredicate($now);
        $snapshot = ['new' => [], 'reuse' => []];

        foreach ($context['items'] as $kind => $items) {
            foreach (array_keys($items) as $id) {
                $id = (int)$id;
                if (!array_key_exists($id, $containers[$kind])) {
                    throw new \LogicException('Faculty save context is missing item membership.');
                }
                $this->conflicts->requireEvidence($context, $kind, $id);
                $attributes = $context['item_attributes'][$kind][$id];
                $evidence = $context['evidence'][$kind][$id];
                $container = $containers[$kind][$id];
                $ambiguous = $container !== null && $folders[$container]['ambiguous'];
                $lock = $predicate->evaluate($context['submission'], $kind, $attributes, $evidence, $ambiguous);
                $snapshot[$kind][$id] = [
                    'container' => $container,
                    'attributes' => $attributes,
                    'evidence' => $evidence,
                    'move' => $lock['capabilities']['move'],
                    'lock' => $lock['lock'],
                ];
            }
        }
        return $snapshot;
    }

    public function check(array $snapshot, $submissionId, $now)
    {
        $context = $this->contexts->load($submissionId, $now);
        $containers = $context['grouping']['containers'];
        $conflicts = [];

        foreach ($snapshot as $kind => $items) {
            foreach ($items as $id => $item) {
                if (!array_key_exists('evidence', $item) || !array_key_exists('move', $item)) {
                    throw new \LogicException('Faculty membership snapshot is missing item safety data.');
                }
                if (!array_key_exists($id, $context['items'][$kind])) {
                    continue;
                }
                $changed = !array_key_exists($id, $containers[$kind])
                    || $item['container'] !== $containers[$kind][$id];
                if (!$changed || $item['move']) {
                    continue;
                }
                $conflicts[] = $this->conflicts->itemConflict(
                    $kind, $id, $item['attributes'], 'move', $item['lock']
                );
            }
        }

        return $conflicts ? $this->conflicts->body($conflicts, []) : null;
    }
}
