<?php

use PHPUnit\Framework\Assert;

trait Api116B1StaleViewCases
{
    public function testResourceEditRetriesWhenItsOfferingSetGrowsAfterDiscovery(ConcurrencyTester $I)
    {
        $pointer = $this->electronic('growing-association');
        $newOffering = $this->tracker->fixture()->createOffering('growth-during-discovery');
        $item = $this->item('growth-attached-item', $newOffering);
        $label = 'resource-edit-offering-growth';
        $this->pauseAt($label, 'refresh', [
            'resource_id' => $pointer['resource_id'],
            'external_note' => 'Synthetic growth replay note',
        ], 'discovered');
        \Yii::$app->db->createCommand()->insert('course_resources', [
            'offering_id' => $newOffering,
            'resource_id' => $pointer['resource_id'],
            'order' => 17,
        ])->execute();
        $courseResourceId = (int)\Yii::$app->db->getLastInsertID();
        $this->tracker->fixture()->trackCourseResource($courseResourceId);
        $newPointer = array_merge($pointer, [
            'course_resource_id' => $courseResourceId,
            'offering_id' => $newOffering,
        ]);
        $destinationId = $this->tracker->insertDestination($newPointer);
        $this->tracker->insertAttachment($destinationId, $item, ['name' => 'Synthetic old growth snapshot']);

        $this->supervisor->release($label, 'discovered', 1);
        $edited = $this->supervisor->complete($label);
        $this->assertStatus($edited, 200);
        $attachment = $this->attachmentRows($item)[0];
        $this->assertElectronicSnapshot(
            $attachment,
            $newPointer,
            $this->tracker->fixture()->electronicResourceName('growing-association')
        );
        Assert::assertSame(
            'Synthetic growth replay note',
            json_decode($attachment['attached_snapshot_json'], true)['external_note']
        );
        $this->assertHistory($label, [
            'attempt_started:1', 'discovered:1', 'attempt_started:2', 'discovered:2', 'locked:2',
            'before_commit:2', 'committed:2',
        ]);
        $this->assertCourseLockFirst($label, $edited, [[$this->offering], [$this->offering, $newOffering]]);
    }

    public function testFolderRenameRetriesWhenFallbackAssociationGrowsAfterDiscovery(ConcurrencyTester $I)
    {
        $pointer = $this->electronic('folder-rename-growth');
        $folderId = $this->folderFor($pointer);
        $firstItem = $this->item('folder-rename-first-item');
        $firstDestination = $this->tracker->insertDestination($pointer);
        $this->tracker->insertAttachment($firstDestination, $firstItem, ['folder_name' => 'Synthetic old folder']);
        $label = 'folder-rename-offering-growth';
        $this->pauseAt($label, 'folder_rename', [
            'folder_id' => $folderId,
            'name' => 'Synthetic renamed folder',
        ], 'discovered');

        \Yii::$app->db->createCommand()->insert('course_resources', [
            'offering_id' => $this->otherOffering,
            'resource_id' => $pointer['resource_id'],
            'order' => 19,
        ])->execute();
        $courseResourceId = (int)\Yii::$app->db->getLastInsertID();
        $this->tracker->fixture()->trackCourseResource($courseResourceId);
        $otherPointer = array_merge($pointer, [
            'course_resource_id' => $courseResourceId,
            'offering_id' => $this->otherOffering,
        ]);
        $otherItem = $this->item('folder-rename-other-item', $this->otherOffering);
        $otherDestination = $this->tracker->insertDestination($otherPointer);
        $this->tracker->insertAttachment($otherDestination, $otherItem, ['folder_name' => 'Synthetic old folder']);

        $this->supervisor->release($label, 'discovered', 1);
        $renamed = $this->supervisor->complete($label);
        $this->assertStatus($renamed, 200);
        foreach ([$firstItem, $otherItem] as $item) {
            Assert::assertSame(
                'Synthetic renamed folder',
                json_decode($this->attachmentRows($item)[0]['attached_snapshot_json'], true)['folder_name']
            );
        }
        $this->assertHistory($label, [
            'attempt_started:1', 'discovered:1', 'attempt_started:2', 'discovered:2', 'locked:2',
            'before_commit:2', 'committed:2',
        ]);
        $this->assertCourseLockFirst($label, $renamed, [[$this->offering], [$this->offering, $this->otherOffering]]);
    }
}
