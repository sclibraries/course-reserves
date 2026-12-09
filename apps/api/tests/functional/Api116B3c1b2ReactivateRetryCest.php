<?php

require_once __DIR__ . '/../_support/Api116AFixture.php';
require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api119A3MutationCommand.php';

use PHPUnit\Framework\Assert;

/** Whole-write retry and exhaustion coverage for course reactivation. */
class Api116B3c1b2ReactivateRetryCest extends Api109FunctionalCest
{
    protected $prefix = 'test-api116b3c1b2-';
    private $fixtures;
    private $restore;
    private $commandClass;

    public function _before(FunctionalTester $I)
    {
        $this->restore = Api116B1CommittedConnection::swap();
        parent::_before($I);
        $this->fixtures = new Api116AFixture($this->prefix);
        $this->commandClass = Yii::$app->db->commandClass;
        Yii::$app->db->commandClass = Api119A3MutationCommand::class;
        Api119A3MutationCommand::clearConfiguration();
    }

    public function _after(FunctionalTester $I)
    {
        Api119A3MutationCommand::clearConfiguration();
        if ($this->commandClass !== null) {
            Yii::$app->db->commandClass = $this->commandClass;
        }
        try {
            if ($this->fixtures) {
                $this->fixtures->cleanup();
            }
            parent::_after($I);
        } finally {
            call_user_func($this->restore);
        }
    }

    public function testLateDeadlockReplaysCourseTargetAndCopiesOnce(FunctionalTester $I)
    {
        list($course, $source, $sourceResources) = $this->courseWithSource('retry');
        $registryBefore = $this->publicationCounts();
        Api119A3MutationCommand::resetQueries();
        Api119A3MutationCommand::failNext($this->failOnResourceInsert($sourceResources[1]['resource_id']), 1);

        $this->request(
            $I,
            'POST',
            'course/reactivate-course',
            $this->payload($course['permanent_course_uuid'], 'retry')
        );

        $I->seeResponseCodeIs(200);
        Assert::assertSame(1, Api119A3MutationCommand::matches());
        $this->assertDecidingReadsAreCurrent(Api119A3MutationCommand::queries(), 2);
        $body = $this->response($I);
        $target = $this->target($course['course_id'], 'retry');
        Assert::assertNotFalse($target);
        Assert::assertSame((string)$target['offering_id'], (string)$body['offering_id']);
        Assert::assertSame(1, $this->targetCount($course['course_id'], 'retry'));
        foreach ($sourceResources as $sourceResource) {
            Assert::assertSame(1, $this->pairCount($target['offering_id'], $sourceResource['resource_id']));
        }
        Assert::assertSame(
            $this->prefix . 'retry updated course',
            $this->course($course['course_id'])['course_name']
        );
        Assert::assertSame(
            $this->prefix . 'updated department',
            $this->course($course['course_id'])['department_name']
        );
        Assert::assertSame(
            (string)$source['offering_id'],
            $this->sourceOffering($course['course_id'], 'retry')['offering_id']
        );
        Assert::assertSame($registryBefore, $this->publicationCounts());
    }

    public function testThreeDeadlocksReturnContentionAndLeaveNoWrites(FunctionalTester $I)
    {
        list($course, $source, $sourceResources) = $this->courseWithSource('exhausted');
        $courseBefore = $this->course($course['course_id']);
        $registryBefore = $this->publicationCounts();
        Api119A3MutationCommand::resetQueries();
        Api119A3MutationCommand::failNext($this->failOnResourceInsert($sourceResources[1]['resource_id']), 3);

        $this->request(
            $I,
            'POST',
            'course/reactivate-course',
            $this->payload($course['permanent_course_uuid'], 'exhausted')
        );

        $I->seeResponseCodeIs(409);
        $body = $this->response($I);
        Assert::assertSame(['error_code', 'reference'], array_keys($body));
        Assert::assertSame('item_contention', $body['error_code']);
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $body['reference']));
        Assert::assertSame(3, Api119A3MutationCommand::matches());
        $this->assertDecidingReadsAreCurrent(Api119A3MutationCommand::queries(), 3);
        Assert::assertSame($courseBefore, $this->course($course['course_id']));
        Assert::assertSame(0, $this->targetCount($course['course_id'], 'exhausted'));
        Assert::assertSame(0, $this->pairCountForTerm($course['course_id'], 'exhausted'));
        foreach ($sourceResources as $sourceResource) {
            Assert::assertSame(1, $this->pairCount($source['offering_id'], $sourceResource['resource_id']));
        }
        Assert::assertSame($registryBefore, $this->publicationCounts());
    }

    private function courseWithSource($suffix)
    {
        $uuid = $this->syntheticUuid();
        $course = $this->fixtures->createCourseOffering([
            'permanent_course_uuid' => $uuid,
            'course_name' => $this->prefix . $suffix . ' original course',
            'course_number' => $this->prefix . $suffix,
            'department_id' => $this->prefix . 'original department',
            'department_name' => $this->prefix . 'original department name',
            'location_id' => $this->prefix . 'original location',
            'location_name' => $this->prefix . 'original location name',
        ], [
            'folio_course_id' => $this->prefix . $suffix . '-initial-folio',
            'term_id' => $this->prefix . $suffix . '-initial-term',
            'term_name' => 'Initial term',
            'section_name' => '01',
        ]);
        $course['permanent_course_uuid'] = $uuid;
        Yii::$app->db->createCommand()->insert('course_offerings', [
            'course_id' => $course['course_id'],
            'folio_course_id' => $this->prefix . $suffix . '-source-folio',
            'term_id' => $this->prefix . $suffix . '-source-term',
            'term_name' => 'Source term',
            'section_name' => '01',
            'start_date' => '2026-01-01 00:00:00',
            'end_date' => '2026-05-01 00:00:00',
        ])->execute();
        $source = ['offering_id' => (int)Yii::$app->db->getLastInsertID()];
        $resources = [
            $this->fixtures->createElectronicDestination($source['offering_id'], $suffix . '-copy-source-first'),
            $this->fixtures->createElectronicDestination($source['offering_id'], $suffix . '-copy-source-second'),
        ];
        return [$course, $source, $resources];
    }

    private function payload($uuid, $suffix)
    {
        return ['params' => [
            'permanentCourseUUID' => $uuid,
            'folioCourseId' => $this->prefix . $suffix . '-target-folio',
            'courseOfferings' => [
                'course' => [
                    'course_name' => $this->prefix . $suffix . ' updated course',
                    'department_id' => $this->prefix . 'updated department id',
                    'department_name' => $this->prefix . 'updated department',
                    'location_id' => $this->prefix . 'updated location id',
                    'location_name' => $this->prefix . 'updated location',
                ],
                'offering' => [
                    'folio_course_id' => $this->prefix . $suffix . '-target-folio',
                    'term_id' => $this->prefix . $suffix . '-target-term',
                    'term_name' => 'Target term',
                    'section_name' => '01',
                    'start_date' => '2037-01-10T00:00:00Z',
                    'end_date' => '2037-06-30T23:59:59Z',
                ],
            ],
        ]];
    }

    private function course($courseId)
    {
        return Yii::$app->db->createCommand(
            'SELECT * FROM courses WHERE course_id = :id', [':id' => $courseId]
        )->queryOne();
    }

    private function target($courseId, $suffix)
    {
        return Yii::$app->db->createCommand(
            'SELECT * FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id '
            . 'AND section_name = :section',
            [':course_id' => $courseId, ':term_id' => $this->prefix . $suffix . '-target-term', ':section' => '01']
        )->queryOne();
    }

    private function sourceOffering($courseId, $suffix)
    {
        return Yii::$app->db->createCommand(
            'SELECT offering_id FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id',
            [':course_id' => $courseId, ':term_id' => $this->prefix . $suffix . '-source-term']
        )->queryOne();
    }

    private function targetCount($courseId, $suffix)
    {
        return (int)Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id '
            . 'AND section_name = :section',
            [':course_id' => $courseId, ':term_id' => $this->prefix . $suffix . '-target-term', ':section' => '01']
        )->queryScalar();
    }

    private function pairCount($offeringId, $resourceId)
    {
        return (int)Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE offering_id = :offering_id AND resource_id = :resource_id',
            [':offering_id' => $offeringId, ':resource_id' => $resourceId]
        )->queryScalar();
    }

    private function failOnResourceInsert($resourceId)
    {
        return '~^INSERT\\s+INTO\\s+`?course_resources`?\\s*\\([^)]*\\)\\s*VALUES\\s*\\([^,]+,\\s*\'?' .
            preg_quote((string)$resourceId, '~') . '\'?\\s*,~i';
    }

    private function pairCountForTerm($courseId, $suffix)
    {
        return (int)Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resources cr INNER JOIN course_offerings co '
            . 'ON co.offering_id = cr.offering_id WHERE co.course_id = :course_id AND co.term_id = :term_id',
            [':course_id' => $courseId, ':term_id' => $this->prefix . $suffix . '-target-term']
        )->queryScalar();
    }

    private function publicationCounts()
    {
        $counts = [];
        foreach ([
            'publication_destinations', 'publication_attachments', 'submission_publication_state', 'workflow_events',
        ] as $table) {
            $counts[$table] = $this->publicationRowCount($table);
        }
        return $counts;
    }

    private function publicationRowCount($table)
    {
        return (int)Yii::$app->db->createCommand('SELECT COUNT(*) FROM ' . $table)->queryScalar();
    }

    private function assertDecidingReadsAreCurrent(array $queries, $attemptCount)
    {
        $discoveryIndexes = [];
        $lockIndexes = [];
        foreach ($queries as $index => $sql) {
            if (preg_match(
                '/^\\s*SELECT\\s+`?offering_id`?\\s+FROM\\s+`?course_offerings`?\\s+'
                . 'WHERE\\s+`?course_id`?\\s*=/i',
                $sql
            )) {
                $discoveryIndexes[] = $index;
            }
            if (preg_match(
                '/FROM `?course_offerings`? WHERE `?offering_id`? IN \\([^)]*\\) '
                . 'ORDER BY `?offering_id`? FOR UPDATE/i',
                $sql
            )) {
                $lockIndexes[] = $index;
            }
        }
        Assert::assertCount($attemptCount, $discoveryIndexes, 'Each attempt must discover the course offerings.');
        Assert::assertCount($attemptCount, $lockIndexes, 'Each attempt must lock the known offerings.');
        for ($attempt = 0; $attempt < $attemptCount; $attempt++) {
            Assert::assertLessThan($lockIndexes[$attempt], $discoveryIndexes[$attempt]);
            $end = $attempt + 1 < $attemptCount ? $discoveryIndexes[$attempt + 1] : count($queries);
            if ($attempt + 1 < $attemptCount) {
                Assert::assertLessThan($lockIndexes[$attempt + 1], $discoveryIndexes[$attempt + 1]);
            }
            Assert::assertLessThan($end, $lockIndexes[$attempt]);
            for ($index = $lockIndexes[$attempt] + 1; $index < $end; $index++) {
                $sql = $queries[$index];
                if (preg_match('/^\\s*SELECT\\b/i', $sql)
                    && preg_match('/\\bFROM `?(courses|course_offerings|course_resources)`?/i', $sql)) {
                    Assert::assertSame(
                        1,
                        preg_match('/\\bFOR\\s+UPDATE\\b/i', $sql),
                        'Deciding read must be current: ' . $sql
                    );
                }
            }
        }
    }
}
