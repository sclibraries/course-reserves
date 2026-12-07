<?php

require_once __DIR__ . '/../_support/concurrency/Api116B1ConcurrencyCase.php';

use PHPUnit\Framework\Assert;

/**
 * C9: B commits a change after A's discovery and before A's locking reads. A validates fresh locking reads on its
 * first attempt and returns the current contract error or snapshot; discovery values are never reused.
 */
class Api116B1StaleViewCest extends Api116B1ConcurrencyCase
{
    public function testC9ChangedSubmissionOfferingReturnsCurrentMismatch(ConcurrencyTester $I)
    {
        $item = $this->item('c9-offering');
        $destinationId = $this->tracker->insertDestination($this->electronic('c9-offering-entry'));
        $this->tracker->insertPublicationState($item);
        $stateBefore = $this->stateRow($item);
        $result = $this->runAfterChange('c9-offering', 'attach_by_id', ['item' => $item, 'destination_id' => $destinationId], function () use ($item) {
            $this->moveSubmission($item, $this->otherOffering);
        });
        $this->assertStatus($result, 409, 'offering_mismatch');
        $this->assertHistory('c9-offering', $this->attempt(1));
        Assert::assertSame($stateBefore, $this->stateRow($item));
        Assert::assertSame([], $this->attachmentRows($item));
    }

    public function testC9ChangedItemIdentityReturnsCurrentUnresolved(ConcurrencyTester $I)
    {
        $item = $this->item('c9-identity');
        $instance = $this->instanceId();
        $this->setIdentity($item, $instance);
        $destinationId = $this->tracker->insertDestination($this->physical('c9-identity-physical', $instance));
        $result = $this->runAfterChange('c9-identity', 'attach_by_id', ['item' => $item, 'destination_id' => $destinationId], function () use ($item) {
            $this->setIdentity($item, $this->instanceId());
        });
        $this->assertStatus($result, 409, 'destination_unresolved');
        $this->assertHistory('c9-identity', $this->attempt(1));
        Assert::assertSame([], $this->attachmentRows($item));
    }

    public function testC9OwnerCommittedAfterDiscoveryReturnsItemAlreadyOwns(ConcurrencyTester $I)
    {
        $item = $this->item('c9-owner');
        $mine = $this->electronic('c9-owner-a');
        $theirs = $this->electronic('c9-owner-b');
        $winner = null;
        $result = $this->runAfterChange('c9-owner', 'register_owned', ['item' => $item, 'pointer' => $mine], function () use ($item, $theirs, &$winner) {
            $winner = $this->runOperation('c9-owner-winner', 'register_owned', ['item' => $item, 'pointer' => $theirs]);
        });
        $this->assertStatus($winner, 200);
        $this->assertStatus($result, 409, 'item_already_owns');
        Assert::assertSame([], $this->rowsForPointer($mine));
        Assert::assertSame((int)$winner['result']['body']['destination']['id'], (int)$this->rowsForPointer($theirs)[0]['id']);
        $this->assertHistory('c9-owner', $this->attempt(1));
        $this->assertHistory('c9-owner-winner', $this->attempt(1, ['dest']));
    }

    public function testC9AttachmentCommittedAfterDiscoveryReturnsItemAlreadyAttached(ConcurrencyTester $I)
    {
        $item = $this->item('c9-attached');
        $mine = $this->tracker->insertDestination($this->electronic('c9-attached-a'));
        $theirs = $this->tracker->insertDestination($this->electronic('c9-attached-b'));
        $result = $this->runAfterChange('c9-attached', 'attach_by_id', ['item' => $item, 'destination_id' => $mine], function () use ($item, $theirs) {
            $this->assertStatus($this->runOperation('c9-attached-winner', 'attach_by_id', [
                'item' => $item, 'destination_id' => $theirs,
            ]), 200);
        });
        $this->assertStatus($result, 409, 'item_already_attached');
        $rows = $this->attachmentRows($item);
        Assert::assertCount(1, $rows);
        Assert::assertSame((string)$theirs, $rows[0]['destination_id']);
        $this->assertHistory('c9-attached', $this->attempt(1));
        $this->assertHistory('c9-attached-winner', $this->attempt(1, ['attach']));
    }

    public function testC9ChangedResourceLinksMetadataAndFolderGiveTheCurrentSnapshot(ConcurrencyTester $I)
    {
        $item = $this->item('c9-content');
        $pointer = $this->electronic('c9-content-entry');
        $folderId = $this->folderFor($pointer);
        $result = $this->runAfterChange('c9-content', 'attach_by_pointer', ['item' => $item, 'pointer' => $pointer], function () use ($pointer, $folderId) {
            $this->changeContent($pointer, $folderId);
        });
        $this->assertStatus($result, 200);
        $this->assertCurrentContent($this->attachmentRows($item)[0], $pointer);
        $this->assertHistory('c9-content', $this->attempt(1, ['dest', 'attach']));
    }

    public function testAttachmentCommittedBeforeResourceEditGetsRefreshed(ConcurrencyTester $I)
    {
        $item = $this->item('refresh-attach-first');
        $pointer = $this->electronic('refresh-attach-first-entry');
        $destinationId = $this->tracker->insertDestination($pointer);
        $this->pauseAt('refresh-edit-first', 'refresh', [
            'resource_id' => $pointer['resource_id'],
            'external_note' => 'Synthetic edit after attachment',
        ], 'discovered');

        $attached = $this->runOperation('refresh-attach-first', 'attach_by_id', [
            'item' => $item,
            'destination_id' => $destinationId,
        ]);
        $this->assertStatus($attached, 200);
        $this->supervisor->release('refresh-edit-first', 'discovered', 1);
        $edited = $this->supervisor->complete('refresh-edit-first');
        $this->assertStatus($edited, 200);
        Assert::assertSame(
            'Synthetic edit after attachment',
            json_decode($this->attachmentRows($item)[0]['attached_snapshot_json'], true)['external_note']
        );
        $this->assertHistory('refresh-edit-first', array_merge(
            $this->attempt(1, [], false), ['before_commit:1', 'committed:1']
        ));
    }

    public function testResourceEditCommittedBeforeAttachmentIsInAttachedSnapshot(ConcurrencyTester $I)
    {
        $item = $this->item('refresh-edit-first');
        $pointer = $this->electronic('refresh-edit-first-entry');
        $destinationId = $this->tracker->insertDestination($pointer);
        $this->pauseAt('refresh-attach-second', 'attach_by_id', [
            'item' => $item,
            'destination_id' => $destinationId,
        ], 'discovered');

        $edited = $this->runOperation('refresh-edit-second', 'refresh', [
            'resource_id' => $pointer['resource_id'],
            'external_note' => 'Synthetic edit before attachment',
        ]);
        $this->assertStatus($edited, 200);
        $this->supervisor->release('refresh-attach-second', 'discovered', 1);
        $attached = $this->supervisor->complete('refresh-attach-second');
        $this->assertStatus($attached, 200);
        Assert::assertSame(
            'Synthetic edit before attachment',
            json_decode($this->attachmentRows($item)[0]['attached_snapshot_json'], true)['external_note']
        );
        $this->assertHistory('refresh-edit-second', array_merge(
            $this->attempt(1, [], false), ['before_commit:1', 'committed:1']
        ));
    }

    public function testResourceEditInvalidatesAResourceDependantAddedAfterDiscovery(ConcurrencyTester $I)
    {
        $pointer = $this->electronic('new-source-dependant');
        $label = 'resource-edit-new-dependant';
        $this->pauseAt($label, 'refresh', [
            'resource_id' => $pointer['resource_id'],
            'data' => ['name' => 'Synthetic source edit after discovery'],
        ], 'discovered');

        $item = $this->item('new-source-dependant-item');
        $this->tracker->insertPublicationState($item);
        $before = $this->stateRow($item);
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'source_resource_id' => (string)$pointer['resource_id'],
        ], ['id' => $item['id']])->execute();

        $this->supervisor->release($label, 'discovered', 1);
        $edited = $this->supervisor->complete($label);
        $this->assertStatus($edited, 200);
        $after = $this->stateRow($item);
        Assert::assertSame('pending', $after['pending_changes']);
        Assert::assertGreaterThan((int)$before['draft_revision'], (int)$after['draft_revision']);
        $this->assertHistory($label, $this->attempt(1));
    }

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
        $this->assertElectronicSnapshot(
            $this->attachmentRows($item)[0],
            $newPointer,
            $this->tracker->fixture()->electronicResourceName('growing-association')
        );
        Assert::assertSame(
            'Synthetic growth replay note',
            json_decode($this->attachmentRows($item)[0]['attached_snapshot_json'], true)['external_note']
        );
        $this->assertHistory($label, [
            'attempt_started:1', 'discovered:1', 'attempt_started:2', 'discovered:2', 'locked:2',
            'before_commit:2', 'committed:2',
        ]);
        $this->assertCourseLockFirst($label, $edited, [
            [$this->offering], [$this->offering, $newOffering],
        ]);
    }

    public function testResourceEditAcceptsAFolderCommittedAfterDiscovery(ConcurrencyTester $I)
    {
        $pointer = $this->electronic('current-folder-validation');
        $label = 'resource-edit-current-folder';
        $this->pauseAt($label, 'refresh', [
            'resource_id' => $pointer['resource_id'],
            'external_note' => 'Synthetic note with current folder',
        ], 'discovered');
        \Yii::$app->db->createCommand()->insert('folders', [
            'name' => 'Synthetic committed folder',
        ])->execute();
        $folderId = (int)\Yii::$app->db->getLastInsertID();
        $this->tracker->trackFolder($folderId);
        \Yii::$app->db->createCommand()->update('resources', ['folder_id' => $folderId], [
            'resource_id' => $pointer['resource_id'],
        ])->execute();

        $this->supervisor->release($label, 'discovered', 1);
        $edited = $this->supervisor->complete($label);
        $this->assertStatus($edited, 200);
        $resource = $this->row('resources', 'resource_id = :id', [':id' => $pointer['resource_id']]);
        Assert::assertSame('Synthetic note with current folder', $resource['external_note']);
        Assert::assertSame($folderId, (int)$resource['folder_id']);
        $this->assertHistory($label, $this->attempt(1));
    }

    public function testResourceEditResponseReadsCommittedLinksAndMetadata(ConcurrencyTester $I)
    {
        $pointer = $this->electronic('current-response-rows');
        $db = \Yii::$app->db;
        $link = $db->createCommand(
            'SELECT url, title, description, use_proxy, `order`, use_link_visibility, start_visibility, end_visibility '
            . 'FROM resource_links WHERE resource_id = :id ORDER BY `order` LIMIT 1',
            [':id' => $pointer['resource_id']]
        )->queryOne();
        $db->createCommand()->update('resource_links', ['order' => 1], [
            'resource_id' => $pointer['resource_id'], 'url' => $link['url'],
        ])->execute();
        $link['order'] = 1;
        $link['title'] = 'Synthetic committed response link';
        $label = 'resource-edit-current-response';
        $this->pauseAt($label, 'refresh', [
            'resource_id' => $pointer['resource_id'],
            'data' => [
                'external_note' => 'Synthetic response edit',
                'links' => [$link],
            ],
        ], 'discovered');
        $db->createCommand()->update('resource_links', ['title' => $link['title']], [
            'resource_id' => $pointer['resource_id'], 'url' => $link['url'],
        ])->execute();
        $db->createCommand()->update('resource_metadata', [
            'field_value' => 'Synthetic committed response metadata',
        ], ['resource_id' => $pointer['resource_id']])->execute();

        $this->supervisor->release($label, 'discovered', 1);
        $edited = $this->supervisor->complete($label);
        $this->assertStatus($edited, 200);
        Assert::assertSame($link['title'], $edited['result']['body']['links'][0]['title']);
        Assert::assertSame(
            'Synthetic committed response metadata',
            $edited['result']['body']['metadata'][0]['field_value']
        );
        $this->assertHistory($label, $this->attempt(1));
    }

    public function testC9NewPhysicalAmbiguityReturnsCurrentAmbiguous(ConcurrencyTester $I)
    {
        $item = $this->item('c9-ambiguous');
        $instance = $this->instanceId();
        $this->setIdentity($item, $instance);
        $destinationId = $this->tracker->insertDestination($this->physical('c9-ambiguous-one', $instance));
        $result = $this->runAfterChange('c9-ambiguous', 'attach_by_id', ['item' => $item, 'destination_id' => $destinationId], function () use ($instance) {
            $this->physical('c9-ambiguous-two', $instance);
        });
        $this->assertStatus($result, 409, 'destination_ambiguous');
        $this->assertHistory('c9-ambiguous', $this->attempt(1));
        Assert::assertSame([], $this->attachmentRows($item));
    }

    /** Nested: the caller's plain read fixed an old snapshot before B commits; the registry still uses current data. */
    public function testC9NestedCallerWithAnOldSnapshotStillGetsTheCurrentSnapshot(ConcurrencyTester $I)
    {
        $item = $this->item('c9-nested-content');
        $pointer = $this->electronic('c9-nested-content-entry');
        $folderId = $this->folderFor($pointer);
        $oldName = $this->tracker->fixture()->electronicResourceName('c9-nested-content-entry');
        $result = $this->runAfterChange('c9-nested-content', 'attach_by_pointer', [
            'item' => $item, 'pointer' => $pointer, 'nest' => 1,
            'caller_read' => ['sql' => 'SELECT name FROM resources WHERE resource_id = :id', 'params' => [':id' => $pointer['resource_id']]],
        ], function () use ($pointer, $folderId) {
            $this->changeContent($pointer, $folderId);
        });
        $this->assertStatus($result, 200);
        Assert::assertSame([$oldName, $oldName], [$result['result']['caller_read_before'], $result['result']['caller_read_after']]);
        $this->assertCurrentContent($this->attachmentRows($item)[0], $pointer);
        $this->assertHistory('c9-nested-content', $this->attempt(1, ['dest', 'attach'], false));
    }

    public function testC9NestedCallerWithAnOldSnapshotStillGetsTheCurrentOfferingMismatch(ConcurrencyTester $I)
    {
        $item = $this->item('c9-nested-offering');
        $destinationId = $this->tracker->insertDestination($this->electronic('c9-nested-offering-entry'));
        $result = $this->runAfterChange('c9-nested-offering', 'attach_by_id', [
            'item' => $item, 'destination_id' => $destinationId, 'nest' => 1,
            'caller_read' => [
                'sql' => 'SELECT offering_id FROM faculty_submissions WHERE submission_id = :id',
                'params' => [':id' => $item['submission_id']],
            ],
        ], function () use ($item) {
            $this->moveSubmission($item, $this->otherOffering);
        });
        $this->assertStatus($result, 409, 'offering_mismatch');
        $stale = (string)$this->offering;
        Assert::assertSame([$stale, $stale], [(string)$result['result']['caller_read_before'], (string)$result['result']['caller_read_after']]);
        Assert::assertSame([], $this->attachmentRows($item));
        $this->assertHistory('c9-nested-offering', $this->attempt(1, [], false));
    }

    /** A waits after discovery (plain reads only, no locks held), B's change commits, then A runs to its result. */
    private function runAfterChange($label, $operation, array $payload, callable $change)
    {
        $this->pauseAt($label, $operation, $payload, 'discovered');
        call_user_func($change);
        $this->supervisor->release($label, 'discovered', 1);
        return $this->supervisor->complete($label);
    }

    private function moveSubmission(array $item, $offeringId)
    {
        \Yii::$app->db->createCommand()->update('faculty_submissions', ['offering_id' => $offeringId], [
            'submission_id' => $item['submission_id'],
        ])->execute();
    }

    private function folderFor(array $pointer)
    {
        \Yii::$app->db->createCommand()->insert('folders', ['name' => 'Synthetic folder before change'])->execute();
        $folderId = (int)\Yii::$app->db->getLastInsertID();
        $this->tracker->trackFolder($folderId);
        \Yii::$app->db->createCommand()->update('resources', ['folder_id' => $folderId], [
            'resource_id' => $pointer['resource_id'],
        ])->execute();
        return $folderId;
    }

    private function changeContent(array $pointer, $folderId)
    {
        $db = \Yii::$app->db;
        $where = ['resource_id' => $pointer['resource_id']];
        $db->createCommand()->update('resources', [
            'name' => 'Synthetic changed live name', 'description' => 'Synthetic changed live description',
        ], $where)->execute();
        $db->createCommand()->update('resource_metadata', ['field_value' => 'Synthetic changed public metadata'], $where)->execute();
        $db->createCommand()->update('resource_links', ['title' => 'Synthetic changed public link'], $where)->execute();
        $db->createCommand()->update('folders', ['name' => 'Synthetic folder after change'], ['folder_id' => $folderId])->execute();
    }

    private function assertCurrentContent(array $attachment, array $pointer)
    {
        $this->assertElectronicSnapshot($attachment, $pointer, 'Synthetic changed live name');
        $snapshot = json_decode($attachment['attached_snapshot_json'], true);
        Assert::assertSame('Synthetic changed live description', $snapshot['description']);
        Assert::assertSame('Synthetic changed public metadata', $snapshot['metadata'][0]['field_value']);
        Assert::assertSame('Synthetic changed public link', $snapshot['links'][0]['title']);
        Assert::assertSame('Synthetic folder after change', $snapshot['folder_name']);
    }
}
