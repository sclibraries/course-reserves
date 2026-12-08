<?php

require_once __DIR__ . '/../_support/concurrency/Api116B1ConcurrencyCase.php';

use PHPUnit\Framework\Assert;

class Api119A3SharedRowWritersCest extends Api116B1ConcurrencyCase
{
    private $prefix;
    private $flowIds = [];
    private $materialTypeId;
    private $savedMaterialMappings;

    public function _before(ConcurrencyTester $I)
    {
        parent::_before($I);
        $this->prefix = 'test-api119a3-' . substr(md5(uniqid('', true)), 0, 8) . '-';
    }

    public function _after(ConcurrencyTester $I)
    {
        $this->supervisor->stopAll();
        $db = \Yii::$app->db;
        if ($this->materialTypeId) {
            $db->createCommand()->delete('material_type_flows', ['material_type_id' => $this->materialTypeId])->execute();
            foreach ($this->savedMaterialMappings ?: [] as $row) {
                $db->createCommand()->insert('material_type_flows', $row)->execute();
            }
        }
        $db->createCommand('DELETE FROM workflow_events WHERE actor_username LIKE :prefix', [
            ':prefix' => $this->prefix . '%',
        ])->execute();
        foreach ($this->flowIds as $flowId) {
            $db->createCommand()->delete('item_flow_runs', ['flow_id' => $flowId])->execute();
            $db->createCommand()->delete('flow_versions', ['flow_id' => $flowId])->execute();
            $db->createCommand()->delete('flows', ['id' => $flowId])->execute();
        }
        $db->createCommand(
            'DELETE FROM course_offerings WHERE folio_course_id LIKE :prefix',
            [':prefix' => $this->prefix . 'listing-uuid-link-%']
        )->execute();
        $db->createCommand(
            'DELETE FROM courses WHERE course_number LIKE :prefix',
            [':prefix' => $this->prefix . 'RACE-%']
        )->execute();
        parent::_after($I);
    }

    public function resourceDeletionTakesOfferingLockBeforeRegistryAttach(ConcurrencyTester $I)
    {
        $item = $this->item('source-delete-race');
        $pointer = $this->electronic('source-delete-race');
        $this->tracker->fixture()->setMarkers($item, [
            'source_resource_id' => (string)$pointer['resource_id'],
        ]);
        $destinationId = $this->tracker->insertDestination($pointer);

        $this->startOperation('a3-delete', 'shared_resource_delete', [
            'resource_id' => $pointer['resource_id'],
            'actor' => ['username' => $this->prefix . 'staff', 'role' => 'staff'],
            'pause_after' => 'resource_locked',
        ]);
        $locked = $this->supervisor->awaitPhase('a3-delete', 'locked', 1);
        Assert::assertRegExp('/FROM resources/', $locked['context']['sql']);
        $this->startOperation('a3-attach', 'shared_attach', [
            'item' => $item,
            'destination_id' => $destinationId,
        ]);
        $this->awaitWorkerQuery('a3-attach', '/FROM `?course_offerings`?.*FOR UPDATE/i');
        Assert::assertSame('contended', $this->lockProbe('offering', $this->offering)['outcome']);
        $this->supervisor->release('a3-delete', 'locked', 1);

        $deleted = $this->supervisor->complete('a3-delete');
        $attached = $this->supervisor->complete('a3-attach');
        Assert::assertNotContains(1213, $deleted['sql_failures'], 'Offering-first removal must avoid the lock cycle.');
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM resources WHERE resource_id = :id', [':id' => $pointer['resource_id']]
        )->queryScalar());
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE resource_id = :id', [':id' => $pointer['resource_id']]
        )->queryScalar());
        $destination = \Yii::$app->db->createCommand(
            'SELECT course_resource_id, retired_at FROM publication_destinations WHERE id = :id',
            [':id' => $destinationId]
        )->queryOne();
        Assert::assertNull($destination['course_resource_id']);
        Assert::assertNotNull($destination['retired_at']);
        $attachments = (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM publication_attachments WHERE destination_id = :id AND live = 1',
            [':id' => $destinationId]
        )->queryScalar();
        Assert::assertSame(409, $attached['result']['status']);
        Assert::assertSame('destination_retired', $attached['result']['body']['error_code']);
        Assert::assertSame(0, $attachments);
    }

    public function unlinkTakesOfferingLockBeforeRegistryAttach(ConcurrencyTester $I)
    {
        $item = $this->item('unlink-attach-race');
        $pointer = $this->electronic('unlink-attach-race');
        $destinationId = $this->tracker->insertDestination($pointer);

        $this->startOperation('a3-unlink-attach', 'shared_attach', [
            'item' => ['kind' => $item['kind'], 'id' => $item['id']],
            'destination_id' => $destinationId,
            'pause_after' => 'destination_locked',
        ]);
        $locked = $this->supervisor->awaitPhase('a3-unlink-attach', 'locked', 1);
        Assert::assertRegExp('/publication_destinations/', $locked['context']['sql']);
        $this->startOperation('a3-unlink', 'shared_unlink', [
            'uuid' => $item['uuid'],
            'reason' => 'Synthetic unlink versus attach',
            'actor' => ['username' => $this->prefix . 'staff', 'role' => 'staff'],
        ]);
        $this->awaitWorkerQuery('a3-unlink', '/FROM `?course_offerings`?.*FOR UPDATE/i');
        $this->assertContended($this->lockProbe('offering', $this->offering));
        $this->supervisor->release('a3-unlink-attach', 'locked', 1);

        $attached = $this->supervisor->complete('a3-unlink-attach');
        $unlinked = $this->supervisor->complete('a3-unlink');

        Assert::assertTrue($attached['ok'], json_encode($attached));
        Assert::assertTrue($unlinked['ok'], json_encode($unlinked));
        Assert::assertSame(200, $attached['result']['status']);
        Assert::assertSame(409, $unlinked['result']['status']);
        Assert::assertSame('items_published', $unlinked['result']['body']['error_code']);
        Assert::assertNotContains(1213, $attached['sql_failures']);
        Assert::assertNotContains(1213, $unlinked['sql_failures']);
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM publication_attachments WHERE destination_id = :id AND live = 1',
            [':id' => $destinationId]
        )->queryScalar());
        Assert::assertSame('linked', \Yii::$app->db->createCommand(
            'SELECT link_state FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $item['submission_id']]
        )->queryScalar());
    }

    public function unlinkReadsMarkersCommittedWhileWaitingForOffering(ConcurrencyTester $I)
    {
        $item = $this->item('unlink-marker-current-read');
        $pointer = $this->electronic('unlink-marker-current-read');
        $destinationId = $this->tracker->insertDestination($pointer);

        $this->startOperation('a3-marker-attach', 'shared_attach', [
            'item' => ['kind' => $item['kind'], 'id' => $item['id']],
            'destination_id' => $destinationId,
            'pause_after' => 'destination_locked',
        ]);
        $this->supervisor->awaitPhase('a3-marker-attach', 'locked', 1);
        $this->startOperation('a3-marker-unlink', 'shared_unlink', [
            'uuid' => $item['uuid'],
            'reason' => 'Synthetic marker committed during unlink wait',
            'actor' => ['username' => $this->prefix . 'staff', 'role' => 'staff'],
        ]);
        $this->awaitWorkerQuery('a3-marker-unlink', '/FROM `?course_offerings`?.*FOR UPDATE/i');
        $this->assertContended($this->lockProbe('offering', $this->offering));

        $this->tracker->fixture()->setMarkers($item, ['materialized_at' => '2026-11-01 00:00:00']);
        $this->supervisor->release('a3-marker-attach', 'locked', 1);
        $attached = $this->supervisor->complete('a3-marker-attach');
        $unlinked = $this->supervisor->complete('a3-marker-unlink');

        Assert::assertSame(200, $attached['result']['status']);
        Assert::assertSame(409, $unlinked['result']['status']);
        Assert::assertSame('items_published', $unlinked['result']['body']['error_code']);
        Assert::assertNotContains(1213, $unlinked['sql_failures']);
        Assert::assertSame('linked', \Yii::$app->db->createCommand(
            'SELECT link_state FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $item['submission_id']]
        )->queryScalar());
    }

    public function relinksToAnUnboundPairSerializeAndRejectTheSecondListing(ConcurrencyTester $I)
    {
        $courseNumber = 'TST 116B3A2 RACE';
        $locationId = $this->prefix . 'race-location';
        $termId = $this->prefix . 'race-term';
        $target = $this->tracker->fixture()->createCourseOffering([
            'course_number' => $courseNumber,
            'course_name' => 'Synthetic concurrent relink course',
            'department_id' => $this->prefix . 'department',
            'location_id' => $locationId,
        ], [
            'folio_course_id' => null,
            'term_id' => $termId,
            'term_name' => 'Fall 2027',
            'section_name' => '01',
        ]);
        $targetOfferingId = $target['offering_id'];
        $first = $this->relinkItem('race-first', $this->offering, $courseNumber);
        $second = $this->relinkItem('race-second', $this->otherOffering, $courseNumber);
        $firstListing = $this->relinkListing('first-listing', $courseNumber, $locationId, $termId);
        $secondListing = $this->relinkListing('second-listing', $courseNumber, $locationId, $termId);

        $this->startOperation('a3-relink-first', 'shared_course_relink', [
            'submission_id' => $first['submission_id'],
            'listing' => $firstListing,
            'identity' => ['username' => $this->prefix . 'staff', 'role' => 'staff', 'id' => $this->prefix . 'staff'],
            'pause_after' => 'offering_locked',
        ]);
        $locked = $this->supervisor->awaitPhase('a3-relink-first', 'locked', 1);
        Assert::assertRegExp('/course_offerings/', $locked['context']['sql']);
        $this->startOperation('a3-relink-second', 'shared_course_relink', [
            'submission_id' => $second['submission_id'],
            'listing' => $secondListing,
            'identity' => ['username' => $this->prefix . 'staff', 'role' => 'staff', 'id' => $this->prefix . 'staff'],
        ]);
        $this->awaitWorkerQuery('a3-relink-second', '/FROM `?course_offerings`?.*FOR UPDATE/i');
        $this->assertContended($this->lockProbe('offering', $targetOfferingId));
        $this->supervisor->release('a3-relink-first', 'locked', 1);

        $firstResult = $this->supervisor->complete('a3-relink-first');
        $secondResult = $this->supervisor->complete('a3-relink-second');

        Assert::assertSame(200, $firstResult['result']['status']);
        Assert::assertSame(409, $secondResult['result']['status']);
        Assert::assertStringContainsString('already has an offering', $secondResult['result']['conflict']);
        Assert::assertNotContains(1213, $firstResult['sql_failures']);
        Assert::assertNotContains(1213, $secondResult['sql_failures']);
        Assert::assertSame($firstListing['courseListingId'], \Yii::$app->db->createCommand(
            'SELECT folio_course_id FROM course_offerings WHERE offering_id = :id',
            [':id' => $targetOfferingId]
        )->queryScalar());
        Assert::assertSame($targetOfferingId, (int)\Yii::$app->db->createCommand(
            'SELECT offering_id FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $first['submission_id']]
        )->queryScalar());
        Assert::assertSame($second['source_offering_id'], (int)\Yii::$app->db->createCommand(
            'SELECT offering_id FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $second['submission_id']]
        )->queryScalar());
    }

    public function uuidLinkAndNumericRelinkSerializeTargetCreationInBothOrders(ConcurrencyTester $I)
    {
        foreach ([true, false] as $uuidFirst) {
            $suffix = $uuidFirst ? 'uuid-first' : 'numeric-first';
            $item = $this->item('uuid-link-' . $suffix, $this->offering);
            $courseNumber = $this->prefix . 'RACE-' . $suffix;
            \Yii::$app->db->createCommand()->update('faculty_submissions', [
                'course_code' => $courseNumber,
                'term_code' => 'Fall 2027',
                'section' => '01',
                'roster_term_id' => null,
                'link_state' => 'needs_linking',
                'folio_course_listing_id' => null,
                'linked_at' => null,
                'linked_by' => null,
            ], ['submission_id' => $item['submission_id']])->execute();
            $listing = $this->relinkListing(
                'uuid-link-' . $suffix,
                $courseNumber,
                $this->prefix . $suffix . '-location',
                $this->prefix . $suffix . '-term'
            );
            $uuidActor = ['username' => $this->prefix . 'uuid-staff', 'role' => 'staff'];
            $numericActor = [
                'username' => $this->prefix . 'numeric-staff',
                'role' => 'staff',
                'id' => $this->prefix . 'numeric-staff',
            ];
            $firstOperation = $uuidFirst ? 'uuid_link' : 'shared_course_relink';
            $secondOperation = $uuidFirst ? 'shared_course_relink' : 'uuid_link';
            $firstLabel = 'a3-link-' . $suffix . '-first';
            $secondLabel = 'a3-link-' . $suffix . '-second';
            $firstRequest = $uuidFirst
                ? ['uuid' => $item['uuid'], 'listing' => $listing, 'identity' => $uuidActor]
                : ['submission_id' => $item['submission_id'], 'listing' => $listing, 'identity' => $numericActor];
            $secondRequest = $uuidFirst
                ? ['submission_id' => $item['submission_id'], 'listing' => $listing, 'identity' => $numericActor]
                : ['uuid' => $item['uuid'], 'listing' => $listing, 'identity' => $uuidActor];

            $this->startOperation($firstLabel, $firstOperation, $firstRequest + ['pause_after' => 'offering_locked']);
            $locked = $this->supervisor->awaitPhase($firstLabel, 'locked', 1);
            Assert::assertRegExp('/course_offerings/', $locked['context']['sql']);
            $this->startOperation($secondLabel, $secondOperation, $secondRequest);
            $this->awaitWorkerQuery($secondLabel, '/FROM `?course_offerings`?.*FOR UPDATE/i');
            $this->assertContended($this->lockProbe('offering', $this->offering));
            $this->supervisor->release($firstLabel, 'locked', 1);

            $first = $this->supervisor->complete($firstLabel);
            $second = $this->supervisor->complete($secondLabel);
            Assert::assertTrue($first['ok'], json_encode($first));
            Assert::assertTrue($second['ok'], json_encode($second));
            Assert::assertSame(200, $first['result']['status']);
            Assert::assertSame($uuidFirst ? 200 : 409, $second['result']['status']);
            if (!$uuidFirst) {
                Assert::assertSame('already_linked', $second['result']['body']['error_code']);
            }

            $offering = \Yii::$app->db->createCommand(
                'SELECT offering_id FROM course_offerings WHERE folio_course_id = :listing',
                [':listing' => $listing['courseListingId']]
            )->queryScalar();
            Assert::assertNotEmpty($offering);
            $submission = \Yii::$app->db->createCommand(
                'SELECT link_state, offering_id, folio_course_listing_id '
                . 'FROM faculty_submissions WHERE submission_id = :id',
                [':id' => $item['submission_id']]
            )->queryOne();
            Assert::assertSame('linked', $submission['link_state']);
            Assert::assertSame((string)$offering, $submission['offering_id']);
            Assert::assertSame($listing['courseListingId'], $submission['folio_course_listing_id']);
            $event = \Yii::$app->db->createCommand(
                'SELECT actor_username FROM workflow_events WHERE submission_id = :id AND event_type = "linked"',
                [':id' => $item['submission_id']]
            )->queryOne();
            Assert::assertSame(
                $uuidFirst ? $uuidActor['username'] : $numericActor['username'],
                $event['actor_username']
            );
        }
    }

    public function resourceDeletionInvalidatesACommittedDependantOnce(ConcurrencyTester $I)
    {
        $pointer = $this->electronic('late-source-dependant');
        $this->startOperation('a3-late-delete', 'shared_resource_delete', [
            'resource_id' => $pointer['resource_id'],
            'actor' => ['username' => $this->prefix . 'staff', 'role' => 'staff'],
            'pause_after' => 'offerings_discovered',
        ]);
        $discovered = $this->supervisor->awaitPhase('a3-late-delete', 'discovered', 1);
        Assert::assertRegExp('/FROM course_resources/', $discovered['context']['sql']);

        $lateItem = $this->item('late-source-dependant');
        $this->tracker->fixture()->setMarkers($lateItem, [
            'source_resource_id' => (string)$pointer['resource_id'],
        ]);
        $this->tracker->insertPublicationState($lateItem);
        $stateBefore = $this->stateRow($lateItem);
        $this->supervisor->release('a3-late-delete', 'discovered', 1);
        $deleted = $this->supervisor->complete('a3-late-delete');

        Assert::assertTrue($deleted['ok'], json_encode($deleted));
        Assert::assertTrue($deleted['result']);
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM resources WHERE resource_id = :id', [':id' => $pointer['resource_id']]
        )->queryScalar());
        $stateAfter = $this->stateRow($lateItem);
        Assert::assertSame((int)$stateBefore['draft_revision'] + 1, (int)$stateAfter['draft_revision']);
        Assert::assertSame((int)$stateBefore['workflow_revision'] + 1, (int)$stateAfter['workflow_revision']);
    }

    public function flowVersionCreationAndSwitchResolveTheirActual1213Race(ConcurrencyTester $I)
    {
        $item = $this->item('flow-version-switch-race');
        $this->materialTypeId = (int)\Yii::$app->db->createCommand(
            'SELECT material_type_id FROM material_types WHERE name = "ebook" LIMIT 1'
        )->queryScalar();
        Assert::assertGreaterThan(0, $this->materialTypeId);
        $this->savedMaterialMappings = \Yii::$app->db->createCommand(
            'SELECT material_type_id, flow_id FROM material_type_flows WHERE material_type_id = :id',
            [':id' => $this->materialTypeId]
        )->queryAll();
        $flowId = $this->createFlow();
        $db = \Yii::$app->db;
        $db->createCommand()->delete('material_type_flows', ['material_type_id' => $this->materialTypeId])->execute();
        $db->createCommand()->insert('material_type_flows', [
            'material_type_id' => $this->materialTypeId, 'flow_id' => $flowId,
        ])->execute();
        $this->tracker->fixture()->setMarkers($item, ['material_type_id' => $this->materialTypeId]);
        $liveClaimAt = date('Y-m-d H:i:s', time() - 300);
        $db->createCommand()->update('submission_new_resources', [
            'claimed_by' => $this->prefix . 'staff', 'claimed_at' => $liveClaimAt,
            'last_activity_at' => $liveClaimAt,
        ], ['id' => $item['id']])->execute();

        $steps = [[
            'key' => 'finish', 'kind' => 'finish', 'label' => 'Synthetic version two',
            'finish_state' => 'prepared', 'outcomes' => [],
        ]];
        $this->startOperation('a3-switch', 'shared_switch_flow', [
            'kind' => 'new', 'item_id' => $item['id'],
            'actor' => ['username' => $this->prefix . 'staff', 'role' => 'staff'],
            'body' => ['flow_id' => $flowId, 'reason' => 'Synthetic race switch'],
            'pause_after' => 'item_locked',
        ]);
        $locked = $this->supervisor->awaitPhase('a3-switch', 'locked', 1);
        Assert::assertRegExp('/submission_new_resources/', $locked['context']['sql']);
        $this->startOperation('a3-version', 'shared_create_version', [
            'flow_id' => $flowId,
            'actor' => ['username' => $this->prefix . 'admin', 'role' => 'admin'],
            'body' => ['steps' => $steps],
            'pause_after' => 'flow_locked',
        ]);
        $locked = $this->supervisor->awaitPhase('a3-version', 'locked', 1);
        Assert::assertRegExp('/FROM flows/', $locked['context']['sql']);
        $this->supervisor->release('a3-switch', 'locked', 1);
        $this->awaitWorkerQuery('a3-switch', '/FROM `?flows`? WHERE `?id`?.*FOR UPDATE/i');
        $this->supervisor->release('a3-version', 'locked', 1);

        $version = $this->supervisor->complete('a3-version');
        $switch = $this->supervisor->complete('a3-switch');
        Assert::assertContains(1213, $switch['sql_failures'], 'Switching must retry the real flow-version lock cycle.');
        Assert::assertSame(201, $version['result']['status']);
        Assert::assertSame(200, $switch['result']['status']);
        Assert::assertSame(2, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM flow_versions WHERE flow_id = :id', [':id' => $flowId]
        )->queryScalar());
        $runs = \Yii::$app->db->createCommand(
            'SELECT flow_id, version, closed_at FROM item_flow_runs WHERE item_kind = "new" AND item_id = :id ORDER BY id',
            [':id' => $item['id']]
        )->queryAll();
        Assert::assertCount(1, $runs);
        Assert::assertSame((string)$flowId, $runs[0]['flow_id']);
        Assert::assertContains((int)$runs[0]['version'], [1, 2]);
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE submission_id = :id AND event_type = "flow_changed"',
            [':id' => $item['submission_id']]
        )->queryScalar());
    }

    private function createFlow()
    {
        $db = \Yii::$app->db;
        $db->createCommand()->insert('flows', [
            'name' => $this->prefix . 'race-flow', 'description' => 'Synthetic A3 concurrency flow',
            'created_by' => $this->prefix . 'admin',
        ])->execute();
        $flowId = (int)$db->getLastInsertID();
        $this->flowIds[] = $flowId;
        $db->createCommand()->insert('flow_versions', [
            'flow_id' => $flowId, 'version' => 1,
            'steps_json' => json_encode([[
                'key' => 'finish', 'kind' => 'finish', 'label' => 'Synthetic version one',
                'finish_state' => 'prepared', 'outcomes' => [],
            ]], JSON_UNESCAPED_SLASHES),
            'created_by' => $this->prefix . 'admin',
        ])->execute();
        return $flowId;
    }

    private function relinkItem($suffix, $sourceOfferingId, $courseNumber)
    {
        $item = $this->tracker->fixture()->createItem($suffix, $sourceOfferingId);
        $this->tracker->trackItem($item);
        \Yii::$app->db->createCommand()->update('faculty_submissions', [
            'course_code' => $courseNumber,
            'term_code' => 'Fall 2027',
            'section' => '01',
            'roster_term_id' => null, 'shibboleth_user_id' => $this->prefix . $suffix . '-faculty',
            'link_state' => 'linked',
        ], ['submission_id' => $item['submission_id']])->execute();
        $item['source_offering_id'] = (int)$sourceOfferingId;
        return $item;
    }

    private function relinkListing($suffix, $courseNumber, $locationId, $termId)
    {
        $listingId = $this->prefix . 'listing-' . $suffix;
        return [
            'id' => $listingId,
            'courseListingId' => $listingId,
            'courseNumber' => $courseNumber,
            'name' => 'Synthetic concurrent relink course',
            'departmentId' => $this->prefix . 'department',
            'departmentObject' => ['name' => 'Synthetic Department'],
            'courseListingObject' => [
                'termId' => $termId,
                'termObject' => [
                    'name' => 'Fall 2027',
                    'startDate' => '2027-01-01T00:00:00.000Z',
                    'endDate' => '2027-06-01T00:00:00.000Z',
                ],
                'locationId' => $locationId,
                'locationObject' => ['name' => 'Synthetic Location'],
            ],
            'sectionName' => '01',
        ];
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
