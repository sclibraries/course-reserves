<?php

require_once __DIR__ . '/../_support/concurrency/Api116B1ConcurrencyCase.php';

use PHPUnit\Framework\Assert;

/** Current locking reads keep course and physical cleanup protections visible after an offering wait. */
class Api116B3RemovalConcurrencyCest extends Api116B1ConcurrencyCase
{
    public function testUnlinkReplaysWhenItemIsAttachedAfterDiscovery(ConcurrencyTester $I)
    {
        $pointer = $this->electronic('b3-attach-after-discovery');
        $destinationId = $this->tracker->insertDestination($pointer);
        $this->pauseAt('b3-remove-after-discovery', 'remove_course_resource', [
            'course_resource_id' => $pointer['course_resource_id'],
            'actor' => ['username' => 'test-api116b3-staff', 'role' => 'staff'],
        ], 'discovered');

        $item = $this->item('b3-item-after-discovery');
        $this->tracker->insertPublicationState($item);
        $stateBefore = $this->stateRow($item);
        $attached = $this->runOperation('b3-attach-after-discovery', 'attach_by_id', [
            'item' => $item,
            'destination_id' => $destinationId,
        ]);
        $this->assertStatus($attached, 200);

        $this->supervisor->release('b3-remove-after-discovery', 'discovered', 1);
        $removed = $this->supervisor->complete('b3-remove-after-discovery');

        Assert::assertTrue($removed['ok'], json_encode($removed));
        Assert::assertSame(true, $removed['result']['success'] ?? false);
        $state = $this->stateRow($item);
        Assert::assertSame('pending', $state['state']);
        Assert::assertSame((int)$stateBefore['draft_revision'] + 1, (int)$state['draft_revision']);
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE item_kind = :kind AND item_id = :id',
            [':kind' => $item['kind'], ':id' => $item['id']]
        )->queryScalar());
        Assert::assertSame('destination_removed', (string)\Yii::$app->db->createCommand(
            'SELECT event_type FROM workflow_events WHERE item_kind = :kind AND item_id = :id',
            [':kind' => $item['kind'], ':id' => $item['id']]
        )->queryScalar());
        $attempts = [];
        $lastCallId = null;
        foreach ($this->supervisor->history('b3-remove-after-discovery') as $frame) {
            if ($frame['phase'] === 'attempt_started') {
                $callId = $frame['context']['call_id'] ?? null;
                if ($callId === $lastCallId) {
                    continue;
                }
                $lastCallId = $callId;
                $attempts[] = (int)$frame['attempt'];
            }
        }
        Assert::assertSame([1, 2], $attempts);
        Assert::assertNotNull($this->destinationRow($destinationId)['retired_at']);
        $attachments = $this->attachmentRows($item);
        Assert::assertCount(1, $attachments);
        Assert::assertNull($attachments[0]['live']);
        Assert::assertNotNull($attachments[0]['detached_at']);
    }

    public function testCourseDeleteSeesOwnerPublishedAfterDiscovery(ConcurrencyTester $I)
    {
        $owner = $this->item('b3-course-owner');
        $pointer = $this->electronic('b3-course-entry');
        $this->tracker->insertPublicationState($owner);
        $stateBefore = $this->stateRow($owner);
        $courseId = (int)\Yii::$app->db->createCommand(
            'SELECT course_id FROM course_offerings WHERE offering_id = :id', [':id' => $this->offering]
        )->queryScalar();

        $this->pauseAt('b3-course-delete', 'delete_course', ['course_id' => $courseId], 'discovered');
        $published = $this->runOperation('b3-publish-owner', 'register_owned', [
            'item' => $owner, 'pointer' => $pointer,
        ]);
        $this->assertStatus($published, 200);
        $destinationId = (int)$published['result']['body']['destination']['id'];
        Assert::assertGreaterThan(0, $destinationId);
        $this->tracker->trackDestination($destinationId);
        $this->supervisor->release('b3-course-delete', 'discovered', 1);
        $deleted = $this->supervisor->complete('b3-course-delete');

        Assert::assertTrue($deleted['ok'], json_encode($deleted));
        Assert::assertFalse($deleted['result']);
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM courses WHERE course_id = :id', [':id' => $courseId]
        )->queryScalar());
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_offerings WHERE course_id = :id AND offering_id = :offering',
            [':id' => $courseId, ':offering' => $this->offering]
        )->queryScalar());
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE course_resource_id = :id',
            [':id' => $pointer['course_resource_id']]
        )->queryScalar());
        $destination = $this->destinationRow($destinationId);
        Assert::assertSame('1', (string)$destination['owner_live']);
        Assert::assertNull($destination['retired_at']);
        Assert::assertSame($stateBefore, $this->stateRow($owner));
        $this->assertHistory('b3-course-delete', ['attempt_started:1', 'discovered:1', 'locked:1']);
    }

    public function testPhysicalCleanupKeepsProtectionCommittedWhileWaiting(ConcurrencyTester $I)
    {
        $item = $this->item('b3-cleanup-protection');
        $target = $this->physical('b3-cleanup-target', $this->instanceId());
        $present = $this->physical('b3-cleanup-present', $this->instanceId());
        $destinationId = $this->tracker->insertDestination($target);
        $this->tracker->insertPublicationState($item);
        $targetExternalId = (string)\Yii::$app->db->createCommand(
            'SELECT external_resource_id FROM physical_resource_references WHERE reference_id = :id',
            [':id' => $target['physical_reference_id']]
        )->queryScalar();
        $presentExternalId = (string)\Yii::$app->db->createCommand(
            'SELECT external_resource_id FROM physical_resource_references WHERE reference_id = :id',
            [':id' => $present['physical_reference_id']]
        )->queryScalar();

        $this->pauseAt('b3-cleanup', 'physical_cleanup', [
            'offering_id' => $this->offering,
            'folio_resource_ids' => [$presentExternalId],
            'actor' => ['username' => 'test-api116b3-staff', 'role' => 'staff'],
        ], 'discovered');
        \Yii::$app->db->createCommand()->update('submission_publication_state', [
            'published_destination_json' => json_encode([
                'kind' => 'physical', 'physical_reference_id' => (string)$target['physical_reference_id'],
            ]),
            'published_snapshot' => json_encode([
                'kind' => 'physical', 'reference' => ['reference_id' => (string)$target['physical_reference_id']],
            ]),
        ], ['item_kind' => $item['kind'], 'item_id' => $item['id']])->execute();
        $protectedState = $this->stateRow($item);
        $destinationBefore = $this->destinationRow($destinationId);
        $this->supervisor->release('b3-cleanup', 'discovered', 1);
        $cleaned = $this->supervisor->complete('b3-cleanup');

        Assert::assertTrue($cleaned['ok'], json_encode($cleaned));
        Assert::assertSame(0, (int)$cleaned['result']);
        Assert::assertSame($targetExternalId, (string)\Yii::$app->db->createCommand(
            'SELECT external_resource_id FROM physical_resource_references WHERE reference_id = :id',
            [':id' => $target['physical_reference_id']]
        )->queryScalar());
        Assert::assertSame($destinationBefore, $this->destinationRow($destinationId));
        Assert::assertSame($protectedState, $this->stateRow($item));
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM physical_resource_references WHERE external_resource_id = :id',
            [':id' => $presentExternalId]
        )->queryScalar());
        $this->assertHistory('b3-cleanup', ['attempt_started:1', 'discovered:1', 'locked:1']);
    }
}
