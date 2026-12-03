<?php

require_once __DIR__ . '/../_support/Api116ADestinationRegistryTestBase.php';

use app\services\ItemChangeClass;
use app\services\ItemWriteLock;
use app\services\PublicationItemStatusReader;
use app\services\SubmissionPublicationInvalidator;
use app\services\SubmissionPublicationStateService;
use PHPUnit\Framework\Assert;

class Api116BAttachedItemsCest extends Api116ADestinationRegistryTestBase
{
    /** @dataProvider _readerCases */
    public function readsOnlyLiveAttachmentsOnCurrentDestinations(FunctionalTester $I, \Codeception\Example $example)
    {
        list($case) = $example[0];
        $item = $this->attached;
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'reader-' . $case);
        $values = [];
        if ($case === 'owned_destination') {
            $values = [
                'owner_item_kind' => $this->owner['kind'],
                'owner_item_id' => $this->owner['id'],
                'owner_live' => 1,
                'ownership_source' => 'published',
            ];
        } elseif ($case === 'retired_destination') {
            $values['retired_at'] = '2026-11-01 12:00:00';
        } elseif ($case === 'missing_pointer') {
            $values['course_resource_id'] = null;
        } elseif ($case === 'inactive_owner') {
            $values = [
                'owner_item_kind' => $this->owner['kind'],
                'owner_item_id' => $this->owner['id'],
                'owner_live' => 0,
                'ownership_source' => 'released',
            ];
        }
        $destinationId = $this->insertDestination($pointer, $values);
        $this->insertAttachment($destinationId, $item);
        if ($case === 'inactive_attachment') {
            \Yii::$app->db->createCommand()->update('publication_attachments', ['live' => 0], [
                'destination_id' => $destinationId,
                'item_kind' => $item['kind'],
                'item_id' => $item['id'],
            ])->execute();
        } elseif ($case === 'same_id_different_kind') {
            $this->insertAttachment($destinationId, ['kind' => 'reuse', 'id' => $item['id']]);
        }

        $statuses = (new PublicationItemStatusReader())->forItems([
            ['kind' => 'new', 'id' => $item['id']],
            ['kind' => 'reuse', 'id' => $item['id']],
        ]);
        $status = $statuses['new:' . $item['id']] ?? null;
        if (in_array($case, ['inactive_attachment', 'retired_destination', 'missing_pointer'], true)) {
            Assert::assertNull($status, 'An inactive registry row is not a current publication status.');
        } else {
            Assert::assertSame('attached', $status['mode']);
            Assert::assertSame($destinationId, $status['destination_id']);
            Assert::assertSame(
                $case === 'owned_destination' ? ['kind' => $this->owner['kind'], 'id' => $this->owner['id']] : null,
                $status['owner_item']
            );
        }
        if ($case === 'same_id_different_kind') {
            Assert::assertSame('attached', $statuses['reuse:' . $item['id']]['mode']);
        } else {
            Assert::assertArrayNotHasKey('reuse:' . $item['id'], $statuses);
        }
    }

    public function attachedPresentationMatchesSingleAndBatchContracts(FunctionalTester $I)
    {
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'presentation');
        $this->attachItem($this->attached, $pointer, $this->owner);

        $this->request($I, 'GET', 'workflow-publication/state', [], [
            'kind' => 'new', 'id' => $this->attached['id'],
        ]);
        $I->seeResponseCodeIs(200);
        $single = $this->response($I)['publication'];
        Assert::assertSame('attached', $single['publication_mode']);
        Assert::assertSame('published', $single['state']);
        Assert::assertSame('none', $single['pending_changes']);
        Assert::assertSame($this->owner['id'], $single['attached_to']['owner_item']['id']);
        Assert::assertSame('Synthetic prior snapshot', $single['duplicate_notice']['title']);

        $this->request($I, 'GET', 'submission-workflow/view-submission', [], [
            'id' => $this->attached['submission_id'],
        ]);
        $I->seeResponseCodeIs(200);
        $batchItem = null;
        foreach ($this->response($I)['newResources'] as $item) {
            if ((int)$item['id'] === (int)$this->attached['id']) {
                $batchItem = $item;
                break;
            }
        }
        Assert::assertNotNull($batchItem);
        Assert::assertSame($single, $batchItem['publication']);

        foreach ([[$this->owner, 'owned'], [$this->otherItem, null]] as $case) {
            $this->request($I, 'GET', 'workflow-publication/state', [], [
                'kind' => $case[0]['kind'], 'id' => $case[0]['id'],
            ]);
            $I->seeResponseCodeIs(200);
            $publication = $this->response($I)['publication'];
            Assert::assertSame($case[1], $publication['publication_mode']);
            Assert::assertSame('pending', $publication['state']);
            Assert::assertArrayNotHasKey('attached_to', $publication);
            Assert::assertArrayNotHasKey('duplicate_notice', $publication);
        }

        $this->claim($I, 'new', $this->owner['id']);
        $this->request($I, 'POST', 'workflow-publication/ready', [
            'reason' => 'Synthetic owned destination readiness',
        ], ['kind' => 'new', 'id' => $this->owner['id']]);
        $I->seeResponseCodeIs(200);
        $ready = $this->response($I)['publication'];
        Assert::assertSame('owned', $ready['publication_mode']);
        Assert::assertSame('ready', $ready['state']);
    }

    public function markReadyRejectsAttachmentsAfterClaimAndReasonChecks(FunctionalTester $I)
    {
        $this->attachItem($this->attached, $this->fixtures->createElectronicDestination(
            $this->offering, 'mark-ready'
        ));
        $this->insertPublicationState($this->attached);
        $params = ['kind' => 'new', 'id' => $this->attached['id']];

        $this->request($I, 'POST', 'workflow-publication/ready', [
            'reason' => 'Synthetic attached readiness reason',
        ], $params);
        $I->seeResponseCodeIs(409);
        Assert::assertSame('not_claimed_by_you', $this->response($I)['error_code']);
        $this->claim($I, 'new', $this->attached['id']);

        $this->request($I, 'POST', 'workflow-publication/ready', [], $params);
        $I->seeResponseCodeIs(400);
        Assert::assertSame('reason_required', $this->response($I)['error_code']);
        $this->request($I, 'POST', 'workflow-publication/ready', [
            'reason' => str_repeat('x', 65536),
        ], $params);
        $I->seeResponseCodeIs(400);
        Assert::assertSame('reason_too_long', $this->response($I)['error_code']);
        $before = $this->stateRow($this->attached);

        $this->request($I, 'POST', 'workflow-publication/ready', [
            'reason' => 'Synthetic attached readiness reason',
        ], $params);
        $I->seeResponseCodeIs(409);
        Assert::assertSame('item_attached', $this->response($I)['error_code']);
        Assert::assertSame($before, $this->stateRow($this->attached));
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE item_kind = :kind AND item_id = :id '
            . 'AND event_type = "item_marked_ready"', [':kind' => 'new', ':id' => $this->attached['id']]
        )->queryScalar());
        Assert::assertNull(\Yii::$app->db->createCommand(
            'SELECT locked_for_faculty_at FROM submission_new_resources WHERE id = :id',
            [':id' => $this->attached['id']]
        )->queryScalar());
    }

    public function sourceInvalidationSkipsOnlyAttachedDependants(FunctionalTester $I)
    {
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'invalidation');
        $destinationId = $this->insertDestination($pointer);
        $this->insertAttachment($destinationId, $this->attached);
        foreach ([$this->attached, $this->otherItem] as $item) {
            \Yii::$app->db->createCommand()->update('submission_new_resources', [
                'source_resource_id' => (string)$pointer['resource_id'],
            ], ['id' => $item['id']])->execute();
            $this->insertPublicationState($item);
        }
        \Yii::$app->db->createCommand()->update('submission_publication_state', [
            'state' => 'ready',
            'readiness_source' => 'flow',
            'readiness_reason' => 'Synthetic ready state',
            'readiness_revision' => 7,
            'readiness_context_json' => '{}',
        ], ['item_kind' => 'new', 'item_id' => $this->otherItem['id']])->execute();
        $attachedBefore = $this->stateRow($this->attached);

        (new SubmissionPublicationInvalidator())->sourceResource($pointer['resource_id']);

        Assert::assertSame($attachedBefore, $this->stateRow($this->attached));
        $plainAfter = $this->stateRow($this->otherItem);
        Assert::assertSame(8, (int)$plainAfter['draft_revision']);
        Assert::assertSame(2, (int)$plainAfter['workflow_revision']);
        Assert::assertSame('published_with_pending_edits', $plainAfter['state']);
        Assert::assertNull($plainAfter['readiness_source']);

        \Yii::$app->db->createCommand()->update('submission_publication_state', [
            'state' => 'ready',
            'readiness_source' => 'flow',
            'readiness_reason' => 'Synthetic context readiness',
            'readiness_revision' => 8,
            'readiness_context_json' => '{}',
        ], ['item_kind' => 'new', 'item_id' => $this->otherItem['id']])->execute();
        $attachedBefore = $this->stateRow($this->attached);
        $plainBefore = $this->stateRow($this->otherItem);
        $db = \Yii::$app->db;
        $transaction = $db->beginTransaction();
        (new ItemWriteLock())->lock('new', $this->attached['id']);
        (new SubmissionPublicationStateService())->invalidateContext(
            'new', $this->attached['id'], $this->attached['submission_id']
        );
        $transaction->commit();
        Assert::assertSame($attachedBefore, $this->stateRow($this->attached));

        $transaction = $db->beginTransaction();
        (new ItemWriteLock())->lock('new', $this->otherItem['id']);
        (new SubmissionPublicationStateService())->invalidateContext(
            'new', $this->otherItem['id'], $this->otherItem['submission_id']
        );
        $transaction->commit();
        $plainContextAfter = $this->stateRow($this->otherItem);
        Assert::assertSame((int)$plainBefore['draft_revision'], (int)$plainContextAfter['draft_revision']);
        Assert::assertNotSame('ready', $plainContextAfter['state']);
        Assert::assertNull($plainContextAfter['readiness_source']);
    }

    public function placementEditsAndFlowCompletionNeverReadyAnAttachedItem(FunctionalTester $I)
    {
        $this->attachItem($this->attached, $this->fixtures->createElectronicDestination(
            $this->offering, 'flow-readiness'
        ));
        $this->insertPublicationState($this->attached);
        $runId = $this->fixtures->createFinishedRun($this->attached, 'attached-flow-readiness');
        \Yii::$app->db->createCommand()->update('item_flow_runs', [
            'draft_revision' => 7,
            'workflow_revision' => 1,
        ], ['id' => $runId])->execute();
        \Yii::$app->db->createCommand()->update('submission_publication_state', [
            'state' => 'ready',
            'readiness_source' => 'flow',
            'readiness_reason' => 'Synthetic flow readiness',
            'readiness_run_id' => $runId,
            'readiness_revision' => 7,
            'readiness_context_json' => '{}',
        ], ['item_kind' => 'new', 'item_id' => $this->attached['id']])->execute();

        $db = \Yii::$app->db;
        $transaction = $db->beginTransaction();
        (new ItemWriteLock())->lock('new', $this->attached['id']);
        (new SubmissionPublicationStateService())->recordChange(
            'new', $this->attached['id'], $this->attached['submission_id'], ItemChangeClass::PLACEMENT
        );
        $transaction->commit();
        $afterEdit = $this->stateRow($this->attached);
        Assert::assertSame(8, (int)$afterEdit['draft_revision']);
        Assert::assertNotSame('ready', $afterEdit['state']);
        Assert::assertNull($afterEdit['readiness_source']);

        $db->createCommand()->update('item_flow_runs', ['draft_revision' => 8], ['id' => $runId])->execute();
        $itemRow = $this->fixtures->itemRow($this->attached);
        $run = $db->createCommand('SELECT * FROM item_flow_runs WHERE id = :id', [':id' => $runId])->queryOne();
        $transaction = $db->beginTransaction();
        (new ItemWriteLock())->lock('new', $this->attached['id']);
        (new SubmissionPublicationStateService())->syncFlowReadiness('new', $this->attached['id'], $itemRow, $run);
        $transaction->commit();
        $afterFlow = $this->stateRow($this->attached);
        Assert::assertNotSame('ready', $afterFlow['state']);
        Assert::assertNull($afterFlow['readiness_source']);
    }

    public function copyRefreshRejectsAttachmentsBeforeChangingTheFrozenSnapshot(FunctionalTester $I)
    {
        $this->attachItem($this->attached, $this->fixtures->createElectronicDestination(
            $this->offering, 'copy-refresh'
        ));
        $snapshot = '{"version":1,"title":"Synthetic preserved attachment snapshot"}';
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'source_snapshot_json' => $snapshot,
        ], ['id' => $this->attached['id']])->execute();
        $this->claim($I, 'new', $this->attached['id']);

        $this->request($I, 'POST', 'workflow-publication/refresh-copy-inputs', [], [
            'kind' => 'new', 'id' => $this->attached['id'],
        ]);
        $I->seeResponseCodeIs(409);
        Assert::assertSame('item_attached', $this->response($I)['error_code']);
        Assert::assertSame($snapshot, \Yii::$app->db->createCommand(
            'SELECT source_snapshot_json FROM submission_new_resources WHERE id = :id',
            [':id' => $this->attached['id']]
        )->queryScalar());
    }

    private function attachItem(array $item, array $pointer, ?array $owner = null)
    {
        $values = $owner ? [
            'owner_item_kind' => $owner['kind'],
            'owner_item_id' => $owner['id'],
            'owner_live' => 1,
            'ownership_source' => 'published',
        ] : [];
        $destinationId = $this->insertDestination($pointer, $values);
        $this->insertAttachment($destinationId, $item);
        return $destinationId;
    }

    private function _readerCases()
    {
        return [
            'inactive attachment' => [['inactive_attachment']],
            'retired destination' => [['retired_destination']],
            'missing destination pointer' => [['missing_pointer']],
            'live unowned destination' => [['unowned_destination']],
            'live owned destination' => [['owned_destination']],
            'released owner is not reported' => [['inactive_owner']],
            'new and reuse ids remain distinct' => [['same_id_different_kind']],
        ];
    }
}
