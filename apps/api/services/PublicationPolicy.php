<?php

namespace app\services;

/** Defines the staff-facing state and readiness rules without publishing a destination. */
class PublicationPolicy
{
    const READY_FINISH_STATES = ['prepared', 'on_reserve', 'available_online'];

    public static function isReadyRun(?array $run)
    {
        return $run !== null
            && !empty($run['closed_at'])
            && empty($run['current_step_key'])
            && in_array($run['finish_state'] ?? null, self::READY_FINISH_STATES, true);
    }

    public static function runMatchesDraft(?array $run, ?array $state)
    {
        return self::isReadyRun($run)
            && $state !== null
            && isset($run['draft_revision'], $run['workflow_revision'], $state['draft_revision'], $state['workflow_revision'])
            && (int)$run['draft_revision'] === (int)$state['draft_revision']
            && (int)$run['workflow_revision'] === (int)$state['workflow_revision'];
    }

    public function isManualReady(array $state, array $item, ?array $run, ?array $mapping = null)
    {
        return ($state['readiness_source'] ?? null) === 'manual'
            && (int)$state['readiness_revision'] === (int)$state['draft_revision']
            && json_decode($state['readiness_context_json'] ?: 'null', true) === $this->context($item, $run, $mapping);
    }

    public function context(array $item, ?array $run = null, ?array $mapping = null)
    {
        return [
            'material_type_id' => isset($item['material_type_id']) ? (int)$item['material_type_id'] : null,
            'access_path' => $item['access_path'] ?? null,
            'run_id' => $run ? (int)$run['id'] : null,
            'flow_id' => $run ? (int)$run['flow_id'] : null,
            'flow_version' => $run ? (int)$run['version'] : null,
            'mapped_flow_id' => !$run && $mapping ? (int)$mapping['id'] : null,
            'mapped_flow_version' => !$run && $mapping ? (int)$mapping['version'] : null,
            'finish_state' => $run['finish_state'] ?? null,
            'closed_at' => $run['closed_at'] ?? null,
        ];
    }

    public function present(
        array $item,
        array $state,
        array $actor,
        ?array $run,
        $lastClaimEvent = null,
        ?array $mapping = null,
        ?array $publicationItemStatus = null,
        array $projectionBlockers = []
    )
    {
        $flowReady = self::runMatchesDraft($run, $state);
        $manualReady = $this->isManualReady($state, $item, $run, $mapping);
        $readiness = null;
        if ($flowReady) {
            $readiness = [
                'source' => 'flow',
                'reason' => ($run['finish_reason'] ?? null) ?: 'Flow finished in ' . $run['finish_state'] . '.',
                'revision' => (int)$state['draft_revision'],
                'context' => [
                    'run_id' => (int)$run['id'],
                    'flow_id' => (int)$run['flow_id'],
                    'flow_version' => (int)$run['version'],
                    'finish_state' => $run['finish_state'],
                ],
            ];
        } elseif ($manualReady) {
            $readiness = [
                'source' => 'manual',
                'reason' => $state['readiness_reason'],
                'revision' => (int)$state['readiness_revision'],
                'context' => json_decode($state['readiness_context_json'], true),
            ];
        }

        $hasPublished = $state['published_revision'] !== null;
        $isAttached = ($publicationItemStatus['mode'] ?? null) === 'attached';
        $draftRevision = (int)$state['draft_revision'];
        $publishedRevision = $hasPublished ? (int)$state['published_revision'] : null;
        $pendingChanges = $state['pending_changes'] ?: 'none';
        if ($hasPublished && $publishedRevision < $draftRevision && $pendingChanges === 'none') {
            $pendingChanges = 'pending';
        }
        $ready = $readiness !== null;
        $publicationState = $hasPublished && $publishedRevision >= $draftRevision ? 'published'
            : ($ready ? 'ready' : ($hasPublished ? 'published_with_pending_edits' : 'pending'));

        $actorName = (string)($actor['username'] ?? $actor['id'] ?? '');
        $claimedBy = (string)($item['claimed_by'] ?? '');
        $isClaimHolder = $claimedBy !== '' && $claimedBy === $actorName;
        $blockers = [];
        if (!$isClaimHolder) {
            if ($claimedBy !== '') {
                $blockers[] = 'claimed_by_another_staff_member';
            } else {
                if ($lastClaimEvent === 'claim_expired') {
                    $blockers[] = 'claim_expired';
                }
                if (!empty($item['assigned_group_id']) || !empty($item['assigned_group']['id'])) {
                    $blockers[] = 'assigned_to_group';
                }
                if (!$blockers) {
                    $blockers[] = 'claim_required';
                }
            }
        }
        if (!$ready && !$isAttached) {
            $blockers[] = 'not_ready';
        }
        $kind = $item['item_kind'] ?? ($item['kind'] ?? null);
        $sourceId = $item['source_resource_id'] ?? null;
        $isReused = $kind === 'reuse' || ($sourceId !== null && trim((string)$sourceId) !== '');
        $changedRepublish = $hasPublished && $publishedRevision < $draftRevision;
        $publishedDestinationMissing = $hasPublished && !$changedRepublish
            && !$isAttached && ($publicationItemStatus['mode'] ?? null) !== 'owned';
        if ($isAttached) {
            $blockers[] = 'item_attached';
        }
        if ($isReused) {
            $blockers[] = 'reuse_publish_not_available';
        }
        if ($changedRepublish) {
            $blockers[] = 'republish_not_available';
        }
        if ($publishedDestinationMissing) {
            $blockers[] = 'published_destination_missing';
        }
        $blockers = array_merge($blockers, $projectionBlockers);
        $canPublish = $isClaimHolder && $ready && !$isAttached && !$isReused
            && !$changedRepublish && !$publishedDestinationMissing && !$projectionBlockers;

        $publication = [
            'publication_mode' => $publicationItemStatus['mode'] ?? null,
            'state' => $publicationState,
            'has_published_version' => $hasPublished,
            'pending_changes' => $pendingChanges,
            'has_pending_edits' => $pendingChanges === 'unknown' ? null : $pendingChanges === 'pending',
            'pending_edits_publishable' => $ready && !$hasPublished,
            'readiness' => $readiness ?: [
                'source' => null, 'reason' => null, 'revision' => null, 'context' => null,
            ],
            'revision' => ['draft' => $draftRevision, 'published' => $publishedRevision],
            'published_destination' => $this->decode($state['published_destination_json']),
            'reconciliation' => [
                'status' => $state['reconciliation_status'],
                'reason' => $state['reconciliation_reason'],
            ],
            'actions' => [
                'can_mark_ready' => $isClaimHolder,
                'can_publish' => $canPublish,
                'blockers' => array_values(array_unique($blockers)),
            ],
        ];

        if ($isAttached) {
            $snapshot = $publicationItemStatus['snapshot'];
            $titleKey = is_array($snapshot) && ($snapshot['destination_kind'] ?? null) === 'physical'
                ? 'display_name'
                : 'name';
            $publication['state'] = 'published';
            $publication['has_published_version'] = true;
            $publication['pending_changes'] = 'none';
            $publication['has_pending_edits'] = false;
            $publication['pending_edits_publishable'] = false;
            $publication['readiness'] = [
                'source' => null, 'reason' => null, 'revision' => null, 'context' => null,
            ];
            $publication['published_destination'] = $snapshot;
            $publication['attached_to'] = [
                'destination_id' => $publicationItemStatus['destination_id'],
                'owner_item' => $publicationItemStatus['owner_item'],
            ];
            $publication['duplicate_notice'] = [
                'message' => 'Already on this course',
                'title' => is_array($snapshot) ? ($snapshot[$titleKey] ?? null) : null,
            ];
            $publication['actions']['can_mark_ready'] = false;
            $publication['actions']['blockers'] = array_values(array_unique(array_merge(
                $publication['actions']['blockers'], ['item_attached']
            )));
        }
        return $publication;
    }

    private function decode($json)
    {
        $value = json_decode((string)$json, true);
        return is_array($value) ? $value : null;
    }
}
