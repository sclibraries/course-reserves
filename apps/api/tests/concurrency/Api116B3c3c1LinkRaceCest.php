<?php

require_once __DIR__ . '/../_support/concurrency/Api116B1ConcurrencyCase.php';

use PHPUnit\Framework\Assert;

/** Covers UUID link races owned by API-116B3c3c1. */
class Api116B3c3c1LinkRaceCest extends Api116B1ConcurrencyCase
{
    private $prefix;

    public function _before(ConcurrencyTester $I)
    {
        parent::_before($I);
        $this->prefix = 'test-api116b3c3c1-' . substr(md5(uniqid('', true)), 0, 8) . '-';
    }

    public function _after(ConcurrencyTester $I)
    {
        $this->supervisor->stopAll();
        \Yii::$app->db->createCommand(
            'DELETE FROM course_offerings WHERE folio_course_id LIKE :prefix',
            [':prefix' => $this->prefix . 'listing-%']
        )->execute();
        \Yii::$app->db->createCommand(
            'DELETE FROM courses WHERE course_number LIKE :prefix',
            [':prefix' => $this->prefix . 'RACE-%']
        )->execute();
        parent::_after($I);
    }

    public function uuidLinkAndNumericRelinkSerializeInBothOrders(ConcurrencyTester $I)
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
            $listing = $this->listing($suffix, $courseNumber);
            $uuidActor = ['username' => $this->prefix . 'uuid-staff', 'role' => 'staff'];
            $numericActor = [
                'username' => $this->prefix . 'numeric-staff',
                'role' => 'staff',
                'id' => $this->prefix . 'numeric-staff',
            ];
            $firstOperation = $uuidFirst ? 'uuid_link' : 'shared_course_relink';
            $secondOperation = $uuidFirst ? 'shared_course_relink' : 'uuid_link';
            $firstLabel = 'b3c-link-' . $suffix . '-first';
            $secondLabel = 'b3c-link-' . $suffix . '-second';
            $firstRequest = $uuidFirst
                ? ['uuid' => $item['uuid'], 'listing' => $listing, 'identity' => $uuidActor]
                : ['submission_id' => $item['submission_id'], 'listing' => $listing, 'identity' => $numericActor];
            $secondRequest = $uuidFirst
                ? ['submission_id' => $item['submission_id'], 'listing' => $listing, 'identity' => $numericActor]
                : ['uuid' => $item['uuid'], 'listing' => $listing, 'identity' => $uuidActor];

            $this->startOperation($firstLabel, $firstOperation, $firstRequest + ['pause_after' => 'offering_locked']);
            $locked = $this->supervisor->awaitPhase($firstLabel, 'locked', 1);
            Assert::assertRegExp('/FROM `?course_offerings`?.*FOR UPDATE/i', $locked['context']['sql']);
            Assert::assertSame('acquired', $this->lockProbe('submission', $item['submission_id'])['outcome']);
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
                Assert::assertSame($numericActor['username'], $second['result']['body']['linked_by']);
            }

            $this->assertLinkedWinner($item, $listing, $uuidFirst ? $uuidActor : $numericActor);
        }
    }

    public function differentSubmissionsReplayWhenTheTargetAppears(ConcurrencyTester $I)
    {
        $courseNumber = $this->prefix . 'RACE-shared-target';
        $listing = $this->listing('shared-target', $courseNumber);
        $firstItem = $this->needsLinkingItem('target-first', $this->offering, $courseNumber);
        $secondItem = $this->needsLinkingItem(
            'target-second',
            $this->otherOffering,
            $courseNumber,
            $this->prefix . 'faculty-second'
        );
        $firstActor = ['username' => $this->prefix . 'first-staff', 'role' => 'staff'];
        $secondActor = ['username' => $this->prefix . 'second-staff', 'role' => 'staff'];

        $this->startOperation('b3c-target-first', 'uuid_link', [
            'uuid' => $firstItem['uuid'],
            'listing' => $listing,
            'identity' => $firstActor,
            'pause_after' => 'target_discovered',
        ]);
        $this->supervisor->awaitPhase('b3c-target-first', 'discovered', 1);
        $second = $this->runOperation('b3c-target-second', 'uuid_link', [
            'uuid' => $secondItem['uuid'],
            'listing' => $listing,
            'identity' => $secondActor,
        ]);
        Assert::assertTrue($second['ok'], json_encode($second));
        Assert::assertSame(200, $second['result']['status']);
        $targetOfferingId = (int)\Yii::$app->db->createCommand(
            'SELECT offering_id FROM course_offerings WHERE folio_course_id = :listing',
            [':listing' => $listing['courseListingId']]
        )->queryScalar();
        Assert::assertGreaterThan(0, $targetOfferingId);

        $this->supervisor->release('b3c-target-first', 'discovered', 1);
        $first = $this->supervisor->complete('b3c-target-first');
        Assert::assertTrue($first['ok'], json_encode($first));
        Assert::assertSame(200, $first['result']['status']);
        Assert::assertNotEmpty(array_filter($first['queries'], function ($sql) use ($targetOfferingId) {
            return strpos($sql, 'SELECT `offering_id` FROM `course_offerings`') === 0
                && strpos($sql, 'FOR UPDATE') !== false
                && preg_match('/\b' . $targetOfferingId . '\b/', $sql);
        }), 'A replay must lock the target offering discovered after the first attempt started.');

        $this->assertLinkedWinner($firstItem, $listing, $firstActor);
        $this->assertLinkedWinner($secondItem, $listing, $secondActor);
    }

    private function needsLinkingItem($suffix, $sourceOffering, $courseNumber, $facultyId = null)
    {
        $item = $this->item($suffix, $sourceOffering);
        $attributes = [
            'course_code' => $courseNumber,
            'term_code' => 'Fall 2027',
            'section' => '01',
            'roster_term_id' => null,
            'link_state' => 'needs_linking',
            'folio_course_listing_id' => null,
            'linked_at' => null,
            'linked_by' => null,
        ];
        if ($facultyId !== null) {
            $attributes['shibboleth_user_id'] = $facultyId;
        }
        \Yii::$app->db->createCommand()->update('faculty_submissions', $attributes, [
            'submission_id' => $item['submission_id'],
        ])->execute();
        return $item;
    }

    private function assertLinkedWinner(array $item, array $listing, array $actor)
    {
        $submission = \Yii::$app->db->createCommand(
            'SELECT link_state, offering_id, folio_course_listing_id, linked_by '
            . 'FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $item['submission_id']]
        )->queryOne();
        Assert::assertSame('linked', $submission['link_state']);
        Assert::assertSame($listing['courseListingId'], $submission['folio_course_listing_id']);
        Assert::assertSame($actor['username'], $submission['linked_by']);
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE submission_id = :id AND event_type = "linked"',
            [':id' => $item['submission_id']]
        )->queryScalar());
        $offeringId = \Yii::$app->db->createCommand(
            'SELECT offering_id FROM course_offerings WHERE folio_course_id = :listing',
            [':listing' => $listing['courseListingId']]
        )->queryScalar();
        Assert::assertSame((string)$offeringId, $submission['offering_id']);
    }

    private function listing($suffix, $courseNumber)
    {
        $listingId = $this->prefix . 'listing-' . $suffix;
        return [
            'id' => $listingId,
            'courseListingId' => $listingId,
            'courseNumber' => $courseNumber,
            'name' => 'Synthetic concurrent link course',
            'departmentId' => $this->prefix . 'department',
            'departmentObject' => ['name' => 'Synthetic Department'],
            'courseListingObject' => [
                'termId' => $this->prefix . 'term-' . $suffix,
                'termObject' => [
                    'name' => 'Fall 2027',
                    'startDate' => '2027-01-01T00:00:00.000Z',
                    'endDate' => '2027-06-01T00:00:00.000Z',
                ],
                'locationId' => $this->prefix . 'location-' . $suffix,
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
