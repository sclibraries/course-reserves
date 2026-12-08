<?php

namespace app\services;

use Yii;

/** Clears publication state for items whose registered destination is removed by staff. */
class PublicationRemovalReset
{
    private $states;
    private $events;
    private $itemLock;

    public function __construct($states = null, $events = null, $itemLock = null)
    {
        $this->states = $states ?: new SubmissionPublicationStateRepository();
        $this->events = $events ?: new WorkflowEventLog();
        $this->itemLock = $itemLock ?: new ItemWriteLock();
    }

    public function reset(array $items, array $actor)
    {
        $keys = [];
        foreach ($items as $item) {
            if (in_array($item['kind'] ?? null, ['new', 'reuse'], true) && (int)($item['id'] ?? 0) > 0) {
                $keys[$item['kind'] . ':' . (int)$item['id']] = ['kind' => $item['kind'], 'id' => (int)$item['id']];
            }
        }
        $keys = array_values($keys);
        usort($keys, function ($left, $right) {
            return strcmp($left['kind'], $right['kind']) ?: ($left['id'] <=> $right['id']);
        });

        $missing = [];
        foreach ($keys as $key) {
            $locked = $this->itemLock->lock($key['kind'], $key['id']);
            if ($locked['missing'] === 'item') {
                $missing[] = $key;
                continue;
            }
            if ($locked['missing'] !== null) {
                throw new \RuntimeException('A live publication item disappeared during destination removal.');
            }
            $state = $this->states->lock($key['kind'], $key['id'], $locked['submission_id']);
            $revision = (int)$state['draft_revision'] + 1;
            $this->states->save($key['kind'], $key['id'], [
                'state' => 'pending',
                'pending_changes' => 'none',
                'draft_revision' => $revision,
                'published_revision' => null,
                'published_by_staff_id' => null,
                'published_at' => null,
                'published_destination_json' => null,
                'published_snapshot' => null,
                'readiness_source' => null,
                'readiness_reason' => null,
                'readiness_run_id' => null,
                'readiness_revision' => null,
                'readiness_context_json' => null,
                'reconciliation_status' => 'not_reconciled',
                'reconciliation_reason' => null,
            ]);
            $this->events->record(
                $locked['submission_id'], $key['id'], $actor, 'destination_removed',
                'Published destination removed by staff.',
                ['state' => $state['state'], 'draft_revision' => (int)$state['draft_revision']],
                ['state' => 'pending', 'draft_revision' => $revision],
                $key['kind']
            );
        }

        foreach ($missing as $key) {
            $this->itemLock->confirmMissing($key['kind'], $key['id']);
        }

        return $keys;
    }
}
