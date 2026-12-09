<?php

require_once __DIR__ . '/../_support/concurrency/Api116B1ConcurrencyCase.php';

use PHPUnit\Framework\Assert;

/** Completes the B1 unlink/relink and shared-resource delete/edit race cases. */
class Api116B3c3d2RaceCasesCest extends Api116B1ConcurrencyCase
{
    private $prefix;

    public function _before(ConcurrencyTester $I)
    {
        parent::_before($I);
        $this->prefix = 'test-api116b3c3d2-' . substr(md5(uniqid('', true)), 0, 8) . '-';
    }

    public function _after(ConcurrencyTester $I)
    {
        $this->supervisor->stopAll();
        $listing = $this->listingForTargetOffering();
        $db = \Yii::$app->db;
        $db->createCommand()->delete('course_offerings', [
            'folio_course_id' => $listing['courseListingId'],
        ])->execute();
        $db->createCommand()->delete('courses', [
            'course_number' => $listing['courseNumber'],
        ])->execute();
        parent::_after($I);
    }

    /**
     * @example {"order":"unlink_first"}
     * @example {"order":"relink_first"}
     */
    public function unlinkAndNumericRelinkEndInTheLastCommittedState(ConcurrencyTester $I, \Codeception\Example $example)
    {
        $item = $this->item('unlink-relink-' . $example['order'], $this->offering);
        $listing = $this->listingForTargetOffering();
        $unlinkActor = ['username' => $this->prefix . 'unlink', 'role' => 'staff'];
        $relinkActor = ['username' => $this->prefix . 'relink', 'role' => 'staff'];
        \Yii::$app->db->createCommand()->update('faculty_submissions', [
            'course_code' => $listing['courseNumber'],
            'term_code' => 'Fall 2027',
            'section' => '01',
            'roster_term_id' => null,
            'folio_course_listing_id' => $this->prefix . 'folio-main',
            'link_state' => 'linked',
        ], ['submission_id' => $item['submission_id']])->execute();

        $operations = [
            'unlink' => ['shared_unlink', [
                'uuid' => $item['uuid'], 'reason' => 'Synthetic concurrent unlink', 'actor' => $unlinkActor,
            ]],
            'relink' => ['shared_course_relink', [
                'submission_id' => $item['submission_id'], 'listing' => $listing, 'identity' => $relinkActor,
            ]],
        ];
        $first = $example['order'] === 'unlink_first' ? 'unlink' : 'relink';
        $second = $first === 'unlink' ? 'relink' : 'unlink';
        $labels = [
            $first => 'b3d2-' . $example['order'] . '-first',
            $second => 'b3d2-' . $example['order'] . '-second',
        ];

        $this->startOperation($labels[$first], $operations[$first][0], $operations[$first][1] + [
            'pause_after' => 'offering_locked',
        ]);
        $locked = $this->supervisor->awaitPhase($labels[$first], 'locked', 1);
        Assert::assertRegExp('/FROM `?course_offerings`?.*FOR UPDATE/i', $locked['context']['sql']);
        $this->startOperation($labels[$second], $operations[$second][0], $operations[$second][1]);
        $this->awaitWorkerQuery($labels[$second], '/FROM `?course_offerings`?.*FOR UPDATE/i');
        $this->assertContended($this->lockProbe('offering', $this->offering));
        $this->supervisor->release($labels[$first], 'locked', 1);

        $firstResult = $this->supervisor->complete($labels[$first]);
        $secondResult = $this->supervisor->complete($labels[$second]);
        foreach ([$firstResult, $secondResult] as $result) {
            Assert::assertTrue($result['ok'], json_encode($result));
            Assert::assertNotContains(1062, $result['sql_failures']);
            Assert::assertNotContains(1213, $result['sql_failures']);
            Assert::assertSame(200, $result['result']['status']);
        }

        $submission = \Yii::$app->db->createCommand(
            'SELECT link_state, offering_id, folio_course_listing_id FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $item['submission_id']]
        )->queryOne();
        if ($example['order'] === 'unlink_first') {
            Assert::assertSame('linked', $submission['link_state']);
            $targetOfferingId = \Yii::$app->db->createCommand(
                'SELECT offering_id FROM course_offerings WHERE folio_course_id = :id',
                [':id' => $listing['courseListingId']]
            )->queryScalar();
            Assert::assertNotFalse($targetOfferingId);
            Assert::assertSame((string)$targetOfferingId, $submission['offering_id']);
            Assert::assertSame($listing['courseListingId'], $submission['folio_course_listing_id']);
        } else {
            Assert::assertSame('needs_linking', $submission['link_state']);
            Assert::assertNull($submission['offering_id']);
            Assert::assertNull($submission['folio_course_listing_id']);
        }
        $this->assertEvent($item['submission_id'], $unlinkActor['username'], 'unlinked');
        $this->assertEvent($item['submission_id'], $relinkActor['username'], 'linked');
    }

    /**
     * @example {"order":"delete_first"}
     * @example {"order":"edit_first"}
     */
    public function sharedResourceDeleteAndEditSerialize(ConcurrencyTester $I, \Codeception\Example $example)
    {
        $setup = $this->sharedResourceWithAttachments($example['order']);
        $deleteActor = ['username' => $this->prefix . 'delete', 'role' => 'staff'];
        $operations = [
            'delete' => ['shared_resource_delete', [
                'resource_id' => $setup['resource_id'], 'actor' => $deleteActor,
            ]],
            'edit' => ['shared_resource_edit', [
                'resource_id' => $setup['resource_id'],
                'data' => ['name' => $this->prefix . 'edited'],
            ]],
        ];
        $first = $example['order'] === 'delete_first' ? 'delete' : 'edit';
        $second = $first === 'delete' ? 'edit' : 'delete';
        $labels = [
            $first => 'b3d2-resource-' . $example['order'] . '-first',
            $second => 'b3d2-resource-' . $example['order'] . '-second',
        ];

        $this->startOperation($labels[$first], $operations[$first][0], $operations[$first][1] + [
            'pause_after' => 'resource_locked',
        ]);
        $locked = $this->supervisor->awaitPhase($labels[$first], 'locked', 1);
        Assert::assertRegExp('/SELECT \* FROM resources WHERE resource_id = .*FOR UPDATE/i', $locked['context']['sql']);
        $this->startOperation($labels[$second], $operations[$second][0], $operations[$second][1]);
        $this->awaitWorkerQuery($labels[$second], '/FROM `?course_offerings`?.*FOR UPDATE/i');
        $this->assertContended($this->lockProbe('offering', $this->offering));
        $this->assertContended($this->lockProbe('offering', $this->otherOffering));
        $this->supervisor->release($labels[$first], 'locked', 1);

        $firstResult = $this->supervisor->complete($labels[$first]);
        $secondResult = $this->supervisor->complete($labels[$second]);
        Assert::assertTrue($firstResult['ok'], json_encode($firstResult));
        Assert::assertTrue($secondResult['ok'], json_encode($secondResult));
        foreach ([$firstResult, $secondResult] as $result) {
            Assert::assertNotContains(1062, $result['sql_failures']);
            Assert::assertNotContains(1213, $result['sql_failures']);
        }

        $editResult = $example['order'] === 'edit_first' ? $firstResult : $secondResult;
        $deleteResult = $example['order'] === 'delete_first' ? $firstResult : $secondResult;
        Assert::assertTrue($deleteResult['result']);
        if ($example['order'] === 'delete_first') {
            Assert::assertSame(404, $editResult['result']['status']);
        } else {
            Assert::assertSame(200, $editResult['result']['status']);
            Assert::assertSame($this->prefix . 'edited', $editResult['result']['resource_name']);
            $updates = array_values(array_filter($editResult['queries'], function ($sql) {
                return preg_match('/^UPDATE `?publication_attachments`?/i', $sql);
            }));
            Assert::assertCount(2, $updates);
            foreach ($setup['attachment_ids'] as $attachmentId) {
                $matching = array_filter($updates, function ($sql) use ($attachmentId) {
                    return preg_match('/WHERE `?id`?\s*=\s*' . (int)$attachmentId . '\b/i', $sql);
                });
                Assert::assertCount(1, $matching);
                $snapshot = json_decode(\Yii::$app->db->createCommand(
                    'SELECT attached_snapshot_json FROM publication_attachments WHERE id = :id',
                    [':id' => $attachmentId]
                )->queryScalar(), true);
                Assert::assertSame($this->prefix . 'edited', $snapshot['name']);
            }
        }

        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM resources WHERE resource_id = :id', [':id' => $setup['resource_id']]
        )->queryScalar());
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE resource_id = :id', [':id' => $setup['resource_id']]
        )->queryScalar());
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM publication_attachments WHERE id IN (:first, :second) AND live = 1',
            [':first' => $setup['attachment_ids'][0], ':second' => $setup['attachment_ids'][1]]
        )->queryScalar());
    }

    private function sharedResourceWithAttachments($suffix)
    {
        $pointer = $this->electronic('delete-edit-' . $suffix, $this->offering);
        $db = \Yii::$app->db;
        $db->createCommand()->insert('course_resources', [
            'offering_id' => $this->otherOffering,
            'resource_id' => $pointer['resource_id'],
            'order' => 12,
        ])->execute();
        $secondPointer = [
            'destination_kind' => 'electronic',
            'offering_id' => $this->otherOffering,
            'course_resource_id' => (int)$db->getLastInsertID(),
            'resource_id' => $pointer['resource_id'],
        ];
        $this->tracker->fixture()->trackCourseResource($secondPointer['course_resource_id']);
        $this->tracker->trackPointer($secondPointer);

        $items = [
            $this->item('delete-edit-' . $suffix . '-main', $this->offering),
            $this->item('delete-edit-' . $suffix . '-other', $this->otherOffering),
        ];
        foreach ($items as $item) {
            $this->tracker->fixture()->setMarkers($item, [
                'source_resource_id' => (string)$pointer['resource_id'],
            ]);
        }
        $destinations = [
            $this->tracker->insertDestination($pointer),
            $this->tracker->insertDestination($secondPointer),
        ];
        $attachments = [];
        foreach ($items as $index => $item) {
            $attachments[] = $this->tracker->insertAttachment(
                $destinations[$index], $item, ['name' => 'Synthetic stale snapshot ' . $index]
            );
        }
        return [
            'resource_id' => $pointer['resource_id'],
            'attachment_ids' => $attachments,
        ];
    }

    private function listingForTargetOffering()
    {
        $listingId = $this->prefix . 'listing-relink';
        return [
            'id' => $listingId,
            'courseListingId' => $listingId,
            'courseNumber' => $this->prefix . 'RACE-relink',
            'name' => 'Synthetic target course',
            'departmentId' => $this->prefix . 'department',
            'departmentObject' => ['name' => 'Synthetic Department'],
            'courseListingObject' => [
                'termId' => $this->prefix . 'term-relink',
                'termObject' => ['name' => 'Fall 2027'],
                'locationId' => $this->prefix . 'location',
                'locationObject' => ['name' => 'Synthetic Location'],
            ],
            'sectionName' => '01',
        ];
    }

    private function assertEvent($submissionId, $actor, $eventType)
    {
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE submission_id = :id AND actor_username = :actor '
                . 'AND event_type = :event',
            [':id' => $submissionId, ':actor' => $actor, ':event' => $eventType]
        )->queryScalar());
    }

    private function awaitWorkerQuery($label, $pattern)
    {
        $deadline = microtime(true) + 8.0;
        while (microtime(true) < $deadline) {
            $thread = \Yii::$app->db->createCommand(
                'SELECT COMMAND, TIME_MS, INFO FROM information_schema.PROCESSLIST WHERE ID = :id',
                [':id' => $this->connections[$label]]
            )->queryOne();
            if ($thread && $thread['COMMAND'] === 'Query' && preg_match($pattern, (string)$thread['INFO'])) {
                return;
            }
            usleep(50000);
        }
        Assert::fail($label . ' did not block on ' . $pattern . ': ' . json_encode($thread));
    }
}
