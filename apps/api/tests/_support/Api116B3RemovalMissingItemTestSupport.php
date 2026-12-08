<?php

use PHPUnit\Framework\Assert;
use app\services\PublicationDestinationRegistry;

/** Removal cases for stale polymorphic owner and attachment keys. */
trait Api116B3RemovalMissingItemTestSupport
{
    public function testMissingAttachmentIsDetachedAndSurvivingOwnerIsReset(FunctionalTester $I)
    {
        $missing = $this->newItem('missing-attachment', $this->offering, 'new');
        $owner = $this->newItem('surviving-owner', $this->offering, 'reuse');
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'missing-attachment');
        $destinationId = $this->registerRemovalOwner($owner, $pointer);
        $this->assertSuccess((new PublicationDestinationRegistry())->attach($missing, $destinationId));
        $before = $this->seedState($owner);
        $ownerBefore = $this->fixtures->itemRow($owner);
        $runId = $this->fixtures->createFinishedRun($owner, 'missing-attachment-owner');
        $runBefore = $this->runRow($owner);
        Assert::assertSame($runId, (int)$runBefore['id']);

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

    public function testMissingOwnerIsRetiredAndSurvivingAttachmentIsReset(FunctionalTester $I)
    {
        $owner = $this->newItem('missing-owner', $this->offering, 'new');
        $attached = $this->newItem('surviving-attachment', $this->offering, 'reuse');
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'missing-owner');
        $destinationId = $this->registerRemovalOwner($owner, $pointer);
        $this->assertSuccess((new PublicationDestinationRegistry())->attach($attached, $destinationId));
        $ownerState = $this->seedState($owner);
        $ownerEvents = $this->eventsFor($owner);
        $attachedState = $this->seedState($attached);
        $attachedBefore = $this->fixtures->itemRow($attached);
        $runId = $this->fixtures->createFinishedRun($attached, 'surviving-attachment');
        $runBefore = $this->runRow($attached);
        Assert::assertSame($runId, (int)$runBefore['id']);

        \Yii::$app->db->createCommand()->delete('submission_new_resources', ['id' => $owner['id']])->execute();
        Assert::assertFalse($this->fixtures->itemRow($owner));

        $this->request($I, 'POST', 'course/unlink-resource', [
            'courseResourceId' => $pointer['course_resource_id'],
        ]);
        $I->seeResponseCodeIs(200);

        Assert::assertSame($ownerState, $this->stateRow($owner));
        Assert::assertSame($ownerEvents, $this->eventsFor($owner));
        $destination = $this->destinationRow($destinationId);
        Assert::assertNotNull($destination['retired_at']);
        Assert::assertNull($destination['owner_live']);
        $this->assertReset($attached, $attachedState, $attachedBefore, $runBefore);
    }

    private function eventsFor(array $item)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM workflow_events WHERE item_kind = :kind AND item_id = :id ORDER BY id',
            [':kind' => $item['kind'], ':id' => $item['id']]
        )->queryAll();
    }
}
