<?php

require_once __DIR__ . '/../_support/Api116B3RemovalCleanupSupport.php';

use PHPUnit\Framework\Assert;
use app\services\ChecklistWriteService;
use app\services\CourseResourceRemovalService;
use app\services\PublicationDestinationRegistry;
use yii\web\NotFoundHttpException;

/** Covers staff destination removal, publication reset, rollback and course-delete protection. */
class Api116B3RemovalCest extends Api116ADestinationRegistryTestBase
{
    use Api116B3RemovalCleanupSupport;

    private $failureTrigger = 'api116b3_fail_second_reset';

    public function _after(FunctionalTester $I)
    {
        \Yii::$app->db->createCommand('DROP TRIGGER IF EXISTS ' . $this->failureTrigger)->execute();
        parent::_after($I);
    }

    public function testUnlinkAndResourceDeleteResetPublishedOwnersForBothItemKinds(FunctionalTester $I)
    {
        foreach (['new', 'reuse'] as $kind) {
            foreach (['unlink', 'resource'] as $path) {
                $suffix = $path . '-' . $kind;
                $item = $this->newItem($suffix, $this->offering, $kind);
                $pointer = $this->fixtures->createElectronicDestination($this->offering, $suffix);
                $destinationId = $this->registerRemovalOwner($item, $pointer);
                $before = $this->seedState($item);
                $itemBefore = $this->fixtures->itemRow($item);
                $runId = $this->fixtures->createFinishedRun($item, $suffix);
                $runBefore = $this->runRow($item);

                if ($path === 'unlink') {
                    $this->request($I, 'POST', 'course/unlink-resource', [
                        'courseResourceId' => $pointer['course_resource_id'],
                    ]);
                } else {
                    $this->request($I, 'DELETE', 'resource/delete', [], ['id' => $pointer['resource_id']]);
                }
                $I->seeResponseCodeIs($path === 'unlink' ? 200 : 204);
                $this->assertReset($item, $before, $itemBefore, $runBefore);
                Assert::assertNotNull($this->destinationRow($destinationId)['retired_at']);

                if ($path === 'unlink') {
                    $this->request($I, 'POST', 'course/unlink-resource', [
                        'courseResourceId' => $pointer['course_resource_id'],
                    ]);
                    $I->seeResponseCodeIs(404);
                    Assert::assertSame(1, $this->workflowEventCount($item));
                    Assert::assertSame((int)$before['draft_revision'] + 1, (int)$this->stateRow($item)['draft_revision']);
                }
                Assert::assertNotSame(0, $runId);
            }
        }
    }

    public function testPhysicalCleanupResetsOwnersForBothItemKinds(FunctionalTester $I)
    {
        $presentExternalIds = [];
        foreach (['new', 'reuse'] as $kind) {
            $suffix = 'cleanup-' . $kind;
            $item = $this->newItem($suffix, $this->offering, $kind);
            $instance = $kind === 'new'
                ? '99999999-9999-4999-8999-999999991160' : '99999999-9999-4999-8999-999999991161';
            $this->setIdentity($item, $instance);
            $pointer = $this->fixtures->createPhysicalDestination($this->offering, $suffix, $instance);
            $present = $this->fixtures->createPhysicalDestination(
                $this->offering, $suffix . '-present', '99999999-9999-4999-8999-999999991169'
            );
            $destinationId = $this->registerRemovalOwner($item, $pointer);
            $before = $this->seedState($item);
            $itemBefore = $this->fixtures->itemRow($item);
            $runId = $this->fixtures->createFinishedRun($item, $suffix);
            $runBefore = $this->runRow($item);
            $presentExternalIds[] = \Yii::$app->db->createCommand(
                'SELECT external_resource_id FROM physical_resource_references WHERE reference_id = :id',
                [':id' => $present['physical_reference_id']]
            )->queryScalar();

            $this->request($I, 'POST', 'physical-resource/cleanup-references', [
                'offering_id' => $this->offering,
                'folio_resource_ids' => $presentExternalIds,
            ]);
            $I->seeResponseCodeIs(200);
            Assert::assertSame(1, $this->response($I)['deleted_count']);
            Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM physical_resource_references WHERE reference_id = :id',
                [':id' => $pointer['physical_reference_id']]
            )->queryScalar());
            Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM physical_resource_references WHERE reference_id = :id',
                [':id' => $present['physical_reference_id']]
            )->queryScalar());
            Assert::assertNotNull($this->destinationRow($destinationId)['retired_at']);
            $this->assertReset($item, $before, $itemBefore, $runBefore);
            Assert::assertNotSame(0, $runId);
        }
    }

    public function testMissingAttachmentIsDetachedAndSurvivingOwnerIsReset(FunctionalTester $I)
    {
        $missing = $this->newItem('missing-attachment', $this->offering, 'new');
        $owner = $this->newItem('surviving-owner', $this->offering, 'reuse');
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'missing-attachment');
        $destinationId = $this->registerRemovalOwner($owner, $pointer);
        $this->assertSuccess((new PublicationDestinationRegistry())->attach($missing, $destinationId));
        $before = $this->seedState($owner);
        $ownerBefore = $this->fixtures->itemRow($owner);
        $runBefore = $this->runRow($owner);

        \Yii::$app->db->createCommand()->delete('submission_new_resources', ['id' => $missing['id']])->execute();
        Assert::assertFalse($this->fixtures->itemRow($missing));

        $this->request($I, 'POST', 'course/unlink-resource', [
            'courseResourceId' => $pointer['course_resource_id'],
        ]);
        $I->seeResponseCodeIs(200);

        $this->assertReset($owner, $before, $ownerBefore, $runBefore);
        Assert::assertNotNull($this->destinationRow($destinationId)['retired_at']);
        $attachments = $this->attachmentRows($missing);
        Assert::assertCount(1, $attachments);
        Assert::assertNull($attachments[0]['live']);
        Assert::assertNotNull($attachments[0]['detached_at']);
    }

    public function testChecklistWriterStillReportsTrulyMissingItem(FunctionalTester $I)
    {
        try {
            (new ChecklistWriteService(null, new \stdClass()))->assign(999116998, 1, 'test-api116b3-staff');
            Assert::fail('A missing item must still be reported by another ItemWriteLock caller.');
        } catch (NotFoundHttpException $exception) {
            Assert::assertSame('Item not found', $exception->getMessage());
        }
    }

    public function testPhysicalCleanupPreservesContentionAndRestartCause(FunctionalTester $I)
    {
        $this->assertPhysicalCleanupErrorResponses($I);
    }

    public function testCourseDeleteBlocksOwnersAndAttachmentsAcrossOfferingsThenAllowsCascade(FunctionalTester $I)
    {
        $courseId = (int)\Yii::$app->db->createCommand(
            'SELECT course_id FROM course_offerings WHERE offering_id = :id', [':id' => $this->offering]
        )->queryScalar();
        \Yii::$app->db->createCommand()->insert('course_offerings', [
            'course_id' => $courseId,
            'folio_course_id' => 'test-api116b3-extra-course',
            'term_id' => 'test-api116b3-extra-term',
            'term_name' => 'Fall 2027',
            'section_name' => '02',
        ])->execute();
        $secondOffering = (int)\Yii::$app->db->getLastInsertID();
        $owner = $this->newItem('course-delete-owner', $secondOffering, 'new');
        $ownerPointer = $this->fixtures->createElectronicDestination($secondOffering, 'course-delete-owner');
        $ownerDestinationId = $this->registerRemovalOwner($owner, $ownerPointer);
        $this->request($I, 'DELETE', 'course/delete', [], ['id' => $courseId]);
        $I->seeResponseCodeIs(409);
        Assert::assertSame('items_published', $this->response($I)['error_code']);

        $registry = new PublicationDestinationRegistry();
        $registry->release(['kind' => $owner['kind'], 'id' => $owner['id']]);
        $attached = $this->newItem('course-delete-attachment', $this->offering, 'new');
        $attachedPointer = $this->fixtures->createElectronicDestination($this->offering, 'course-delete-attachment');
        $result = $registry->attach(['kind' => $attached['kind'], 'id' => $attached['id']], $attachedPointer);
        $this->assertSuccess($result);
        $attachedDestinationId = $this->destinationIdForCourseResource($attachedPointer['course_resource_id']);
        $this->request($I, 'DELETE', 'course/delete', [], ['id' => $courseId]);
        $I->seeResponseCodeIs(409);
        Assert::assertSame('items_published', $this->response($I)['error_code']);

        $registry->detach(['kind' => $attached['kind'], 'id' => $attached['id']]);
        $this->request($I, 'DELETE', 'course/delete', [], ['id' => $courseId]);
        $I->seeResponseCodeIs(204);
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_offerings WHERE course_id = :id', [':id' => $courseId]
        )->queryScalar());
        Assert::assertNull(\Yii::$app->db->createCommand(
            'SELECT offering_id FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $owner['submission_id']]
        )->queryScalar());
        Assert::assertNotNull($this->destinationRow($ownerDestinationId)['retired_at']);
        Assert::assertNotNull($this->destinationRow($attachedDestinationId)['retired_at']);
    }

    public function testUnlinkRejectsMalformedIdsBeforeChangingEntryOrPublication(FunctionalTester $I)
    {
        $item = $this->newItem('unlink-invalid-id', $this->offering, 'new');
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'unlink-invalid-id');
        $destinationId = $this->registerRemovalOwner($item, $pointer);
        $this->seedState($item);
        $entryBefore = Yii::$app->db->createCommand(
            'SELECT * FROM course_resources WHERE course_resource_id = :id',
            [':id' => $pointer['course_resource_id']]
        )->queryOne();
        $destinationBefore = $this->destinationRow($destinationId);
        $stateBefore = $this->stateRow($item);

        foreach ([[$pointer['course_resource_id']], 1.5, ''] as $badId) {
            $this->request($I, 'POST', 'course/unlink-resource', ['courseResourceId' => $badId]);
            $I->seeResponseCodeIs(404);
            Assert::assertSame($entryBefore, \Yii::$app->db->createCommand(
                'SELECT * FROM course_resources WHERE course_resource_id = :id',
                [':id' => $pointer['course_resource_id']]
            )->queryOne());
            Assert::assertSame($destinationBefore, $this->destinationRow($destinationId));
            Assert::assertSame($stateBefore, $this->stateRow($item));
            Assert::assertSame(0, $this->workflowEventCount($item));
        }
    }

    public function testRetireManyAndCourseDeleteHandleForeignKeyNulledPointers(FunctionalTester $I)
    {
        $retiredItem = $this->newItem('fk-nulled-retire', $this->offering, 'new');
        $retiredPointer = $this->fixtures->createElectronicDestination($this->offering, 'fk-nulled-retire');
        $retiredId = $this->registerRemovalOwner($retiredItem, $retiredPointer);
        $retiredState = $this->seedState($retiredItem);
        \Yii::$app->db->createCommand()->delete('course_resources', [
            'course_resource_id' => $retiredPointer['course_resource_id'],
        ])->execute();
        $retiredDestination = $this->destinationRow($retiredId);
        Assert::assertNull($retiredDestination['course_resource_id']);

        $result = (new PublicationDestinationRegistry())->retireMany([$retiredId]);
        $this->assertSuccess($result);
        Assert::assertSame([
            ['kind' => $retiredItem['kind'], 'id' => $retiredItem['id']],
        ], $result['body']['items']);
        $finalDestination = $this->destinationRow($retiredId);
        Assert::assertNotNull($finalDestination['retired_at']);
        Assert::assertNull($finalDestination['course_resource_id']);
        Assert::assertNull($finalDestination['physical_reference_id']);
        Assert::assertNull($finalDestination['owner_live']);
        Assert::assertSame($retiredState, $this->stateRow($retiredItem));
        Assert::assertSame(0, $this->workflowEventCount($retiredItem));
        Assert::assertSame([], (new PublicationDestinationRegistry())->retireMany([$retiredId])['body']['items']);

        $blockedItem = $this->newItem('fk-nulled-course-block', $this->offering, 'reuse');
        $blockedPointer = $this->fixtures->createElectronicDestination($this->offering, 'fk-nulled-course-block');
        $blockedId = $this->registerRemovalOwner($blockedItem, $blockedPointer);
        $blockedState = $this->seedState($blockedItem);
        \Yii::$app->db->createCommand()->delete('course_resources', [
            'course_resource_id' => $blockedPointer['course_resource_id'],
        ])->execute();
        $courseId = (int)\Yii::$app->db->createCommand(
            'SELECT course_id FROM course_offerings WHERE offering_id = :id', [':id' => $this->offering]
        )->queryScalar();
        $this->request($I, 'DELETE', 'course/delete', [], ['id' => $courseId]);
        $I->seeResponseCodeIs(409);
        Assert::assertSame('items_published', $this->response($I)['error_code']);
        Assert::assertSame('1', (string)$this->destinationRow($blockedId)['owner_live']);
        Assert::assertNull($this->destinationRow($blockedId)['retired_at']);
        Assert::assertSame($blockedState, $this->stateRow($blockedItem));
    }

    public function testResourceDeleteResetsOverlapOnceAndInvalidatesOrdinaryDependants(FunctionalTester $I)
    {
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'shared-resource');
        \Yii::$app->db->createCommand()->insert('course_resources', [
            'offering_id' => $this->otherOffering, 'resource_id' => $pointer['resource_id'],
        ])->execute();
        $secondPointer = [
            'destination_kind' => 'electronic', 'offering_id' => $this->otherOffering,
            'course_resource_id' => (int)\Yii::$app->db->getLastInsertID(), 'resource_id' => $pointer['resource_id'],
        ];
        $items = [
            $this->newItem('shared-owner-one', $this->offering, 'new'),
            $this->newItem('shared-owner-two', $this->otherOffering, 'new'),
            $this->newItem('shared-ordinary', $this->otherOffering, 'new'),
        ];
        foreach ($items as $item) {
            \Yii::$app->db->createCommand()->update('submission_new_resources', [
                'source_resource_id' => (string)$pointer['resource_id'],
            ], ['id' => $item['id']])->execute();
        }
        $ownerIds = [$this->registerRemovalOwner($items[0], $pointer), $this->registerRemovalOwner($items[1], $secondPointer)];
        $beforeStates = [];
        $beforeItems = [];
        foreach ($items as $item) {
            $beforeStates[] = $this->seedState($item);
            $beforeItems[] = $this->fixtures->itemRow($item);
        }
        $this->request($I, 'DELETE', 'resource/delete', [], ['id' => $pointer['resource_id']]);
        $I->seeResponseCodeIs(204);
        foreach ([0, 1] as $index) {
            Assert::assertSame(1, $this->workflowEventCount($items[$index]));
            Assert::assertSame((int)$beforeStates[$index]['draft_revision'] + 1, (int)$this->stateRow($items[$index])['draft_revision']);
            Assert::assertSame($beforeItems[$index], $this->fixtures->itemRow($items[$index]));
            Assert::assertNotNull($this->destinationRow($ownerIds[$index])['retired_at']);
        }
        Assert::assertSame(0, $this->workflowEventCount($items[2]));
        Assert::assertSame((int)$beforeStates[2]['draft_revision'] + 1, (int)$this->stateRow($items[2])['draft_revision']);
    }

    public function testFailureAfterFirstResetRollsBackDestinationStateAndEvents(FunctionalTester $I)
    {
        $owner = $this->newItem('rollback-owner', $this->offering, 'new');
        $attached = $this->newItem('rollback-attached', $this->offering, 'reuse');
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'rollback-removal');
        $destinationId = $this->registerRemovalOwner($owner, $pointer);
        $this->assertSuccess((new PublicationDestinationRegistry())->attach($attached, $destinationId));
        $ownerState = $this->seedState($owner);
        $attachedState = $this->seedState($attached);
        $beforeDestination = $this->destinationRow($destinationId);
        $beforeAttachments = $this->attachmentRows($attached);
        $this->commitOuterTransaction();
        \Yii::$app->db->createCommand(
            'CREATE TRIGGER ' . $this->failureTrigger . ' BEFORE INSERT ON workflow_events FOR EACH ROW '
            . 'BEGIN IF NEW.item_kind = "reuse" AND NEW.item_id = ' . (int)$attached['id'] . ' '
            . 'THEN SIGNAL SQLSTATE "45000" SET MESSAGE_TEXT = "Synthetic API-116B3 reset failure"; END IF; END'
        )->execute();
        try {
            try {
                (new CourseResourceRemovalService())->unlink($pointer['course_resource_id'], [
                    'username' => 'test-api116b3-staff', 'role' => 'staff',
                ]);
                Assert::fail('Injected event failure must roll back destination removal.');
            } catch (\Throwable $exception) {
                Assert::assertStringContainsString('Synthetic API-116B3 reset failure', $exception->getMessage());
            }
        } finally {
            \Yii::$app->db->createCommand('DROP TRIGGER IF EXISTS ' . $this->failureTrigger)->execute();
        }
        Assert::assertSame($beforeDestination, $this->destinationRow($destinationId));
        Assert::assertSame($beforeAttachments, $this->attachmentRows($attached));
        Assert::assertSame($ownerState, $this->stateRow($owner));
        Assert::assertSame($attachedState, $this->stateRow($attached));
        Assert::assertSame(0, $this->workflowEventCount($owner));
        Assert::assertSame(0, $this->workflowEventCount($attached));
    }

    private function newItem($suffix, $offering, $kind)
    {
        return $this->fixtures->createItem($suffix, $offering, $kind === 'reuse' ? 'legacy_reuse' : 'new');
    }

    private function registerRemovalOwner(array $item, array $pointer)
    {
        $this->assertSuccess((new PublicationDestinationRegistry())->registerOwned($item, $pointer));
        $column = $pointer['destination_kind'] === 'electronic' ? 'course_resource_id' : 'physical_reference_id';
        $id = (int)\Yii::$app->db->createCommand(
            'SELECT id FROM publication_destinations WHERE `' . $column . '` = :id',
            [':id' => $pointer[$column]]
        )->queryScalar();
        $this->destinationIds[] = $id;
        return $id;
    }

    private function seedState(array $item)
    {
        \Yii::$app->db->createCommand()->insert('submission_publication_state', [
            'item_kind' => $item['kind'], 'item_id' => $item['id'], 'submission_id' => $item['submission_id'],
            'state' => 'published_with_pending_edits', 'draft_revision' => 7, 'workflow_revision' => 41,
            'published_revision' => 5, 'pending_changes' => 'pending', 'readiness_source' => 'manual',
            'readiness_reason' => 'Synthetic readiness', 'readiness_run_id' => 998001,
            'readiness_revision' => 7, 'readiness_context_json' => '{"synthetic":true}',
            'published_by_staff_id' => '999116001', 'published_at' => '2026-10-01 12:00:00',
            'published_destination_json' => '{"kind":"electronic","course_resource_id":999116002}',
            'published_snapshot' => '{"synthetic":"frozen publication"}',
            'reconciliation_status' => 'verified', 'reconciliation_reason' => 'Synthetic prior result',
        ])->execute();
        $table = $item['kind'] === 'new' ? 'submission_new_resources' : 'submission_reuse_resources';
        \Yii::$app->db->createCommand()->update($table, [
            'materialized_resource_id' => 999116003, 'materialized_course_resource_id' => 999116004,
            'materialized_physical_reference_id' => 999116005, 'materialized_at' => '2026-10-01 12:01:00',
        ], ['id' => $item['id']])->execute();
        return $this->stateRow($item);
    }

    /** @param array|false $runBefore a reuse owner may have no flow run; it must stay that way */
    private function assertReset(array $item, array $before, array $itemBefore, $runBefore)
    {
        $state = $this->stateRow($item);
        Assert::assertSame('pending', $state['state']);
        Assert::assertSame('none', $state['pending_changes']);
        Assert::assertSame((int)$before['draft_revision'] + 1, (int)$state['draft_revision']);
        foreach ([
            'published_revision', 'published_by_staff_id', 'published_at', 'published_destination_json',
            'published_snapshot', 'readiness_source', 'readiness_reason', 'readiness_run_id',
            'readiness_revision', 'readiness_context_json', 'reconciliation_reason',
        ] as $column) {
            Assert::assertNull($state[$column], $column . ' must be cleared');
        }
        Assert::assertSame('not_reconciled', $state['reconciliation_status']);
        Assert::assertSame($before['workflow_revision'], $state['workflow_revision']);
        Assert::assertSame($itemBefore, $this->fixtures->itemRow($item));
        Assert::assertSame($runBefore, $this->runRow($item));
        Assert::assertSame(1, $this->workflowEventCount($item));
        $event = \Yii::$app->db->createCommand(
            'SELECT event_type, actor_username, actor_role FROM workflow_events WHERE item_kind = :kind '
            . 'AND item_id = :id ORDER BY id DESC LIMIT 1', [':kind' => $item['kind'], ':id' => $item['id']]
        )->queryOne();
        Assert::assertSame('destination_removed', $event['event_type']);
        Assert::assertSame($this->prefix . 'staff', $event['actor_username']);
        Assert::assertSame('staff', $event['actor_role']);
    }

    private function runRow(array $item)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM item_flow_runs WHERE item_kind = :kind AND item_id = :id ORDER BY id DESC LIMIT 1',
            [':kind' => $item['kind'], ':id' => $item['id']]
        )->queryOne();
    }

    private function commitOuterTransaction()
    {
        $transaction = \Yii::$app->db->getTransaction();
        if ($transaction !== null && $transaction->isActive) {
            $transaction->commit();
        }
    }
}
