<?php

require_once __DIR__ . '/../_support/concurrency/Api116B1ConcurrencyCase.php';
require_once __DIR__ . '/../_support/concurrency/Api116B3c3eFacultyInsertRaceSupport.php';
require_once __DIR__ . '/../_support/concurrency/Api116B3c3eFacultyInsertRaceCleanup.php';
require_once __DIR__ . '/../_support/concurrency/Api116B3c3gFacultyDraftPromotionRaceSupport.php';
require_once __DIR__ . '/../_support/TestSubmissionFixture.php';

use PHPUnit\Framework\Assert;

/** Pins faculty item inserts against source invalidation and replays the reverse lock order. */
class Api116B3c3eFacultyInsertRaceCest extends Api116B1ConcurrencyCase
{
    use Api116B3c3eFacultyInsertRaceSupport;
    use Api116B3c3eFacultyInsertRaceCleanup;
    use Api116B3c3gFacultyDraftPromotionRaceSupport;

    private $ownerIds = [];
    private $promotionRosterRows = [];

    public function _after(ConcurrencyTester $I)
    {
        try {
            $this->supervisor->stopAll();
        } finally {
            try {
                foreach (array_unique($this->ownerIds) as $ownerId) {
                    $this->cleanupOwnerSubmissions($ownerId);
                }
            } finally {
                try {
                    foreach ($this->promotionRosterRows as $row) {
                        \Yii::$app->db->createCommand()->delete('course_assignments', $row)->execute();
                    }
                } finally {
                    parent::_after($I);
                }
            }
        }
    }

    public function testPausedSourceSweepAllowsDraftUpdate(ConcurrencyTester $I)
    {
        $this->assertSourceSweepRace('update', 200);
    }

    /**
     * @example {"writer":"create","status":201}
     * @example {"writer":"update","status":200}
     * @example {"writer":"submit","status":200}
     */
    public function testReverseResourceEditLockOrderReplaysFacultyWriter(
        ConcurrencyTester $I,
        \Codeception\Example $example
    ) {
        $this->assertReverseResourceEditRace($example['writer'], (int)$example['status']);
    }

    /**
     * @example {"writer":"create","status":201}
     * @example {"writer":"submit","status":200}
     */
    public function testPausedSourceSweepAllowsNewSubmissionWriters(ConcurrencyTester $I, \Codeception\Example $example)
    {
        $this->assertSourceSweepRace($example['writer'], (int)$example['status']);
    }

    public function testConcurrentCreatesForSameCourseLeaveOneDraft(ConcurrencyTester $I)
    {
        $ownerId = $this->newOwnerId('same-course');
        $data = $this->writerData('same-course');
        $actor = ['user_id' => $ownerId, 'role' => 'staff'];

        foreach (['first', 'second'] as $label) {
            $this->startOperation($label, 'faculty_submission_create', [
                'actor' => $actor,
                'data' => $data,
                'pause_course_discovery' => true,
            ]);
        }
        foreach (['first', 'second'] as $label) {
            $this->supervisor->awaitPhase($label, 'discovered', 1);
        }
        foreach (['first', 'second'] as $label) {
            $this->supervisor->release($label, 'discovered', 1);
        }

        $frames = $this->finishWorkers(['first', 'second']);
        $results = [$frames['first']['result'], $frames['second']['result']];
        $statuses = array_column($results, 'status');
        sort($statuses, SORT_NUMERIC);
        Assert::assertSame([200, 201], $statuses);
        $existingResponses = array_values(array_filter($results, function ($result) {
            return $result['status'] === 200;
        }));
        Assert::assertCount(1, $existingResponses);
        Assert::assertTrue($existingResponses[0]['body']['existing'] ?? false);
        foreach ($results as $result) {
            Assert::assertNotEmpty($result['body']['submission_uuid']);
        }
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM faculty_submissions WHERE shibboleth_user_id = :owner '
            . 'AND course_code = :course AND term_code = :term AND section = :section',
            [
                ':owner' => $ownerId,
                ':course' => $data['courseInfo']['courseCode'],
                ':term' => $data['courseInfo']['term'],
                ':section' => $data['courseInfo']['section'],
            ]
        )->queryScalar());
        $storedUuid = \Yii::$app->db->createCommand(
            'SELECT submission_uuid FROM faculty_submissions WHERE shibboleth_user_id = :owner '
            . 'AND course_code = :course AND term_code = :term AND section = :section',
            [
                ':owner' => $ownerId,
                ':course' => $data['courseInfo']['courseCode'],
                ':term' => $data['courseInfo']['term'],
                ':section' => $data['courseInfo']['section'],
            ]
        )->queryScalar();
        Assert::assertSame([$storedUuid, $storedUuid], array_column(array_column($results, 'body'), 'submission_uuid'));
    }

    /**
     * @example {"order":"update-first"}
     * @example {"order":"promote-first"}
     */
    public function testDraftUpdateAndPromotionSerializeOnTheSubmissionRow(
        ConcurrencyTester $I,
        \Codeception\Example $example
    ) {
        $this->assertDraftPromotionRace($example['order']);
    }

    public function testConcurrentPromotionRejectsTheLockedDraftLoser(ConcurrencyTester $I)
    {
        $this->assertConcurrentPromotions();
    }
}
