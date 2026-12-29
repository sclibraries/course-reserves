<?php

namespace app\services;

use Yii;

/** Publishes one ready draft inside the linked-item write transaction. */
class ItemPublisher
{
    use ServiceResult;

    private $claims;
    private $states;
    private $inputProjection;
    private $policy;
    private $flows;
    private $mappingReads;
    private $publicationItems;
    private $destinationLock;
    private $writer;
    private $registry;
    private $itemClaims;
    private $events;
    private $itemProjection;

    public function __construct(
        $claims = null,
        $states = null,
        $writer = null,
        $registry = null,
        $events = null
    ) {
        $this->claims = $claims ?: Yii::$container->get(ItemClaimService::class);
        $this->states = $states ?: new SubmissionPublicationStateRepository();
        $this->inputProjection = Yii::$container->get(SubmissionInputProjectionService::class);
        $this->policy = new PublicationPolicy();
        $this->flows = new FlowRepository();
        $this->mappingReads = new FlowMappingReadRepository();
        $this->publicationItems = new PublicationItemStatusReader();
        $this->destinationLock = new PublicationDestinationLock();
        $this->writer = $writer ?: new PublishedEntryWriter();
        $this->registry = $registry ?: new PublicationDestinationRegistry();
        $this->itemClaims = new ItemClaimRepository();
        $this->events = $events ?: new WorkflowEventLog();
        $this->itemProjection = new ItemWriteLockProjection();
    }

    public function publish($kind, $itemId, array $actor, $draftRevision)
    {
        if (!is_int($draftRevision) || $draftRevision < 1) {
            return $this->result(400, ['error_code' => 'draft_revision_required']);
        }

        try {
            return $this->claims->withLinkedItem($kind, $itemId, function ($item, $transaction, $now) use (
                $kind, $itemId, $actor, $draftRevision
            ) {
                $state = $this->states->lock($kind, $itemId, $item['submission_id']);
                $publicationItemStatus = $this->publicationItems->forItem($kind, $itemId, true);
                if ((int)$state['draft_revision'] === $draftRevision
                    && $state['published_revision'] !== null
                    && (int)$state['published_revision'] === $draftRevision
                    && ($publicationItemStatus['mode'] ?? null) === 'owned') {
                    return $this->present($kind, $itemId, $item, $state, $actor, $publicationItemStatus);
                }
                if (!$this->claims->claimActorMatches($item, $actor)) {
                    $this->refuse(409, ['error_code' => 'not_claimed_by_you']);
                }
                if ((int)$state['draft_revision'] !== $draftRevision) {
                    $this->refuse(409, ['error_code' => 'draft_revision_changed']);
                }

                $run = $this->flows->latestRun($kind, $itemId, true);
                $mapping = $run ? null : $this->mappingReads->materialTypeFlow(EffectiveMaterialType::id($item));
                if (!$this->isReady($item, $state, $run, $mapping)) {
                    $this->refuse(409, ['error_code' => 'not_ready']);
                }
                if (($publicationItemStatus['mode'] ?? null) === 'attached') {
                    $this->refuse(409, ['error_code' => 'item_attached']);
                }
                if ($kind === 'reuse' || SourceResourceId::canonical($item['source_resource_id'] ?? null) !== null) {
                    $this->refuse(409, ['error_code' => 'reuse_publish_not_available']);
                }
                if ($state['published_revision'] !== null
                    && (int)$state['published_revision'] < (int)$state['draft_revision']) {
                    $this->refuse(409, ['error_code' => 'republish_not_available']);
                }
                if ($state['published_revision'] !== null
                    && ($publicationItemStatus['mode'] ?? null) !== 'owned') {
                    $this->refuse(409, ['error_code' => 'published_destination_missing']);
                }

                $projection = $this->inputProjection->projectLocked($kind, $item, $state);
                if ($projection['blockers']) {
                    $this->refuse(409, [
                        'error_code' => 'publication_projection_blocked',
                        'blockers' => $projection['blockers'],
                    ]);
                }
                if (empty($item['offering_id'])) {
                    $this->refuse(409, ['error_code' => 'course_offering_required']);
                }

                $this->destinationLock->lock(['offering_ids' => [(int)$item['offering_id']]]);
                $entry = $this->writer->write($kind, $item, $projection, (int)$item['offering_id']);
                if (($entry['status'] ?? null) !== null && (int)$entry['status'] !== 200) {
                    $this->refuse($entry['status'], $entry['body']);
                }

                $registered = $this->registry->registerOwned(
                    ['kind' => $kind, 'id' => (int)$itemId],
                    $this->destinationPointer($entry['destination'])
                );
                if (($registered['status'] ?? null) !== 200) {
                    throw new \DomainException(
                        $registered['body']['error_code'] ?? 'destination_unavailable',
                        (int)($registered['status'] ?? 409)
                    );
                }

                $before = $this->claimSnapshot($item);
                $saved = $this->states->save($kind, $itemId, [
                    'state' => 'published',
                    'published_revision' => (int)$state['draft_revision'],
                    'published_destination_json' => json_encode($entry['destination'], JSON_UNESCAPED_SLASHES),
                    'published_snapshot' => json_encode($entry['snapshot'], JSON_UNESCAPED_SLASHES),
                    'pending_changes' => 'none',
                ]);
                if ($saved !== 1) {
                    throw new \RuntimeException('The publication state row could not be updated.');
                }
                if ($this->itemClaims->releaseIfOwned($kind, $itemId, $actor['username'], $now) !== 1) {
                    throw new \RuntimeException('The item claim could not be released.');
                }
                $after = $this->itemProjection->reread($kind, $itemId, $item['submission_id']);
                $this->events->record(
                    $item['submission_id'], $itemId, $actor, 'item_published', null,
                    $before, $this->claimSnapshot($after), $kind
                );
                $savedState = $this->states->find($kind, $itemId);
                $publicationItemStatus = $this->publicationItems->forItem($kind, $itemId, true);
                $projection = $this->inputProjection->projectLocked($kind, $after, $savedState);
                return $this->result(200, ['publication' => $this->policy->present(
                    $after, $savedState, $actor, $run, $this->states->lastClaimEvent($kind, $itemId),
                    $mapping, $publicationItemStatus, $projection['blockers']
                )]);
            });
        } catch (ItemPublicationRefusal $refusal) {
            return $this->result($refusal->status, $refusal->body);
        } catch (\DomainException $exception) {
            return $this->result($exception->getCode() ?: 409, ['error_code' => $exception->getMessage()]);
        } catch (\Throwable $exception) {
            if ($exception instanceof ItemContention
                || $exception instanceof PublicationDestinationRestartRequired
                || $this->isDeadlock($exception)) {
                throw $exception;
            }
            $reference = FailureReference::generate();
            Yii::error('Item publication failed reference=' . $reference . ': ' . $exception, __METHOD__);
            return $this->result(500, ['error_code' => 'publication_failed', 'reference' => $reference]);
        }
    }

    private function present($kind, $itemId, array $item, array $state, array $actor, array $publicationItemStatus)
    {
        $run = $this->flows->latestRun($kind, $itemId, true);
        $mapping = $run ? null : $this->mappingReads->materialTypeFlow(EffectiveMaterialType::id($item));
        $projection = $this->inputProjection->projectLocked($kind, $item, $state);
        return $this->result(200, ['publication' => $this->policy->present(
            $item, $state, $actor, $run, $this->states->lastClaimEvent($kind, $itemId),
            $mapping, $publicationItemStatus, $projection['blockers']
        )]);
    }

    private function isReady(array $item, array $state, ?array $run, ?array $mapping)
    {
        return PublicationPolicy::runMatchesDraft($run, $state)
            || $this->policy->isManualReady($state, $item, $run, $mapping);
    }

    private function refuse($status, array $body)
    {
        throw new ItemPublicationRefusal($status, $body);
    }

    private function destinationPointer(array $destination)
    {
        $pointer = [
            'destination_kind' => $destination['kind'],
            'offering_id' => $destination['offering_id'],
        ];
        if ($destination['kind'] === 'electronic') {
            $pointer['course_resource_id'] = $destination['course_resource_id'];
        } else {
            $pointer['physical_reference_id'] = $destination['physical_reference_id'];
        }
        return $pointer;
    }

    private function claimSnapshot(array $item)
    {
        return [
            'status' => $item['status'],
            'claimed_by' => $item['claimed_by'],
            'claimed_at' => $item['claimed_at'],
            'last_activity_at' => $item['last_activity_at'],
            'assigned_group_id' => $item['assigned_group_id'],
        ];
    }

    private function isDeadlock(\Throwable $exception)
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $errorInfo = $current instanceof \yii\db\Exception || $current instanceof \PDOException
                ? $current->errorInfo : null;
            if ((int)($errorInfo[1] ?? 0) === 1213) {
                return true;
            }
        }
        return false;
    }
}
