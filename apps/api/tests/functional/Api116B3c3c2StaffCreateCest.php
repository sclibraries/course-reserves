<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api116AFixture.php';
require_once __DIR__ . '/../_support/Api119A3MutationCommand.php';

use app\services\FolioService;
use app\services\GoogleDocFetcher;
use app\services\GoogleDocFetcherInterface;
use PHPUnit\Framework\Assert;

/** Staff submission retries preserve the syllabus file and report exhausted contention. */
class Api116B3c3c2StaffCreateCest extends BaseFunctionalCest
{
    private $restore;
    private $fixture;
    private $prefix;
    private $folio;
    private $previousFetcherDefinition;
    private $commandClass;
    private $folderNames = [];
    private $filesBefore = [];
    private $materialTypeName;

    public function _before(FunctionalTester $I)
    {
        $this->restore = Api116B1CommittedConnection::swap();
        parent::_before($I);
        $this->prefix = 'test-api116b3c3c2-' . substr(md5(uniqid('', true)), 0, 8) . '-';
        $this->fixture = new Api116AFixture($this->prefix);
        $this->filesBefore = $this->storedFiles();
        $this->previousFetcherDefinition = \Yii::$container->getDefinitions()[GoogleDocFetcherInterface::class];
        $this->folio = new TestApi116B3c3c2FolioService();
        \Yii::$container->set(FolioService::class, $this->folio);
        \Yii::$container->set(GoogleDocFetcherInterface::class, $this->googleFetcher());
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
            $this->cleanupSubmissions();
            if ($this->materialTypeName !== null) {
                \Yii::$app->db->createCommand()->delete('material_types', ['name' => $this->materialTypeName])->execute();
            }
            $this->fixture->cleanup();
            foreach ($this->folderNames as $folderName) {
                \Yii::$app->db->createCommand()->delete('folders', ['name' => $folderName])->execute();
            }
            $this->removeNewFiles();
        } finally {
            \Yii::$container->clear(FolioService::class);
            \Yii::$container->set(GoogleDocFetcherInterface::class, $this->previousFetcherDefinition);
            call_user_func($this->restore);
        }
    }

    public function deadlockAfterSyllabusWriteReplaysWithOneRowAndFile(FunctionalTester $I)
    {
        $payload = $this->prepareCase('replay');
        Api119A3MutationCommand::resetQueries();
        Api119A3MutationCommand::failNext('/^\s*INSERT\s+INTO\s+`?workflow_events`?/i', 1);

        $this->post($I, $payload);

        $I->seeResponseCodeIs(201);
        Assert::assertSame(1, Api119A3MutationCommand::matches());
        $this->assertAttemptReadsAndLockOrder(Api119A3MutationCommand::queries(), 2);
        $submissionId = $this->submissionId();
        Assert::assertNotNull($submissionId);
        Assert::assertSame(1, $this->rowCount('submission_syllabi', $submissionId));
        Assert::assertSame(1, $this->rowCount('workflow_events', $submissionId));
        $storedPath = \Yii::$app->db->createCommand(
            'SELECT stored_path FROM submission_syllabi WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar();
        Assert::assertFileExists(\Yii::getAlias('@runtime/syllabi') . DIRECTORY_SEPARATOR . $storedPath);
        Assert::assertCount(1, array_diff($this->storedFiles(), $this->filesBefore));
        Assert::assertSame(0, Api116B1CommittedConnection::level());
    }

    public function exhaustedDeadlocksReturnContentionAndRemoveSyllabusFile(FunctionalTester $I)
    {
        $payload = $this->prepareCase('exhaust');
        Api119A3MutationCommand::resetQueries();
        Api119A3MutationCommand::failNext('/^\s*INSERT\s+INTO\s+`?workflow_events`?/i', 3);

        $this->post($I, $payload);

        $I->seeResponseCodeIs(409);
        $response = $I->grabJsonResponse();
        Assert::assertSame('item_contention', $response['error_code']);
        Assert::assertNotEmpty($response['reference']);
        Assert::assertSame(3, Api119A3MutationCommand::matches());
        $this->assertAttemptReadsAndLockOrder(Api119A3MutationCommand::queries(), 3);
        Assert::assertNull($this->submissionId());
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM submission_syllabi s '
            . 'INNER JOIN faculty_submissions f ON f.submission_id = s.submission_id '
            . 'WHERE f.shibboleth_user_id = :owner',
            [':owner' => $this->prefix . 'faculty']
        )->queryScalar());
        Assert::assertSame($this->filesBefore, $this->storedFiles());
        Assert::assertSame(0, Api116B1CommittedConnection::level());
    }

    private function prepareCase($suffix)
    {
        $listingId = $this->prefix . 'listing-' . $suffix;
        $courseCode = $this->prefix . 'course-' . $suffix;
        $this->materialTypeName = $this->prefix . 'book-' . $suffix;
        $folderName = $this->prefix . 'Week 1-' . $suffix;
        $this->folderNames[] = $folderName;
        $listing = [
            'id' => $listingId, 'courseListingId' => $listingId, 'courseNumber' => $courseCode,
            'name' => 'Synthetic API-116B3c3c2 ' . $suffix, 'departmentId' => $this->prefix . 'department',
            'departmentObject' => ['name' => 'Synthetic Department'], 'sectionName' => '01',
            'courseListingObject' => [
                'termId' => $this->prefix . 'term-' . $suffix,
                'termObject' => ['name' => 'Fall 2027', 'startDate' => '2027-01-01T00:00:00.000Z',
                    'endDate' => '2027-12-31T00:00:00.000Z'],
                'locationId' => $this->prefix . 'location-' . $suffix,
                'locationObject' => ['name' => 'Synthetic Library'],
            ],
        ];
        $this->folio->listing = $listing;
        \Yii::$app->db->createCommand()->insert('material_types', ['name' => $this->materialTypeName])->execute();
        $this->fixture->createCourseOffering([
            'course_name' => $listing['name'],
            'course_number' => $courseCode,
            'department_id' => $listing['departmentId'],
            'department_name' => $listing['departmentObject']['name'],
            'location_id' => $listing['courseListingObject']['locationId'],
            'location_name' => $listing['courseListingObject']['locationObject']['name'],
        ], [
            'folio_course_id' => $listingId,
            'term_id' => $listing['courseListingObject']['termId'],
            'term_name' => 'Stale term name',
            'section_name' => '99',
        ]);

        return [
            'folio_course_listing_id' => $listingId,
            'instructor_username' => $this->prefix . 'faculty@example.test',
            'instructor_display_name' => 'Synthetic API-116B3c3c2 Instructor',
            'courseInfo' => ['courseCode' => $courseCode, 'courseTitle' => $listing['name'], 'term' => 'Fall 2027',
                'section' => '01'],
            'folders' => [['id' => 'week-1', 'title' => $folderName, 'display_order' => 0]],
            'items' => [['resource_data' => ['title' => 'Synthetic retry item', 'materialType' => $this->materialTypeName],
                'folder_uuid' => 'week-1', 'display_order' => 0]],
            'syllabus' => ['google_doc_url' => 'https://docs.google.com/document/d/Abcdefghijklmnopqrstuvwxyz_1234567890/edit'],
        ];
    }

    private function assertAttemptReadsAndLockOrder(array $queries, $attempts)
    {
        $lockPattern = '/SELECT [`]?offering_id[`]? FROM [`]?course_offerings[`]? '
            . 'WHERE [`]?offering_id[`]? IN\s*\([^)]*\) ORDER BY [`]?offering_id[`]? FOR UPDATE/i';
        $targetPattern = '/SELECT offering_id, course_id FROM [`]?course_offerings[`]? '
            . 'WHERE folio_course_id/i';
        $targetChecks = $this->matchingIndexes($queries, $targetPattern);
        Assert::assertCount($attempts, $targetChecks, 'Each attempt must discover the target before writing.');
        foreach ($targetChecks as $attempt => $start) {
            $end = $targetChecks[$attempt + 1] ?? count($queries);
            $segment = array_slice($queries, $start, $end - $start);
            $offeringLocks = $this->matchingIndexes($segment, $lockPattern);
            Assert::assertNotEmpty($offeringLocks, 'Known offerings must be locked after discovery.');
            $write = $this->matchingIndexes($segment, '/INSERT INTO [`]?faculty_submissions[`]?/i');
            Assert::assertCount(1, $write);
            Assert::assertGreaterThan(0, $offeringLocks[0], 'Offerings are discovered before they are locked.');
            Assert::assertLessThan($write[0], $offeringLocks[0], 'The offering lock must precede the first write.');
            $courseLocks = $this->matchingIndexes($segment,
                '/SELECT [`]?course_id[`]? FROM [`]?courses[`]? WHERE [`]?course_id[`]? IN.*FOR UPDATE/i');
            Assert::assertCount(1, $courseLocks, 'Known courses must be locked by id after offering locks.');
            Assert::assertGreaterThan($offeringLocks[0], $courseLocks[0]);
            Assert::assertLessThan($write[0], $courseLocks[0]);
            Assert::assertSame(1, count($this->matchingIndexes($segment,
                '/SELECT \* FROM [`]?faculty_submissions[`]?.*shibboleth_user_id.*FOR UPDATE/i')));
            Assert::assertSame(1, count($this->matchingIndexes($segment,
                '/SELECT [`]?material_type_id[`]? FROM [`]?material_types[`]?.*FOR UPDATE/i')));
            $duplicateRead = $this->matchingIndexes($segment,
                '/SELECT \* FROM [`]?faculty_submissions[`]?.*shibboleth_user_id.*FOR UPDATE/i');
            $typeRead = $this->matchingIndexes($segment,
                '/SELECT [`]?material_type_id[`]? FROM [`]?material_types[`]?.*FOR UPDATE/i');
            Assert::assertLessThan($write[0], $duplicateRead[0]);
            Assert::assertLessThan($typeRead[0], $write[0]);
        }
    }

    private function matchingIndexes(array $queries, $pattern)
    {
        $matches = [];
        foreach ($queries as $index => $sql) {
            if (preg_match($pattern, $sql)) $matches[] = $index;
        }
        return $matches;
    }

    private function post(FunctionalTester $I, array $payload)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token());
        $I->sendJsonRequest('POST', 'staff-entered-submission/create', $payload);
    }

    private function token()
    {
        $now = time();
        return \Firebase\JWT\JWT::encode([
            'iat' => $now, 'exp' => $now + 3600, 'username' => $this->prefix . 'staff', 'role' => 'staff',
            'id' => '999116332', 'full_name' => 'Synthetic API-116B3c3c2 Staff',
            'email' => $this->prefix . 'staff@example.test', 'institution' => 'SM',
        ], getenv('JWT_SECRET_KEY'), 'HS256');
    }

    private function googleFetcher()
    {
        return new GoogleDocFetcher('https://docs.google.com', function () {
            return ['status' => 200, 'headers' => ['content-type' => 'text/plain; charset=utf-8'],
                'body' => 'Synthetic API-116B3c3c2 syllabus text'];
        });
    }

    private function submissionId()
    {
        $id = \Yii::$app->db->createCommand(
            'SELECT submission_id FROM faculty_submissions WHERE shibboleth_user_id = :owner',
            [':owner' => $this->prefix . 'faculty']
        )->queryScalar();
        return $id === false ? null : $id;
    }

    private function rowCount($table, $submissionId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE submission_id = :id', [':id' => $submissionId]
        )->queryScalar();
    }

    private function storedFiles()
    {
        $files = glob(\Yii::getAlias('@runtime/syllabi') . DIRECTORY_SEPARATOR . '*') ?: [];
        sort($files);
        return array_map('basename', $files);
    }

    private function cleanupSubmissions()
    {
        $db = \Yii::$app->db;
        $ids = $db->createCommand(
            'SELECT submission_id FROM faculty_submissions WHERE shibboleth_user_id LIKE :owner',
            [':owner' => $this->prefix . 'faculty%']
        )->queryColumn();
        if ($ids) {
            $paths = $db->createCommand(
                'SELECT stored_path FROM submission_syllabi WHERE submission_id IN ('
                . implode(',', array_map('intval', $ids)) . ')'
            )->queryColumn();
            foreach ([
                'workflow_events', 'submission_syllabi', 'submission_communications', 'submission_metadata',
                'submission_publication_state', 'submission_new_resources', 'submission_reuse_resources',
                'submission_folders',
            ] as $table) {
                $db->createCommand()->delete($table, ['submission_id' => $ids])->execute();
            }
            $db->createCommand()->delete('faculty_submissions', ['submission_id' => $ids])->execute();
            foreach ($paths as $path) {
                $stored = \Yii::getAlias('@runtime/syllabi') . DIRECTORY_SEPARATOR . basename($path);
                if (is_file($stored)) @unlink($stored);
            }
        }
    }

    private function removeNewFiles()
    {
        foreach (array_diff($this->storedFiles(), $this->filesBefore) as $file) {
            $path = \Yii::getAlias('@runtime/syllabi') . DIRECTORY_SEPARATOR . $file;
            if (is_file($path)) @unlink($path);
        }
    }
}

class TestApi116B3c3c2FolioService
{
    public $listing;

    public function searchCoursesStrict($query)
    {
        return $this->listing;
    }

    public function searchTerms()
    {
        return [];
    }
}
