<?php

use app\services\PublicationPolicy;

class PublicationPolicyTest extends \Codeception\Test\Unit
{
    public function testAttachedPresentationOverridesPublicationWithoutChangingOwnRevisions()
    {
        $policy = new PublicationPolicy();
        $item = ['claimed_by' => 'test-staff', 'material_type_id' => 999000007, 'access_path' => 'online'];
        $state = [
            'state' => 'ready',
            'draft_revision' => 4,
            'published_revision' => 3,
            'pending_changes' => 'pending',
            'readiness_source' => 'manual',
            'readiness_reason' => 'Synthetic reason',
            'readiness_revision' => 4,
            'readiness_context_json' => json_encode($policy->context($item), JSON_UNESCAPED_SLASHES),
            'published_destination_json' => null,
            'reconciliation_status' => 'not_reconciled',
            'reconciliation_reason' => null,
        ];
        $attachedStatus = [
            'mode' => 'attached',
            'destination_id' => 999000001,
            'owner_item' => null,
            'snapshot' => ['destination_kind' => 'electronic', 'name' => 'Synthetic live title'],
        ];
        $ordinary = $policy->present($item, $state, ['username' => 'test-staff'], null);
        $this->assertSame('ready', $ordinary['state']);
        $this->assertFalse($ordinary['pending_edits_publishable']);
        $publication = $policy->present(
            $item,
            $state,
            ['username' => 'test-staff'],
            null,
            null,
            null,
            $attachedStatus
        );

        $this->assertSame('published', $publication['state']);
        $this->assertTrue($publication['has_published_version']);
        $this->assertSame('none', $publication['pending_changes']);
        $this->assertFalse($publication['has_pending_edits']);
        $this->assertFalse($publication['pending_edits_publishable']);
        $this->assertSame(['source' => null, 'reason' => null, 'revision' => null, 'context' => null], $publication['readiness']);
        $this->assertSame(['draft' => 4, 'published' => 3], $publication['revision']);
        $this->assertSame($attachedStatus['snapshot'], $publication['published_destination']);
        $this->assertSame([
            'destination_id' => 999000001,
            'owner_item' => null,
        ], $publication['attached_to']);
        $this->assertSame([
            'message' => 'Already on this course',
            'title' => 'Synthetic live title',
        ], $publication['duplicate_notice']);
        $this->assertFalse($publication['actions']['can_mark_ready']);
        $this->assertContains('item_attached', $publication['actions']['blockers']);
        $this->assertContains('republish_not_available', $publication['actions']['blockers']);
        $this->assertNotContains('not_ready', $publication['actions']['blockers']);

        $owned = $policy->present(
            $item, $state, ['username' => 'test-staff'], null, null, null,
            ['mode' => 'owned']
        );
        $neither = $policy->present(
            $item, $state, ['username' => 'test-staff'], null, null, null
        );
        $this->assertSame('owned', $owned['publication_mode']);
        $this->assertSame($neither['state'], $owned['state']);
        $this->assertSame($neither['readiness'], $owned['readiness']);
        $this->assertNull($neither['publication_mode']);
        $this->assertArrayNotHasKey('attached_to', $owned);
        $this->assertArrayNotHasKey('duplicate_notice', $neither);

        $physical = $policy->present(
            $item,
            $state,
            ['username' => 'test-staff'],
            null,
            null,
            null,
            [
                'mode' => 'attached',
                'destination_id' => 999000002,
                'owner_item' => null,
                'snapshot' => ['destination_kind' => 'physical', 'display_name' => 'Synthetic physical title'],
            ]
        );
        $this->assertSame('Synthetic physical title', $physical['duplicate_notice']['title']);
    }

    public function testOnlySuccessfulFinishedRunsAreReady()
    {
        foreach (['prepared', 'on_reserve', 'available_online'] as $finishState) {
            $this->assertTrue(PublicationPolicy::isReadyRun([
                'closed_at' => '2026-10-29 12:00:00',
                'finish_state' => $finishState,
            ]));
        }

        foreach (['needs_access_path', 'unavailable', 'withdrawn', null] as $finishState) {
            $this->assertFalse(PublicationPolicy::isReadyRun([
                'closed_at' => '2026-10-29 12:00:00',
                'finish_state' => $finishState,
            ]));
        }
        $this->assertFalse(PublicationPolicy::isReadyRun([
            'closed_at' => null,
            'finish_state' => 'prepared',
        ]));
        $this->assertFalse(PublicationPolicy::isReadyRun([
            'closed_at' => '2026-10-29 12:00:00',
            'finish_state' => null,
        ]));
    }

    public function testFlowReadinessMustMatchBothCurrentRevisions()
    {
        $run = [
            'id' => 12,
            'closed_at' => '2026-10-29 12:00:00',
            'finish_state' => 'prepared',
            'draft_revision' => 2,
            'workflow_revision' => 3,
        ];
        $state = ['draft_revision' => 2, 'workflow_revision' => 3];
        $this->assertTrue(PublicationPolicy::runMatchesDraft($run, $state));
        $this->assertFalse(PublicationPolicy::runMatchesDraft($run, [
            'draft_revision' => 1, 'workflow_revision' => 3,
        ]));
        $this->assertFalse(PublicationPolicy::runMatchesDraft($run, [
            'draft_revision' => 2, 'workflow_revision' => 4,
        ]));
        $this->assertFalse(PublicationPolicy::runMatchesDraft($run, ['draft_revision' => 2]));
    }

    public function testPublishabilityUsesTheClaimReadinessAndProjectionRules()
    {
        $policy = new PublicationPolicy();
        $item = [
            'item_kind' => 'new', 'claimed_by' => 'test-staff',
            'material_type_id' => 999000007, 'access_path' => 'online',
        ];
        $state = [
            'state' => 'ready', 'draft_revision' => 2, 'published_revision' => null,
            'pending_changes' => 'none', 'readiness_source' => 'manual',
            'readiness_reason' => 'Synthetic reason', 'readiness_revision' => 2,
            'readiness_context_json' => json_encode($policy->context($item), JSON_UNESCAPED_SLASHES),
            'published_destination_json' => null, 'reconciliation_status' => 'not_reconciled',
            'reconciliation_reason' => null,
        ];
        $actor = ['username' => 'test-staff'];

        $ready = $policy->present($item, $state, $actor, null);
        $this->assertTrue($ready['actions']['can_publish']);
        $this->assertSame([], $ready['actions']['blockers']);

        $item['item_kind'] = 'reuse';
        $reused = $policy->present($item, $state, $actor, null);
        $this->assertFalse($reused['actions']['can_publish']);
        $this->assertContains('reuse_publish_not_available', $reused['actions']['blockers']);

        $item['item_kind'] = 'new';
        $item['source_resource_id'] = '999000007';
        $sourceReuse = $policy->present($item, $state, $actor, null);
        $this->assertFalse($sourceReuse['actions']['can_publish']);
        $this->assertContains('reuse_publish_not_available', $sourceReuse['actions']['blockers']);
        unset($item['source_resource_id']);
        $blocked = $policy->present($item, $state, $actor, null, null, null, null, ['unknown_material_type']);
        $this->assertFalse($blocked['actions']['can_publish']);
        $this->assertContains('unknown_material_type', $blocked['actions']['blockers']);

        $publishedState = array_merge($state, ['published_revision' => 2, 'state' => 'published']);
        $published = $policy->present($item, $publishedState, $actor, null, null, null, ['mode' => 'owned']);
        $this->assertSame('published', $published['state']);
        $this->assertFalse($published['pending_edits_publishable']);

        $pendingState = array_merge($state, ['published_revision' => 1, 'state' => 'published_with_pending_edits']);
        $pending = $policy->present($item, $pendingState, $actor, null, null, null, ['mode' => 'owned']);
        $this->assertFalse($pending['actions']['can_publish']);
        $this->assertContains('republish_not_available', $pending['actions']['blockers']);
    }
}
