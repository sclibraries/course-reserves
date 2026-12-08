<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api116B3CourseImportProbe.php';
require_once __DIR__ . '/../_support/Api116B3CourseImportFixture.php';

use PHPUnit\Framework\Assert;
use app\services\CourseResourceImportService;
use yii\console\ExitCode;

class Api116B3CourseImportCest extends BaseFunctionalCest
{
    private $restore;
    private $prefix;
    private $fixture;
    private $commandClass;

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->restore = Api116B1CommittedConnection::swap();
        $this->prefix = 'test-api116b3-import-' . substr(md5(uniqid('', true)), 0, 8) . '-';
        $baseId = 999000000 + random_int(100000, 999994);
        $materialType = 'test-api116b3-custom-' . str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $this->fixture = new Api116B3CourseImportFixture($this->prefix, $baseId, $materialType);
        $this->commandClass = Yii::$app->db->commandClass;
        Yii::$app->db->commandClass = Api119A3MutationCommand::class;
        Api119A3MutationCommand::clearConfiguration();
    }

    public function _after(FunctionalTester $I)
    {
        try {
            Api119A3MutationCommand::clearConfiguration();
            Yii::$app->db->commandClass = $this->commandClass;
            if ($this->fixture !== null) {
                $this->fixture->cleanup();
            }
        } finally {
            if ($this->restore !== null) {
                call_user_func($this->restore);
            }
        }
    }

    public function importResourcesCharacterizesLegacyOutputAndStoredFields(FunctionalTester $I)
    {
        $publicationCounts = $this->fixture->publicationCounts();
        $result = $this->runImport($this->fixture->csvFile());
        Assert::assertSame(ExitCode::OK, $result['status'], $result['errors']);
        foreach ([0, 1, 2] as $index) {
            Assert::assertSame(1, substr_count($result['output'], "Processing resource [{$index}]:"));
        }
        Assert::assertStringContainsString('Resource already exists (ID:', $result['output']);
        Assert::assertStringContainsString('Resource already linked to offering ID: '
            . $this->fixture->existingOfferingId, $result['output']);
        Assert::assertStringContainsString('No course found with legacy ID: ' . $this->fixture->unknownLegacyCourseId,
            $result['output']);
        Assert::assertStringContainsString(
            "Creating new material type: '{$this->fixture->materialType}'", $result['output']
        );
        Assert::assertSame(2, substr_count($result['output'], 'Created resource (ID:'));
        Assert::assertSame(2, substr_count($result['output'], 'Linked resource to course offering ID:'));
        Assert::assertStringContainsString('Processed: 3, Linked: 2, Not linked: 1', $result['output']);
        Assert::assertStringContainsString('Resource import completed successfully!', $result['output']);
        $resource = $this->fixture->resourceByName($this->prefix . 'new resource');
        $materialTypeId = (int)Yii::$app->db->createCommand(
            'SELECT material_type_id FROM material_types WHERE name = :name', [':name' => $this->fixture->materialType]
        )->queryScalar();
        Assert::assertNotFalse($resource);
        Assert::assertSame($this->prefix . 'new resource', $resource['name']);
        Assert::assertSame(1, (int)$resource['use_proxy']);
        Assert::assertSame($materialTypeId, (int)$resource['material_type_id']);
        Assert::assertSame(1, preg_match('/-\d{8}$/', $this->fixture->materialType));
        $mappingKeywords = '/(?:book|ebook|e-book|chapter|article|journal|paper|media|audio|video|dvd|cd|website|web|online|url|'
            . 'instructor|syllabus|handout)/i';
        Assert::assertSame(0, preg_match($mappingKeywords, $this->fixture->materialType));
        Assert::assertSame($publicationCounts, $this->fixture->publicationCounts());
        foreach ([$this->fixture->newLegacyResourceId, $this->fixture->existingLegacyResourceId,
            $this->fixture->unknownLegacyResourceId] as $id) {
            Assert::assertSame(1, $this->fixture->resourceCount($id));
        }
        Assert::assertSame(3, $this->fixture->courseResourceCount());
    }

    public function repeatImportPreservesPublishedPairAndSkipsExistingPairs(FunctionalTester $I)
    {
        $file = $this->fixture->csvFile();
        $published = $this->fixture->existingPairSnapshot();
        $first = $this->runImport($file);
        $before = $this->fixture->importedRowCounts();
        $second = $this->runImport($file);
        Assert::assertSame(ExitCode::OK, $first['status'], $first['errors']);
        Assert::assertSame(ExitCode::OK, $second['status'], $second['errors']);
        Assert::assertSame($before, $this->fixture->importedRowCounts());
        Assert::assertSame($published, $this->fixture->existingPairSnapshot());
        Assert::assertStringContainsString('Processed: 3, Linked: 0, Not linked: 1', $second['output']);
        Assert::assertSame(3, substr_count($second['output'], 'Resource already linked to offering ID:'));
    }

    public function offeringAddedAfterDiscoveryCausesReplayAndGetsOneLink(FunctionalTester $I)
    {
        $offeringId = null;
        $initialOfferingIds = $this->fixture->expectedOfferingIds();
        $probe = new Api116B3CourseImportProbe(function ($attempt) use (&$offeringId) {
            Assert::assertSame(1, $attempt);
            $connection = Api116B1CommittedConnection::open(Yii::$app->db, [PDO::ATTR_CASE => PDO::CASE_UPPER]);
            try {
                $connection->createCommand()->insert('course_offerings', [
                    'offering_uuid' => $this->syntheticUuid(), 'course_id' => $this->fixture->courseIds[0],
                    'folio_course_id' => $this->prefix . 'late-offering', 'term_id' => $this->prefix . 'late-term',
                    'term_name' => 'Synthetic test term', 'section_name' => '03',
                ])->execute();
                $offeringId = (int)$connection->getLastInsertID();
                $this->fixture->trackOffering($offeringId);
            } finally {
                $connection->close();
            }
        });
        $result = $this->runImport($this->fixture->csvFile(), $probe);
        Assert::assertSame(ExitCode::OK, $result['status'], $result['errors']);
        Assert::assertSame(2, $probe->attempts);
        $resourceId = (int)$this->fixture->resourceByName($this->prefix . 'new resource')['resource_id'];
        Assert::assertSame(1, (int)Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE offering_id = :offering AND resource_id = :resource',
            [':offering' => $offeringId, ':resource' => $resourceId]
        )->queryScalar());
        $this->assertFirstOfferingLockEachAttempt($probe, [
            $initialOfferingIds, array_merge($initialOfferingIds, [$offeringId]),
        ]);
    }

    public function importRetriesDeadlocksAndPrintsOnlyCommittedAttempt(FunctionalTester $I)
    {
        Api119A3MutationCommand::failNext('/^INSERT INTO `?course_resources`?/i', 2);
        $probe = new Api116B3CourseImportProbe();
        $result = $this->runImport($this->fixture->csvFile(), $probe);
        Assert::assertSame(ExitCode::OK, $result['status'], $result['errors']);
        Assert::assertSame(3, $probe->attempts);
        Assert::assertSame(2, Api119A3MutationCommand::matches());
        foreach ([0, 1, 2] as $index) {
            Assert::assertSame(1, substr_count($result['output'], "Processing resource [{$index}]:"));
        }
        Assert::assertSame(2, substr_count($result['output'], 'Created resource (ID:'));
        Assert::assertSame(1, substr_count($result['output'], 'Processed: 3, Linked: 2, Not linked: 1'));
        Assert::assertSame([1, 1, 3, 1], $this->fixture->importedRowCounts());
        $this->assertFirstOfferingLockEachAttempt($probe, array_fill(0, 3, $this->fixture->expectedOfferingIds()));
    }

    public function importExhaustionLogsReferenceAndRollsBack(FunctionalTester $I)
    {
        $logger = new \yii\log\Logger();
        $logger->flushInterval = 10000;
        $originalLogger = Yii::getLogger();
        Yii::setLogger($logger);
        try {
            $before = $this->fixture->importedRowCounts();
            Api119A3MutationCommand::failNext('/^INSERT INTO `?course_resources`?/i', 3);
            $probe = new Api116B3CourseImportProbe();
            $result = $this->runImport($this->fixture->csvFile(), $probe);
        } finally {
            Yii::setLogger($originalLogger);
        }
        Assert::assertSame(ExitCode::SOFTWARE, $result['status']);
        Assert::assertSame(3, $probe->attempts);
        Assert::assertSame($before, $this->fixture->importedRowCounts());
        Assert::assertStringContainsString('reference=', $result['errors']);
        Assert::assertStringNotContainsString('completed successfully', $result['output']);
        Assert::assertStringNotContainsString('Processing resource [0]:', $result['output']);
        preg_match('/reference=([A-Z2-9]+)/', $result['errors'], $printed);
        $logged = implode("\n", array_map(function ($message) { return $message[0]; }, $logger->messages));
        Assert::assertNotEmpty($printed[1] ?? null);
        Assert::assertStringContainsString('reference=' . $printed[1], $logged);
        Assert::assertStringContainsString('yii\\db\\Exception mysql_code=1213', $logged);
        Assert::assertStringContainsString('Synthetic deadlock after an earlier write.', $logged);
        $this->assertFirstOfferingLockEachAttempt($probe, array_fill(0, 3, $this->fixture->expectedOfferingIds()));
    }

    public function malformedRowsAndTransactionStartKeepLegacyExitCodes(FunctionalTester $I)
    {
        Assert::assertSame(ExitCode::SOFTWARE, $this->runImport($this->fixture->malformedCsvFile())['status']);
        $original = Yii::$app->db;
        Yii::$app->set('db', new class extends \yii\db\Connection {
            public function beginTransaction($isolationLevel = null)
            {
                throw new \yii\db\Exception('Synthetic transaction start failure.');
            }
        });
        try {
            $result = $this->runImport($this->fixture->csvFile());
        } finally {
            Yii::$app->set('db', $original);
        }
        Assert::assertSame(ExitCode::IOERR, $result['status']);
        Assert::assertStringContainsString('Could not start resource import transaction.', $result['errors']);
    }

    private function runImport($file, ?Api116B3CourseImportProbe $probe = null)
    {
        require_once __DIR__ . '/../_support/Api116B3CourseImportCommand.php';
        Api119A3MutationCommand::resetQueries();
        $command = new Api116B3CourseImportCommand('course-import', Yii::$app);
        $command->importService = new CourseResourceImportService($probe ?: new Api116B3CourseImportProbe());
        $status = $command->actionImportResources($file);
        return ['status' => $status, 'output' => $command->capturedOutput, 'errors' => $command->capturedErrors];
    }

    private function assertFirstOfferingLockEachAttempt(Api116B3CourseImportProbe $probe, array $expected)
    {
        $queries = Api119A3MutationCommand::queries();
        Assert::assertCount(count($expected), $probe->attemptQueryOffsets);
        foreach ($probe->attemptQueryOffsets as $index => $offset) {
            $end = $probe->attemptQueryOffsets[$index + 1] ?? count($queries);
            $attemptQueries = array_slice($queries, $offset, $end - $offset);
            $firstLock = null;
            $lockIndex = null;
            foreach ($attemptQueries as $queryIndex => $query) {
                if (preg_match('/\bFOR UPDATE\b/i', $query)) {
                    $firstLock = $query;
                    $lockIndex = $queryIndex;
                    break;
                }
            }
            Assert::assertNotNull($firstLock, 'Each attempt must issue a locking read.');
            Assert::assertSame(1, preg_match(
                '/^SELECT `offering_id` FROM `course_offerings` WHERE `offering_id` IN \(([^)]*)\).*FOR UPDATE$/i',
                $firstLock
            ));
            preg_match('/WHERE `offering_id` IN \(([^)]*)\)/i', $firstLock, $matches);
            preg_match_all('/\d+/', $matches[1], $ids);
            Assert::assertSame($expected[$index], array_map('intval', $ids[0]));
            foreach (array_slice($attemptQueries, 0, $lockIndex) as $query) {
                Assert::assertSame(0, preg_match('/^\s*INSERT\b/i', $query));
            }
        }
    }
}
