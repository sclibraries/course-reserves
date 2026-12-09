<?php

require_once __DIR__ . '/../_support/concurrency/Api116B1ConcurrencyCase.php';
require_once __DIR__ . '/../_support/concurrency/Api116B3c1b2CopyForwardFixtureCleanup.php';
require_once __DIR__ . '/../_support/concurrency/Api116B3c1b2CopyForwardTestSupport.php';

use PHPUnit\Framework\Assert;
use Api116B3c1b3CopyForwardAssertions as Cfa;

/** Copy-forward serialization against attachment and another reactivation. */
class Api116B3c1b2CopyForwardCest extends Api116B1ConcurrencyCase
{
    use Api116B3c1b2CopyForwardTestSupport;

    private $extraOfferingIds = [];
    private $newTargetKeys = [];
    private $copiedPairs = [];

    public function _after(ConcurrencyTester $I)
    {
        Api116B3c1b2CopyForwardFixtureCleanup::clean(
            \Yii::$app->db,
            $this->supervisor,
            array_values($this->extraOfferingIds),
            $this->newTargetKeys,
            $this->copiedPairs
        );
        parent::_after($I);
    }

    public function testTwoReactivatesToTheSameNewTermCreateOneTargetAndCopyOnce(ConcurrencyTester $I)
    {
        $run = substr(md5(uniqid('', true)), 0, 10);
        $course = $this->courseForOffering($this->offering);
        $sourceOfferingId = $this->insertSourceOffering($course['course_id'], 'same-term-source-' . $run);
        $source = $this->electronic('same-term-source-resource-' . $run, $sourceOfferingId);
        $targetTermId = 'test-api116b3c1b2-same-term-' . $run;
        $target = $this->copyRequest($course, [
            'folio_course_id' => 'test-api116b3c1b2-same-term-target-' . $run,
            'term_id' => $targetTermId,
            'term_name' => 'Fall 2037',
            'section_name' => '01',
            'start_date' => '2037-01-10 00:00:00',
            'end_date' => '2037-06-30 23:59:59',
        ]);
        $this->newTargetKeys[] = ['course_id' => $course['course_id'], 'term_id' => $targetTermId];
        $countsBefore = Cfa::publicationCounts();

        $this->pauseAt('copy-a', 'copy_forward', $target, 'discovered');
        $this->supervisor->release('copy-a', 'discovered', 1);
        $this->supervisor->advanceToPhase('copy-a', 'after_insert');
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
        $targetOfferingId = $this->targetOfferingId($course['course_id'], $targetTermId);
        Assert::assertNotNull($targetOfferingId);
        Assert::assertSame(1, $this->targetOfferingCount($course['course_id'], $targetTermId));
        Assert::assertSame(1, Cfa::pairCount($targetOfferingId, $source['resource_id']));
        Assert::assertSame(1, Cfa::pairCount($sourceOfferingId, $source['resource_id']));
        Assert::assertSame($countsBefore, Cfa::publicationCounts());
        $this->assertCourseLockFirst('copy-a', $first, [[$this->offering, $sourceOfferingId]]);
        $this->assertCourseLockFirst('copy-b', $second, [
            [$this->offering, $sourceOfferingId],
            [$this->offering, $sourceOfferingId, $targetOfferingId],
        ]);
        $this->assertHistory('copy-a', [
            'attempt_started:1', 'discovered:1', 'locked:1', 'after_insert:1', 'committed:1',
        ]);
        $this->assertHistory('copy-b', [
            'attempt_started:1', 'discovered:1',
            'attempt_started:2', 'discovered:2', 'locked:2', 'after_insert:2', 'committed:2',
        ]);
        $copyBAttempts = $this->attemptQueries('copy-b', $second);
        Assert::assertSame(0, preg_match(
            '/\\bFROM\\s+`?courses`?\\b.*\\bFOR\\s+UPDATE\\b/is',
            implode("\n", $copyBAttempts[0])
        ), 'A changed offering set must replay before locking the course row.');
    }

    public function testNewGlobalFolioMatchIsIncludedInNextAscendingOfferingLock(ConcurrencyTester $I)
    {
        $run = substr(md5(uniqid('', true)), 0, 10);
        $course = $this->courseForOffering($this->offering);
        $sourceOfferingId = $this->insertSourceOffering($course['course_id'], 'folio-race-source-' . $run);
        $source = $this->electronic('folio-race-source-resource-' . $run, $sourceOfferingId);
        $targetFolioId = 'test-api116b3c1b2-folio-race-' . $run;
        $targetTermId = 'test-api116b3c1b2-folio-race-term-' . $run;
        $this->newTargetKeys[] = ['course_id' => $course['course_id'], 'term_id' => $targetTermId];
        $request = $this->copyRequest($course, [
            'folio_course_id' => $targetFolioId,
            'term_id' => $targetTermId,
            'term_name' => 'Fall 2037',
            'section_name' => '01',
            'start_date' => '2037-01-10 00:00:00',
            'end_date' => '2037-06-30 23:59:59',
        ]);
        $pointer = $this->electronic('folio-race-held-' . $run, $this->offering);
        $item = $this->item('folio-race-item-' . $run, $this->offering);
        $this->tracker->insertPublicationState($item);

        $this->pauseAt('folio-holder', 'attach_by_pointer', [
            'item' => $item,
            'pointer' => $pointer,
        ], 'locked');
        $this->pauseAt('folio-copy', 'copy_forward', $request, 'discovered');
        $this->releaseIntoBlock('folio-copy', 'offering', $this->offering);
        \Yii::$app->db->createCommand()->update('course_offerings', [
            'folio_course_id' => $targetFolioId,
        ], ['offering_id' => $this->otherOffering])->execute();

        $this->supervisor->release('folio-holder', 'locked', 1);
        $this->supervisor->complete('folio-holder');
        $secondDiscovery = $this->supervisor->advanceToPhase('folio-copy', 'discovered');
        $expectedIds = [$this->offering, $sourceOfferingId, $this->otherOffering];
        sort($expectedIds, SORT_NUMERIC);
        Assert::assertSame($expectedIds, array_map('intval', $secondDiscovery['context']['offering_ids']));
        $this->supervisor->release('folio-copy', 'discovered', 2);

        do {
            $frame = $this->supervisor->next('folio-copy');
            if ($frame['phase'] !== 'result') {
                $this->supervisor->release('folio-copy', $frame['phase'], $frame['attempt']);
            }
        } while ($frame['phase'] !== 'result');

        Assert::assertFalse($frame['ok']);
        Assert::assertSame(409, $frame['status_code']);
        Assert::assertStringContainsString('ConflictHttpException', $frame['error']);
        Assert::assertSame(0, $this->targetOfferingCount($course['course_id'], $targetTermId));
        Assert::assertSame(1, Cfa::pairCount($sourceOfferingId, $source['resource_id']));
        $this->assertCourseLockFirst('folio-copy', $frame, [
            [$this->offering, $sourceOfferingId],
            [$this->offering, $sourceOfferingId, $this->otherOffering],
        ]);
    }

    public function testFirstReactivatesOnAnEmptyCourseLockTheCourseAndCreateOneTarget(ConcurrencyTester $I)
    {
        $run = substr(md5(uniqid('', true)), 0, 10);
        $empty = $this->tracker->fixture()->createCourseOffering([
            'course_name' => 'test-api116b3c1b2-empty-course-' . $run,
            'course_number' => 'test-api116b3c1b2-empty-course-' . $run,
        ], [
            'folio_course_id' => 'test-api116b3c1b2-empty-initial-folio-' . $run,
            'term_id' => 'test-api116b3c1b2-empty-initial-term-' . $run,
            'term_name' => 'Initial term',
            'section_name' => '01',
        ]);
        \Yii::$app->db->createCommand()->delete('course_offerings', [
            'offering_id' => $empty['offering_id'],
        ])->execute();
        $course = ['course_id' => $empty['course_id']];
        $targetTermId = 'test-api116b3c1b2-empty-target-term-' . $run;
        $target = $this->copyRequest($course, [
            'folio_course_id' => 'test-api116b3c1b2-empty-target-folio-' . $run,
            'term_id' => $targetTermId,
            'term_name' => 'Target term',
            'section_name' => '01',
            'start_date' => '2037-01-10 00:00:00',
            'end_date' => '2037-06-30 23:59:59',
        ]);
        $this->newTargetKeys[] = ['course_id' => $course['course_id'], 'term_id' => $targetTermId];
        $countsBefore = Cfa::publicationCounts();

        $this->pauseAt('empty-a', 'copy_forward', $target, 'locked');
        $this->pauseAt('empty-b', 'copy_forward', $target, 'discovered');
        $this->releaseIntoWait(
            'empty-b',
            'discovered',
            function () use ($course) {
                return $this->lockProbe('course', $course['course_id']);
            },
            '/\\bFROM\\s+`?courses`?\\b.*\\bFOR\\s+UPDATE\\b/is'
        );

        $this->supervisor->release('empty-a', 'locked', 1);
        $first = $this->supervisor->complete('empty-a');
        $second = $this->supervisor->complete('empty-b');

        $targetOfferingId = $this->targetOfferingId($course['course_id'], $targetTermId);
        Assert::assertNotNull($targetOfferingId);
        Assert::assertSame(1, $this->targetOfferingCount($course['course_id'], $targetTermId));
        Assert::assertSame(
            (string)$targetOfferingId,
            (string)$first['result']['body']['offering_id']
        );
        Assert::assertSame(
            (string)$targetOfferingId,
            (string)$second['result']['body']['offering_id']
        );
        Assert::assertSame($countsBefore, Cfa::publicationCounts());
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
        $run = substr(md5(uniqid('', true)), 0, 10);
        $course = $this->courseForOffering($this->offering);
        $sourceOfferingId = $this->insertSourceOffering($course['course_id'], 'attach-source-' . $run);
        $targetPointer = $this->electronic('attach-copy-existing-' . $run, $this->offering);
        \Yii::$app->db->createCommand()->insert('course_resources', [
            'offering_id' => $sourceOfferingId,
            'resource_id' => $targetPointer['resource_id'],
            'order' => 11,
        ])->execute();
        $sourceOnly = $this->electronic('attach-copy-new-' . $run, $sourceOfferingId);
        $publishedAttachment = $this->seedPublishedAttachment($sourceOnly);
        $item = $this->item('attach-copy-item-' . $run, $this->offering);
        $this->tracker->insertPublicationState($item);
        $stateBefore = $this->stateRow($item);
        $targetPairBefore = $this->courseResource($targetPointer['course_resource_id']);
        $countsBefore = Cfa::publicationCounts();
        $target = $this->copyRequest($course, [
            'folio_course_id' => $course['folio_course_id'],
            'term_id' => $course['term_id'],
            'term_name' => $course['term_name'],
            'section_name' => $course['section_name'],
            'start_date' => $course['start_date'],
            'end_date' => $course['end_date'],
        ]);
        $this->copiedPairs[] = [
            'offering_id' => $this->offering,
            'resource_id' => $sourceOnly['resource_id'],
        ];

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
        $this->assertCopyState($targetPairBefore, $targetPointer['course_resource_id'], $publishedAttachment);
        Assert::assertSame(1, Cfa::pairCount($this->offering, $sourceOnly['resource_id']));
        $copiedPointerId = $this->courseResourceId($this->offering, $sourceOnly['resource_id']);
        Assert::assertSame(0, $this->destinationCount($copiedPointerId));
        Assert::assertCount(1, $this->attachmentRows($item));
        Assert::assertSame($stateBefore, $this->stateRow($item));
        $countsAfter = Cfa::publicationCounts();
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
        $id = (int)\Yii::$app->db->getLastInsertID();
        $this->extraOfferingIds[$id] = $id;
        return $id;
    }

}
