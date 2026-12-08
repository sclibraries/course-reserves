<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api116AFixture.php';
require_once __DIR__ . '/../_support/Api119A3MutationCommand.php';

use PHPUnit\Framework\Assert;
use app\services\ResourceReuseService;
use app\services\Transactional;

/** Legacy and POST reuse contract checks for retry and publication locking. */
class Api119A6ResourceReuseCest extends Api116ADestinationRegistryTestBase
{
    private $restore;
    private $originalUrlManager;
    private $commandClass;
    private $extraResourceIds = [];

    public function _before(FunctionalTester $I)
    {
        $this->restore = Api116B1CommittedConnection::swap();
        parent::_before($I);
        $this->originalUrlManager = $this->useProductionRouter();
        $db = \Yii::$app->db;
        $this->commandClass = $db->commandClass;
        $db->commandClass = Api119A3MutationCommand::class;
        Api119A3MutationCommand::clearConfiguration();
    }

    public function _after(FunctionalTester $I)
    {
        Api119A3MutationCommand::clearConfiguration();
        \Yii::$app->db->commandClass = $this->commandClass;
        try {
            foreach ($this->extraResourceIds as $resourceId) {
                \Yii::$app->db->createCommand()->delete('course_resources', ['resource_id' => $resourceId])->execute();
                \Yii::$app->db->createCommand()->delete('resources', ['resource_id' => $resourceId])->execute();
            }
            parent::_after($I);
        } finally {
            $this->restoreProductionRouter($this->originalUrlManager);
            call_user_func($this->restore);
        }
    }

    public function legacyGetUsesModelRulesAndPreservesItsFailureStatus(FunctionalTester $I)
    {
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'legacy-duplicate');
        $this->request($I, 'GET', 'offering-link/link-existing-resources', [], []);
        $I->seeResponseCodeIs(422);
        Assert::assertSame([
            ['field' => 'offering_id', 'message' => 'Course Offering ID cannot be blank.'],
            ['field' => 'resource_id', 'message' => 'Resource ID cannot be blank.'],
        ], $this->response($I));

        $this->request($I, 'GET', 'offering-link/link-existing-resources', [], [
            'offering_id' => ' ', 'resource_id' => $pointer['resource_id'],
        ]);
        $I->seeResponseCodeIs(422);
        Assert::assertSame([
            ['field' => 'offering_id', 'message' => 'Course Offering ID cannot be blank.'],
        ], $this->response($I));

        $resourceId = $this->createResource('legacy-plus');
        $this->request($I, 'GET', 'offering-link/link-existing-resources', [], [
            'offering_id' => '+' . $this->offering, 'resource_id' => '+' . $resourceId,
        ]);
        $I->seeResponseCodeIs(201);
        Assert::assertSame(1, $this->associationCount($this->offering, $resourceId));

        $this->request($I, 'GET', 'offering-link/link-existing-resources', [], [
            'offering_id' => $this->offering, 'resource_id' => $pointer['resource_id'],
        ]);
        $I->seeResponseCodeIs(400);
        Assert::assertSame('Already on this course', $this->response($I)['message']);
        Assert::assertSame(1, $this->associationCount($this->offering, $pointer['resource_id']));

        $this->request($I, 'GET', 'offering-link/link-existing-resources', [], [
            'offering_id' => $this->offering, 'resource_id' => '999990001',
        ]);
        $I->seeResponseCodeIs(400);
        Assert::assertSame('Resource not found.', $this->response($I)['message']);
    }

    public function publishedDuplicateIsDecidedBeforeAnyAssociationInsert(FunctionalTester $I)
    {
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'published-duplicate');
        $item = $this->fixtures->createItem('published-duplicate', $this->offering);
        $destinationId = $this->insertDestination($pointer);
        $this->success(Transactional::run(function () use ($item, $destinationId) {
            return $this->registry()->attach(Api116AFixture::itemKey($item), $destinationId);
        }));
        $courseResourceBefore = \Yii::$app->db->createCommand(
            'SELECT * FROM course_resources WHERE course_resource_id = :id',
            [':id' => $pointer['course_resource_id']]
        )->queryOne();
        $destinationBefore = $this->destinationRow($destinationId);
        $attachmentsBefore = \Yii::$app->db->createCommand(
            'SELECT * FROM publication_attachments WHERE destination_id = :id ORDER BY id',
            [':id' => $destinationId]
        )->queryAll();
        Assert::assertNotEmpty($attachmentsBefore);
        Assert::assertSame('1', (string)$attachmentsBefore[0]['live']);
        $registryBefore = $this->publicationRegistryCounts();
        Api119A3MutationCommand::resetQueries();

        $this->request($I, 'POST', 'offering-link/link-existing-resources', [
            'offering_id' => $this->offering, 'resource_id' => $pointer['resource_id'],
        ], []);

        $I->seeResponseCodeIs(409);
        Assert::assertSame('Already on this course', $this->response($I)['message']);
        Assert::assertSame(0, count(array_filter(Api119A3MutationCommand::queries(), function ($sql) {
            return preg_match('/^\s*INSERT\s+INTO\s+`?course_resources`?/i', $sql);
        })));
        Assert::assertSame($courseResourceBefore, \Yii::$app->db->createCommand(
            'SELECT * FROM course_resources WHERE course_resource_id = :id',
            [':id' => $pointer['course_resource_id']]
        )->queryOne());
        Assert::assertSame($destinationBefore, $this->destinationRow($destinationId));
        $attachmentsAfter = \Yii::$app->db->createCommand(
            'SELECT * FROM publication_attachments WHERE destination_id = :id ORDER BY id',
            [':id' => $destinationId]
        )->queryAll();
        Assert::assertSame($attachmentsBefore, $attachmentsAfter);
        Assert::assertSame(
            $attachmentsBefore[0]['attached_snapshot_json'],
            $attachmentsAfter[0]['attached_snapshot_json']
        );
        Assert::assertSame($registryBefore, $this->publicationRegistryCounts());
    }

    public function reuseRetriesOnlyAfterVisibleInsertAndLegacyExhaustionIsContention(FunctionalTester $I)
    {
        $container = \Yii::$container;
        $definitions = $container->getDefinitions();
        $hadDefinition = array_key_exists(ResourceReuseService::class, $definitions);
        $previous = $definitions[ResourceReuseService::class] ?? null;
        $probe = null;
        $container->set(ResourceReuseService::class, function ($container, $params, $config) use (&$probe) {
            return new ResourceReuseService($probe);
        });
        try {
            $resourceId = $this->createResource('post-retry');
            $registryBefore = $this->publicationRegistryCounts();
            $probe = $this->afterInsertProbe(2, $this->offering, $resourceId);
            $this->request($I, 'POST', 'offering-link/link-existing-resources', [
                'offering_id' => $this->offering, 'resource_id' => $resourceId,
            ], []);
            $I->seeResponseCodeIs(201);
            Assert::assertSame(2, $probe->injected);
            Assert::assertSame(1, $this->associationCount($this->offering, $resourceId));
            Assert::assertSame($registryBefore, $this->publicationRegistryCounts());

            $failedPostId = $this->createResource('post-exhausted');
            $probe = $this->afterInsertProbe(3, $this->offering, $failedPostId);
            $this->request($I, 'POST', 'offering-link/link-existing-resources', [
                'offering_id' => $this->offering, 'resource_id' => $failedPostId,
            ], []);
            $I->seeResponseCodeIs(409);
            $this->assertContention($this->response($I));
            Assert::assertSame(3, $probe->injected);
            Assert::assertSame(0, $this->associationCount($this->offering, $failedPostId));

            $failedGetId = $this->createResource('get-exhausted');
            $probe = $this->afterInsertProbe(3, $this->offering, $failedGetId);
            $this->request($I, 'GET', 'offering-link/link-existing-resources', [], [
                'offering_id' => $this->offering, 'resource_id' => $failedGetId,
            ]);
            $I->seeResponseCodeIs(409);
            $this->assertContention($this->response($I));
            Assert::assertSame(3, $probe->injected);
            Assert::assertSame(0, $this->associationCount($this->offering, $failedGetId));
        } finally {
            if ($hadDefinition) {
                $container->set(ResourceReuseService::class, $previous);
            } else {
                $container->clear(ResourceReuseService::class);
            }
        }
    }

    private function afterInsertProbe($failures, $offeringId, $resourceId)
    {
        return new class($failures, $offeringId, $resourceId) implements \app\services\PublicationDestinationProbe {
            private $remaining;
            private $offeringId;
            private $resourceId;
            public $injected = 0;

            public function __construct($remaining, $offeringId, $resourceId)
            {
                $this->remaining = $remaining;
                $this->offeringId = $offeringId;
                $this->resourceId = $resourceId;
            }

            public function checkpoint($phase, $attempt, array $context = [])
            {
                if ($phase !== 'after_insert' || $this->remaining === 0) {
                    return;
                }
                Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
                    'SELECT COUNT(*) FROM course_resources WHERE offering_id = :offering '
                    . 'AND resource_id = :resource',
                    [':offering' => $this->offeringId, ':resource' => $this->resourceId]
                )->queryScalar(), 'The injected failure must follow the pair insert on this connection.');
                $this->remaining--;
                $this->injected++;
                $previous = new \PDOException('Synthetic deadlock after course-resource insert.');
                $previous->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
                throw \Yii::$app->db->getSchema()->convertException($previous, 'INSERT INTO course_resources');
            }
        };
    }

    private function createResource($suffix)
    {
        $name = 'test-api119a6b-' . $suffix . '-' . substr(md5(uniqid('', true)), 0, 8);
        \Yii::$app->db->createCommand()->insert('resources', [
            'name' => $name, 'item_url' => 'https://example.test/' . $name,
        ])->execute();
        $id = (int)\Yii::$app->db->getLastInsertID();
        $this->extraResourceIds[] = $id;
        return $id;
    }

    private function associationCount($offeringId, $resourceId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE offering_id = :offering AND resource_id = :resource',
            [':offering' => $offeringId, ':resource' => $resourceId]
        )->queryScalar();
    }

    private function assertContention(array $body)
    {
        $keys = array_keys($body);
        sort($keys);
        Assert::assertSame(['error_code', 'reference'], $keys);
        Assert::assertSame('item_contention', $body['error_code']);
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $body['reference']));
    }
}
