<?php

require_once __DIR__ . '/../_support/Api116AFixture.php';
require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api119A3MutationCommand.php';
require_once __DIR__ . '/../_support/Api116B3c1b2ReactivateRetrySupport.php';

use PHPUnit\Framework\Assert;
use Api116B3c1b3CopyForwardAssertions as Cfa;

/** Whole-write retry and exhaustion coverage for course reactivation. */
class Api116B3c1b2ReactivateRetryCest extends Api109FunctionalCest
{
    use Api116B3c1b2ReactivateRetrySupport;

    protected $prefix = 'test-api116b3c1b2-';
    private $fixtures;
    private $restore;
    private $commandClass;
    private $extraOfferingIds = [];
    private $targetKeys = [];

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
            $this->cleanupForwardRows();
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
        Yii::$app->db->createCommand()->update('course_resources', [
            'use_resource_visibility' => 2,
            'start_visibility' => null,
            'end_visibility' => null,
            'use_primary_link_visibility' => 2,
            'primary_link_start_visibility' => null,
            'primary_link_end_visibility' => null,
        ], ['course_resource_id' => $sourceResources[1]['course_resource_id']])->execute();
        $registryBefore = $this->withUnforced(function ($db) {
            return Cfa::publicationCounts($db);
        });
        Api119A3MutationCommand::resetQueries();
        Api119A3MutationCommand::failAfterNext(
            $this->failOnResourceInsert($sourceResources[1]['resource_id']),
            1
        );

        $this->sendReactivateRequest(
            $I,
            'POST',
            'course/reactivate-course',
            $this->payload($course['permanent_course_uuid'], 'retry')
        );

        $I->seeResponseCodeIs(200);
        Assert::assertSame(1, Api119A3MutationCommand::matches());
        $queries = Api119A3MutationCommand::queries();
        $this->assertFailureAfterStatement($queries, $this->failOnResourceInsert($sourceResources[1]['resource_id']));
        $this->assertDecidingReadsAreCurrent($queries, 2);
        $body = $this->response($I);
        $this->withUnforced(function ($db) use ($course, $source, $sourceResources, $body, $registryBefore) {
            $target = $this->target($course['course_id'], 'retry', $db);
            Assert::assertNotFalse($target);
            Assert::assertSame((string)$target['offering_id'], (string)$body['offering_id']);
            Assert::assertSame(1, $this->targetCount($course['course_id'], 'retry', $db));
            foreach ($sourceResources as $index => $sourceResource) {
                Assert::assertSame(1, Cfa::pairCount($target['offering_id'], $sourceResource['resource_id'], $db));
                if ($index === 1) {
                    $copy = $db->createCommand(
                        'SELECT * FROM course_resources WHERE offering_id = :offering_id '
                        . 'AND resource_id = :resource_id',
                        [':offering_id' => $target['offering_id'], ':resource_id' => $sourceResource['resource_id']]
                    )->queryOne();
                    Assert::assertSame('0', $copy['use_resource_visibility']);
                    Assert::assertNull($copy['start_visibility']);
                    Assert::assertNull($copy['end_visibility']);
                    Assert::assertSame('0', $copy['use_primary_link_visibility']);
                    Assert::assertNull($copy['primary_link_start_visibility']);
                    Assert::assertNull($copy['primary_link_end_visibility']);
                }
            }
            Assert::assertSame(
                $this->prefix . 'retry updated course',
                $this->course($course['course_id'], $db)['course_name']
            );
            Assert::assertSame(
                $this->prefix . 'updated department',
                $this->course($course['course_id'], $db)['department_name']
            );
            Assert::assertSame(
                (string)$source['offering_id'],
                $this->sourceOffering($course['course_id'], 'retry', $db)['offering_id']
            );
            Assert::assertSame($registryBefore, Cfa::publicationCounts($db));
        });
    }

    public function testThreeDeadlocksReturnContentionAndLeaveNoWrites(FunctionalTester $I)
    {
        list($course, $source, $sourceResources) = $this->courseWithSource('exhausted');
        $courseBefore = $this->withUnforced(function ($db) use ($course) {
            return $this->course($course['course_id'], $db);
        });
        $registryBefore = $this->withUnforced(function ($db) {
            return Cfa::publicationCounts($db);
        });
        Api119A3MutationCommand::resetQueries();
        Api119A3MutationCommand::failAfterNext(
            $this->failOnResourceInsert($sourceResources[1]['resource_id']),
            3
        );

        $this->sendReactivateRequest(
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
        $queries = Api119A3MutationCommand::queries();
        $this->assertFailureAfterStatement($queries, $this->failOnResourceInsert($sourceResources[1]['resource_id']));
        $this->assertDecidingReadsAreCurrent($queries, 3);
        $this->withUnforced(function ($db) use ($course, $source, $sourceResources, $courseBefore, $registryBefore) {
            Assert::assertSame($courseBefore, $this->course($course['course_id'], $db));
            Assert::assertSame(0, $this->targetCount($course['course_id'], 'exhausted', $db));
            Assert::assertSame(0, $this->pairCountForTerm($course['course_id'], 'exhausted', $db));
            foreach ($sourceResources as $sourceResource) {
                Assert::assertSame(1, Cfa::pairCount($source['offering_id'], $sourceResource['resource_id'], $db));
            }
            Assert::assertSame($registryBefore, Cfa::publicationCounts($db));
        });
    }

    public function testDuplicateOnReusedTargetUpdateKeepsLegacyServerErrorAndRollsBack(FunctionalTester $I)
    {
        list($course) = $this->courseWithSource('update-collision');
        $db = Yii::$app->db;
        $targetFolio = $this->prefix . 'update-collision-target-folio';
        $targetTerm = $this->targetTerm('update-collision');
        $db->createCommand()->update('course_offerings', [
            'folio_course_id' => $targetFolio,
            'term_id' => $targetTerm,
            'term_name' => 'Prior term',
            'section_name' => '01',
        ], ['offering_id' => $course['offering_id']])->execute();
        $db->createCommand()->insert('course_offerings', [
            'course_id' => $course['course_id'],
            'folio_course_id' => null,
            'term_id' => $targetTerm,
            'term_name' => 'Prior term',
            'section_name' => '02',
        ])->execute();
        $this->extraOfferingIds[] = (int)$db->getLastInsertID();
        $before = $this->withUnforced(function ($db) use ($course) {
            return [
                'course' => $this->course($course['course_id'], $db),
                'offerings' => $db->createCommand(
                    'SELECT * FROM course_offerings WHERE course_id = :id ORDER BY offering_id',
                    [':id' => $course['course_id']]
                )->queryAll(),
                'resource_pairs' => $this->resourcePairsForCourse($course['course_id'], $db),
                'publication_counts' => Cfa::publicationCounts($db),
            ];
        });
        $payload = $this->payload($course['permanent_course_uuid'], 'update-collision');
        $payload['params']['courseOfferings']['offering']['section_name'] = '02';

        $this->sendReactivateRequest($I, 'POST', 'course/reactivate-course', $payload);

        $I->seeResponseCodeIs(500);
        $body = $this->response($I);
        Assert::assertSame('Internal Server Error', $body['name']);
        Assert::assertSame(0, $body['code']);
        Assert::assertSame(500, $body['status']);
        Assert::assertStringStartsWith('Reactivate failed: ', $body['message']);
        $this->withUnforced(function ($db) use ($course, $before) {
            Assert::assertSame($before['course'], $this->course($course['course_id'], $db));
            Assert::assertSame($before['offerings'], $db->createCommand(
                'SELECT * FROM course_offerings WHERE course_id = :id ORDER BY offering_id',
                [':id' => $course['course_id']]
            )->queryAll());
            Assert::assertSame(
                $before['resource_pairs'],
                $this->resourcePairsForCourse($course['course_id'], $db)
            );
            Assert::assertSame($before['publication_counts'], Cfa::publicationCounts($db));
        });
    }

    public function testInsertDuplicateReplaysAndCreatesOneTarget(FunctionalTester $I)
    {
        list($course, $source, $sourceResources) = $this->courseWithSource('insert-1062');
        Api119A3MutationCommand::resetQueries();
        Api119A3MutationCommand::failWithCode('/^INSERT\\s+INTO\\s+`?course_offerings`?/i', 1062, 1);

        $this->sendReactivateRequest(
            $I,
            'POST',
            'course/reactivate-course',
            $this->payload($course['permanent_course_uuid'], 'insert-1062')
        );

        $I->seeResponseCodeIs(200);
        Assert::assertSame(1, Api119A3MutationCommand::matches());
        $this->assertDecidingReadsAreCurrent(Api119A3MutationCommand::queries(), 2);
        $targetInserts = array_filter(Api119A3MutationCommand::queries(), function ($sql) {
            return preg_match('/^INSERT\\s+INTO\\s+`?course_offerings`?/i', trim($sql));
        });
        Assert::assertCount(2, $targetInserts, 'The first 1062 and the successful retry must both target the insert.');
        $this->withUnforced(function ($db) use ($course, $source, $sourceResources) {
            Assert::assertSame(1, $this->targetCount($course['course_id'], 'insert-1062', $db));
            $target = $this->target($course['course_id'], 'insert-1062', $db);
            foreach ($sourceResources as $sourceResource) {
                Assert::assertSame(1, Cfa::pairCount($target['offering_id'], $sourceResource['resource_id'], $db));
                Assert::assertSame(1, Cfa::pairCount($source['offering_id'], $sourceResource['resource_id'], $db));
            }
        });
    }

    public function testUuidChangeAfterResolutionReturnsNotFoundWithoutReactivationWrites(FunctionalTester $I)
    {
        list($course, $source, $sourceResources) = $this->courseWithSource('uuid-race');
        $replacementUuid = $this->syntheticUuid();
        $courseBefore = $this->withUnforced(function ($db) use ($course) {
            return $this->course($course['course_id'], $db);
        });
        $changed = false;
        Api119A3MutationCommand::resetQueries();
        Api119A3MutationCommand::beforeNextQuery(
            '/^SELECT\\s+.*FROM\\s+`?course_offerings`?\\s+WHERE\\s+`?offering_id`?\\s+IN\\b/i',
            function () use ($course, $replacementUuid, &$changed) {
                $this->withUnforced(function ($db) use ($course, $replacementUuid) {
                    $db->createCommand()->update('courses', [
                        'permanent_course_uuid' => $replacementUuid,
                    ], ['course_id' => $course['course_id']])->execute();
                });
                $changed = true;
            }
        );

        $this->sendReactivateRequest(
            $I,
            'POST',
            'course/reactivate-course',
            $this->payload($course['permanent_course_uuid'], 'uuid-race')
        );

        $I->seeResponseCodeIs(404);
        $body = $this->response($I);
        Assert::assertSame('Not Found', $body['name']);
        Assert::assertSame('Course not found.', $body['message']);
        Assert::assertSame(0, $body['code']);
        Assert::assertSame(404, $body['status']);
        Assert::assertTrue($changed, 'The UUID must change after controller resolution and before the locked read.');
        $this->assertDecidingReadsAreCurrent(Api119A3MutationCommand::queries(), 1);
        $this->withUnforced(function ($db) use ($course, $source, $sourceResources, $courseBefore, $replacementUuid) {
            $after = $this->course($course['course_id'], $db);
            Assert::assertSame($replacementUuid, $after['permanent_course_uuid']);
            Assert::assertSame($courseBefore['course_name'], $after['course_name']);
            Assert::assertSame(0, $this->targetCount($course['course_id'], 'uuid-race', $db));
            foreach ($sourceResources as $sourceResource) {
                Assert::assertSame(1, Cfa::pairCount($source['offering_id'], $sourceResource['resource_id'], $db));
            }
        });
    }

}
