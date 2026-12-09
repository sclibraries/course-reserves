<?php

require_once __DIR__ . '/../_support/concurrency/Api116B1ConcurrencyCase.php';

use PHPUnit\Framework\Assert;

/** Copy-forward serialization against attachment and another reactivation. */
class Api116B3c1b2CopyForwardCest extends Api116B1ConcurrencyCase
{
    public function testTwoReactivatesToTheSameNewTermCreateOneTargetAndCopyOnce(ConcurrencyTester $I)
    {
        $course = $this->courseForOffering($this->offering);
        $sourceOfferingId = $this->insertSourceOffering($course['course_id'], 'same-term-source');
        $source = $this->electronic('same-term-source-resource', $sourceOfferingId);
        $target = $this->copyRequest($course, [
            'folio_course_id' => 'test-api116b3c1b2-same-term-target',
            'term_id' => 'test-api116b3c1b2-same-term',
            'term_name' => 'Fall 2038',
            'section_name' => '01',
            'start_date' => '2038-01-10 00:00:00',
            'end_date' => '2038-06-30 23:59:59',
        ]);
        $countsBefore = $this->publicationCounts();

        $this->pauseAt('copy-a', 'copy_forward', $target, 'discovered');
        $this->supervisor->release('copy-a', 'discovered', 1);
        $this->pauseAt('copy-a', 'copy_forward', $target, 'after_insert');
        $this->pauseAt('copy-b', 'copy_forward', $target, 'discovered');
        $this->releaseIntoBlock('copy-b', 'offering', $this->offering);

        $this->supervisor->release('copy-a', 'after_insert', 1);
        $first = $this->supervisor->complete('copy-a');
        $second = $this->supervisor->complete('copy-b');

        Assert::assertSame(200, $first['result']['status']);
        Assert::assertSame(200, $second['result']['status']);
        Assert::assertSame(
            (string)$first['result']['body']['offering_id'],
            (string)$second['result']['body']['offering_id']
        );
        $targetOfferingId = $this->targetOfferingId($course['course_id'], 'test-api116b3c1b2-same-term');
        Assert::assertNotNull($targetOfferingId);
        Assert::assertSame(1, $this->targetOfferingCount($course['course_id'], 'test-api116b3c1b2-same-term'));
        Assert::assertSame(1, $this->pairCount($targetOfferingId, $source['resource_id']));
        Assert::assertSame(1, $this->pairCount($sourceOfferingId, $source['resource_id']));
        Assert::assertSame($countsBefore, $this->publicationCounts());
        $this->assertCourseLockFirst('copy-a', $first, [[$this->offering, $sourceOfferingId]]);
        $this->assertCourseLockFirst('copy-b', $second, [
            [$this->offering, $sourceOfferingId],
            [$this->offering, $sourceOfferingId, $targetOfferingId],
        ]);
        $this->assertHistory('copy-a', [
            'attempt_started:1', 'discovered:1', 'locked:1', 'after_insert:1', 'committed:1',
        ]);
        $this->assertHistory('copy-b', [
            'attempt_started:1', 'discovered:1', 'locked:1',
            'attempt_started:2', 'discovered:2', 'locked:2', 'after_insert:2', 'committed:2',
        ]);
    }

    public function testFirstReactivatesOnAnEmptyCourseLockTheCourseAndCreateOneTarget(ConcurrencyTester $I)
    {
        $empty = $this->tracker->fixture()->createCourseOffering([
            'course_name' => 'test-api116b3c1b2-empty-course',
            'course_number' => 'test-api116b3c1b2-empty-course',
        ], [
            'folio_course_id' => 'test-api116b3c1b2-empty-initial-folio',
            'term_id' => 'test-api116b3c1b2-empty-initial-term',
            'term_name' => 'Initial term',
            'section_name' => '01',
        ]);
        \Yii::$app->db->createCommand()->delete('course_offerings', [
            'offering_id' => $empty['offering_id'],
        ])->execute();
        $course = ['course_id' => $empty['course_id']];
        $target = $this->copyRequest($course, [
            'folio_course_id' => 'test-api116b3c1b2-empty-target-folio',
            'term_id' => 'test-api116b3c1b2-empty-target-term',
            'term_name' => 'Target term',
            'section_name' => '01',
            'start_date' => '2038-01-10 00:00:00',
            'end_date' => '2038-06-30 23:59:59',
        ]);
        $countsBefore = $this->publicationCounts();

        $this->pauseAt('empty-a', 'copy_forward', $target, 'after_insert');
        $this->pauseAt('empty-b', 'copy_forward', $target, 'discovered');
        $this->releaseIntoWait(
            'empty-b',
            'discovered',
            function () use ($course) {
                return $this->lockProbe('course', $course['course_id']);
            },
            '/\\bFROM\\s+`?courses`?\\b.*\\bFOR\\s+UPDATE\\b/is'
        );

        $this->supervisor->release('empty-a', 'after_insert', 1);
        $first = $this->supervisor->complete('empty-a');
        $second = $this->supervisor->complete('empty-b');

        $targetOfferingId = $this->targetOfferingId($course['course_id'], 'test-api116b3c1b2-empty-target-term');
        Assert::assertNotNull($targetOfferingId);
        Assert::assertSame(1, $this->targetOfferingCount($course['course_id'], 'test-api116b3c1b2-empty-target-term'));
        Assert::assertSame(
            (string)$targetOfferingId,
            (string)$first['result']['body']['offering_id']
        );
        Assert::assertSame(
            (string)$targetOfferingId,
            (string)$second['result']['body']['offering_id']
        );
        Assert::assertSame($countsBefore, $this->publicationCounts());
        $this->assertRowLockFirst('empty-a', $first, 'courses', 'course_id', $course['course_id']);
        $attempts = $this->attemptQueries('empty-b', $second);
        Assert::assertSame(1, preg_match(
            '/\\bFROM\\s+`?courses`?\\b.*\\bFOR\\s+UPDATE\\b/is',
            (string)$this->firstLockingStatement($attempts[0])
        ));
        Assert::assertSame(1, preg_match(
            '/\\bFROM\\s+`?course_offerings`?\\s+WHERE\\s+`?offering_id`?\\s+IN\\s*\\([^)]*\\)\\s+'
            . 'ORDER\\s+BY\\s+`?offering_id`?\\s+FOR\\s+UPDATE\\b/i',
            (string)$this->firstLockingStatement($attempts[1])
        ));
        $this->assertHistory('empty-a', [
            'attempt_started:1', 'discovered:1', 'locked:1', 'after_insert:1', 'committed:1',
        ]);
        $this->assertHistory('empty-b', [
            'attempt_started:1', 'discovered:1', 'locked:1',
            'attempt_started:2', 'discovered:2', 'locked:2', 'after_insert:2', 'committed:2',
        ]);
    }

    public function testCopyForwardWaitsForAttachmentOnTheSameCourseOffering(ConcurrencyTester $I)
    {
        $course = $this->courseForOffering($this->offering);
        $sourceOfferingId = $this->insertSourceOffering($course['course_id'], 'attach-source');
        $targetPointer = $this->electronic('attach-copy-existing', $this->offering);
        \Yii::$app->db->createCommand()->insert('course_resources', [
            'offering_id' => $sourceOfferingId,
            'resource_id' => $targetPointer['resource_id'],
            'order' => 11,
        ])->execute();
        $sourceOnly = $this->electronic('attach-copy-new', $sourceOfferingId);
        $item = $this->item('attach-copy-item', $this->offering);
        $this->tracker->insertPublicationState($item);
        $stateBefore = $this->stateRow($item);
        $targetPairBefore = $this->courseResource($targetPointer['course_resource_id']);
        $countsBefore = $this->publicationCounts();
        $target = $this->copyRequest($course, [
            'folio_course_id' => $course['folio_course_id'],
            'term_id' => $course['term_id'],
            'term_name' => $course['term_name'],
            'section_name' => $course['section_name'],
            'start_date' => $course['start_date'],
            'end_date' => $course['end_date'],
        ]);

        $this->pauseAt('attach-holder', 'attach_by_pointer', [
            'item' => $item,
            'pointer' => $targetPointer,
        ], 'locked');
        $this->pauseAt('copy-forward', 'copy_forward', $target, 'discovered');
        $this->releaseIntoBlock('copy-forward', 'offering', $this->offering);
        $this->supervisor->release('attach-holder', 'locked', 1);
        $attached = $this->supervisor->complete('attach-holder');
        $copied = $this->supervisor->complete('copy-forward');

        $this->assertStatus($attached, 200);
        Assert::assertSame(200, $copied['result']['status']);
        Assert::assertSame($targetPairBefore, $this->courseResource($targetPointer['course_resource_id']));
        Assert::assertSame(1, $this->pairCount($this->offering, $sourceOnly['resource_id']));
        $copiedPointerId = $this->courseResourceId($this->offering, $sourceOnly['resource_id']);
        Assert::assertSame(0, $this->destinationCount($copiedPointerId));
        Assert::assertCount(1, $this->attachmentRows($item));
        Assert::assertSame($stateBefore, $this->stateRow($item));
        $countsAfter = $this->publicationCounts();
        Assert::assertSame($countsBefore['publication_destinations'] + 1, $countsAfter['publication_destinations']);
        Assert::assertSame($countsBefore['publication_attachments'] + 1, $countsAfter['publication_attachments']);
        Assert::assertSame($countsBefore['submission_publication_state'], $countsAfter['submission_publication_state']);
        Assert::assertSame($countsBefore['workflow_events'], $countsAfter['workflow_events']);
        $this->assertCourseLockFirst('copy-forward', $copied, [[$this->offering, $sourceOfferingId]]);
        $this->assertHistory('attach-holder', $this->attempt(1, ['dest', 'attach']));
        $this->assertHistory('copy-forward', [
            'attempt_started:1', 'discovered:1', 'locked:1', 'after_insert:1', 'committed:1',
        ]);
    }

    private function courseForOffering($offeringId)
    {
        return \Yii::$app->db->createCommand(
            'SELECT c.course_id, c.permanent_course_uuid, co.folio_course_id, co.term_id, co.term_name, '
            . 'co.section_name, co.start_date, co.end_date FROM course_offerings co '
            . 'INNER JOIN courses c ON c.course_id = co.course_id WHERE co.offering_id = :id',
            [':id' => $offeringId]
        )->queryOne();
    }

    private function insertSourceOffering($courseId, $suffix)
    {
        \Yii::$app->db->createCommand()->insert('course_offerings', [
            'course_id' => $courseId,
            'folio_course_id' => 'test-api116b3c1b2-' . $suffix . '-folio',
            'term_id' => 'test-api116b3c1b2-' . $suffix . '-term',
            'term_name' => 'Source term',
            'section_name' => '01',
            'start_date' => '2026-01-01 00:00:00',
            'end_date' => '2026-05-01 00:00:00',
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function copyRequest(array $course, array $offering)
    {
        return [
            'course_id' => $course['course_id'],
            'folio_course_id' => $offering['folio_course_id'],
            'term_id' => $offering['term_id'],
            'term_name' => $offering['term_name'],
            'section_name' => $offering['section_name'],
            'start_date' => $offering['start_date'],
            'end_date' => $offering['end_date'],
        ];
    }

    private function targetOfferingId($courseId, $termId)
    {
        $id = \Yii::$app->db->createCommand(
            'SELECT offering_id FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id '
            . 'AND section_name = :section',
            [':course_id' => $courseId, ':term_id' => $termId, ':section' => '01']
        )->queryScalar();
        return $id === false ? null : (int)$id;
    }

    private function targetOfferingCount($courseId, $termId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id '
            . 'AND section_name = :section',
            [':course_id' => $courseId, ':term_id' => $termId, ':section' => '01']
        )->queryScalar();
    }

    private function pairCount($offeringId, $resourceId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE offering_id = :offering_id AND resource_id = :resource_id',
            [':offering_id' => $offeringId, ':resource_id' => $resourceId]
        )->queryScalar();
    }

    private function courseResourceId($offeringId, $resourceId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT course_resource_id FROM course_resources WHERE offering_id = :offering_id '
            . 'AND resource_id = :resource_id',
            [':offering_id' => $offeringId, ':resource_id' => $resourceId]
        )->queryScalar();
    }

    private function courseResource($id)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM course_resources WHERE course_resource_id = :id', [':id' => $id]
        )->queryOne();
    }

    private function destinationCount($courseResourceId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM publication_destinations WHERE course_resource_id = :id',
            [':id' => $courseResourceId]
        )->queryScalar();
    }

    private function publicationCounts()
    {
        $counts = [];
        foreach ([
            'publication_destinations', 'publication_attachments', 'submission_publication_state', 'workflow_events',
        ] as $table) {
            $counts[$table] = (int)\Yii::$app->db->createCommand('SELECT COUNT(*) FROM ' . $table)->queryScalar();
        }
        return $counts;
    }
}
