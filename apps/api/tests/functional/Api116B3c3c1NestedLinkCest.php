<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api116AFixture.php';
require_once __DIR__ . '/../_support/Api116B3c3c1InterleavingCommand.php';

use app\services\FolioService;
use app\services\GoogleDocFetcher;
use app\services\GoogleDocFetcherInterface;
use PHPUnit\Framework\Assert;

/** Exercises staff-entry linking when another committed writer changes the target during the attempt. */
class Api116B3c3c1NestedLinkCest extends BaseFunctionalCest
{
    private $prefix;
    private $restore;
    private $fixture;
    private $folio;
    private $commandClass;
    private $previousFetcherDefinition;
    private $folderNames = [];

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->restore = Api116B1CommittedConnection::swap();
        $this->prefix = 'test-api116b3c3c1-fr1-' . substr(md5(uniqid('', true)), 0, 8) . '-';
        $this->folderNames = [];
        $this->fixture = new Api116AFixture($this->prefix);
        $this->folio = new TestApi116B3c3c1NestedFolioService();
        \Yii::$container->set(FolioService::class, $this->folio);
        $this->previousFetcherDefinition = \Yii::$container->getDefinitions()[GoogleDocFetcherInterface::class];
        \Yii::$container->set(GoogleDocFetcherInterface::class, $this->googleFetcher());
        $db = \Yii::$app->db;
        $this->commandClass = $db->commandClass;
        $db->commandClass = Api116B3c3c1InterleavingCommand::class;
    }

    public function _after(FunctionalTester $I)
    {
        Api116B3c3c1InterleavingCommand::setObserver(null);
        \Yii::$app->db->commandClass = $this->commandClass;
        try {
            $db = \Yii::$app->db;
            $submissionIds = $db->createCommand(
                'SELECT submission_id FROM faculty_submissions WHERE shibboleth_user_id LIKE :owner',
                [':owner' => $this->prefix . 'faculty%']
            )->queryColumn();
            if ($submissionIds) {
                $paths = $db->createCommand(
                    'SELECT stored_path FROM submission_syllabi WHERE submission_id IN ('
                    . implode(',', array_map('intval', $submissionIds)) . ')'
                )->queryColumn();
                foreach ([
                    'workflow_events', 'submission_syllabi', 'submission_communications', 'submission_metadata',
                    'submission_publication_state', 'submission_new_resources', 'submission_reuse_resources',
                    'submission_folders',
                ] as $table) {
                    $db->createCommand()->delete($table, ['submission_id' => $submissionIds])->execute();
                }
                $db->createCommand()->delete('faculty_submissions', ['submission_id' => $submissionIds])->execute();
                foreach ($paths as $path) {
                    $stored = \Yii::getAlias('@runtime/syllabi') . DIRECTORY_SEPARATOR . basename($path);
                    if (is_file($stored)) @unlink($stored);
                }
            }
            $db->createCommand(
                'DELETE FROM course_offerings WHERE folio_course_id LIKE :prefix',
                [':prefix' => $this->prefix . 'listing-%']
            )->execute();
            $db->createCommand(
                'DELETE FROM courses WHERE course_number LIKE :prefix',
                [':prefix' => $this->prefix . '%']
            )->execute();
            $this->fixture->cleanup();
            foreach ($this->folderNames as $folderName) {
                $db->createCommand()->delete('folders', ['name' => $folderName])->execute();
            }
        } finally {
            \Yii::$container->clear(FolioService::class);
            \Yii::$container->set(GoogleDocFetcherInterface::class, $this->previousFetcherDefinition);
            call_user_func($this->restore);
        }
    }

    public function nestedStaffCreateUsesConcurrentlyCommittedOfferingAndUpdatesIt(FunctionalTester $I)
    {
        $listing = $this->listing('nested-target', $this->prefix . 'NESTED-01');
        $this->folio->listing = $listing;
        $this->folderNames[] = $this->prefix . 'Week 1';
        $payload = $this->staffPayload($listing);
        $committed = null;
        Api116B3c3c1InterleavingCommand::setObserver(function ($sql) use ($listing, &$committed) {
            if ($committed === null && $this->plainCourseLookup($sql, $listing['courseNumber'])) {
                $committed = $this->commitTarget($listing);
            }
        });

        $this->postStaffCreate($I, $payload);

        $I->seeResponseCodeIs(201);
        Assert::assertNotNull($committed, 'The separate connection must commit the course and offering mid-request.');
        $response = json_decode($I->grabPageSource(), true);
        $submission = \Yii::$app->db->createCommand(
            'SELECT link_state, folio_course_listing_id, offering_id FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $response['submission_id']]
        )->queryOne();
        Assert::assertSame('linked', $submission['link_state']);
        Assert::assertSame($listing['courseListingId'], $submission['folio_course_listing_id']);
        Assert::assertSame((string)$committed['offering_id'], $submission['offering_id']);
        $offering = \Yii::$app->db->createCommand(
            'SELECT term_name, section_name FROM course_offerings WHERE offering_id = :id',
            [':id' => $committed['offering_id']]
        )->queryOne();
        Assert::assertSame('Fall 2027', $offering['term_name']);
        Assert::assertSame('01', $offering['section_name']);
    }

    public function stalePreflightRosterTermReturnsTermMismatch(FunctionalTester $I)
    {
        $listing = $this->listing('stale-term', $this->prefix . 'STALE-01');
        $item = $this->fixture->createItem('stale-term', null);
        \Yii::$app->db->createCommand()->update('faculty_submissions', [
            'course_code' => $listing['courseNumber'],
            'term_code' => 'Fall 2027',
            'section' => '01',
            'academic_period' => 'AP_202710',
            'roster_term_id' => null,
            'link_state' => 'needs_linking',
            'offering_id' => null,
            'folio_course_listing_id' => null,
            'linked_at' => null,
            'linked_by' => null,
        ], ['submission_id' => $item['submission_id']])->execute();
        $this->folio->listing = $listing;
        $this->folio->terms = [[
            'id' => $listing['courseListingObject']['termId'],
            'name' => 'Fall 2027',
            'startDate' => '2027-08-01T00:00:00.000Z',
            'endDate' => '2027-12-31T00:00:00.000Z',
        ]];
        $matches = 0;
        $changed = false;
        Api116B3c3c1InterleavingCommand::setObserver(function ($sql) use ($item, &$matches, &$changed) {
            if ($changed || !$this->submissionLookup($sql, $item['uuid'])) return;
            $matches++;
            if ($matches === 2) {
                $db = Api116B1CommittedConnection::unforced(\Yii::$app->db);
                $db->open();
                $transaction = $db->beginTransaction();
                try {
                    $db->createCommand()->update('faculty_submissions', [
                        'academic_period' => 'AP_202801',
                    ], ['submission_id' => $item['submission_id']])->execute();
                    $transaction->commit();
                    $changed = true;
                } finally {
                    if ($transaction->isActive) $transaction->rollBack();
                    $db->close();
                }
            }
        });

        $this->postLink($I, $item['uuid'], $listing['courseListingId']);

        $I->seeResponseCodeIs(409);
        Assert::assertSame('not_exact_match', json_decode($I->grabPageSource(), true)['error_code']);
        Assert::assertTrue($changed, 'The second connection must change the term after preflight.');
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_offerings WHERE folio_course_id = :id',
            [':id' => $listing['courseListingId']]
        )->queryScalar());
    }

    public function scaffoldUsesFolderCommittedDuringSubmissionFolderLock(FunctionalTester $I)
    {
        $listing = $this->listing('folder-race', $this->prefix . 'FOLDER-01');
        $item = $this->fixture->createItem('folder-race', null);
        $folderName = $this->prefix . 'folder-current';
        $this->folderNames[] = $folderName;
        \Yii::$app->db->createCommand()->update('faculty_submissions', [
            'course_code' => $listing['courseNumber'],
            'term_code' => 'Fall 2027',
            'section' => '01',
            'link_state' => 'needs_linking',
            'offering_id' => null,
            'folio_course_listing_id' => null,
        ], ['submission_id' => $item['submission_id']])->execute();
        \Yii::$app->db->createCommand()->insert('submission_folders', [
            'submission_id' => $item['submission_id'],
            'folder_name' => $folderName,
            'display_order' => 0,
        ])->execute();
        $this->folio->listing = $listing;
        $folderId = null;
        Api116B3c3c1InterleavingCommand::setObserver(function ($sql) use ($folderName, &$folderId) {
            if ($folderId === null && preg_match('/SELECT \* FROM `?submission_folders`?.*FOR UPDATE/i', $sql)) {
                $folderId = $this->commitFolder($folderName);
            }
        });

        $this->postLink($I, $item['uuid'], $listing['courseListingId']);

        $I->seeResponseCodeIs(200);
        Assert::assertNotNull($folderId, 'The matching folder must commit while scaffold holds its submission-folder lock.');
        $mappedId = \Yii::$app->db->createCommand(
            'SELECT course_folder_id FROM submission_folders WHERE submission_id = :id',
            [':id' => $item['submission_id']]
        )->queryScalar();
        Assert::assertSame((string)$folderId, $mappedId);
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM folders WHERE name = :name',
            [':name' => $folderName]
        )->queryScalar());
    }

    private function listing($suffix, $courseNumber)
    {
        $listingId = $this->prefix . 'listing-' . $suffix;
        return [
            'id' => $listingId,
            'courseListingId' => $listingId,
            'courseNumber' => $courseNumber,
            'name' => 'Synthetic API-116B3c3c1 nested course',
            'departmentId' => $this->prefix . 'department',
            'departmentObject' => ['name' => 'Synthetic Department'],
            'sectionName' => '01',
            'courseListingObject' => [
                'termId' => $this->prefix . 'term-' . $suffix,
                'termObject' => [
                    'name' => 'Fall 2027',
                    'startDate' => '2027-01-01T00:00:00.000Z',
                    'endDate' => '2027-12-31T00:00:00.000Z',
                ],
                'locationId' => $this->prefix . 'location-' . $suffix,
                'locationObject' => ['name' => 'Synthetic Library'],
            ],
        ];
    }

    private function staffPayload(array $listing)
    {
        return [
            'folio_course_listing_id' => $listing['courseListingId'],
            'instructor_username' => $this->prefix . 'faculty@example.test',
            'instructor_display_name' => 'Synthetic API-116B3c3c1 Instructor',
            'courseInfo' => [
                'courseCode' => $listing['courseNumber'],
                'courseTitle' => $listing['name'],
                'term' => 'Fall 2027',
                'section' => '01',
            ],
            'folders' => [['id' => 'week-1', 'title' => $this->prefix . 'Week 1', 'display_order' => 0]],
            'items' => [[
                'resource_data' => ['title' => 'Synthetic nested-link resource'],
                'folder_uuid' => 'week-1',
                'display_order' => 0,
            ]],
            'syllabus' => [
                'google_doc_url' => 'https://docs.google.com/document/d/Abcdefghijklmnopqrstuvwxyz_1234567890/edit',
            ],
        ];
    }

    private function commitTarget(array $listing)
    {
        $db = Api116B1CommittedConnection::unforced(\Yii::$app->db);
        $db->open();
        $transaction = $db->beginTransaction();
        try {
            $db->createCommand()->insert('courses', [
                'course_name' => $listing['name'],
                'course_number' => $listing['courseNumber'],
                'department_id' => $listing['departmentId'],
                'department_name' => $listing['departmentObject']['name'],
                'location_id' => $listing['courseListingObject']['locationId'],
                'location_name' => $listing['courseListingObject']['locationObject']['name'],
            ])->execute();
            $courseId = (int)$db->getLastInsertID();
            $db->createCommand()->insert('course_offerings', [
                'course_id' => $courseId,
                'folio_course_id' => $listing['courseListingId'],
                'term_id' => $listing['courseListingObject']['termId'],
                'term_name' => 'Stale term name',
                'section_name' => '99',
            ])->execute();
            $offeringId = (int)$db->getLastInsertID();
            $transaction->commit();
            return ['course_id' => $courseId, 'offering_id' => $offeringId];
        } finally {
            if ($transaction->isActive) $transaction->rollBack();
            $db->close();
        }
    }

    private function commitFolder($folderName)
    {
        $db = Api116B1CommittedConnection::unforced(\Yii::$app->db);
        $db->open();
        $transaction = $db->beginTransaction();
        try {
            $db->createCommand()->insert('folders', ['name' => $folderName])->execute();
            $folderId = (int)$db->getLastInsertID();
            $transaction->commit();
            return $folderId;
        } finally {
            if ($transaction->isActive) $transaction->rollBack();
            $db->close();
        }
    }

    private function plainCourseLookup($sql, $courseNumber)
    {
        return preg_match('/SELECT \* FROM `?courses`?/i', $sql)
            && stripos($sql, 'FOR UPDATE') === false
            && strpos($sql, $courseNumber) !== false;
    }

    private function submissionLookup($sql, $uuid)
    {
        return preg_match('/SELECT \* FROM `?faculty_submissions`? WHERE.*submission_uuid/i', $sql)
            && strpos($sql, $uuid) !== false;
    }

    private function postStaffCreate(FunctionalTester $I, array $payload)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token());
        $I->sendJsonRequest('POST', 'staff-entered-submission/create', $payload);
    }

    private function postLink(FunctionalTester $I, $uuid, $listingId)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token());
        $I->sendJsonRequest('POST', 'workflow-link/link', [
            'folio_course_listing_id' => $listingId,
        ], ['uuid' => $uuid]);
    }

    private function token()
    {
        $now = time();
        return \Firebase\JWT\JWT::encode([
            'iat' => $now - 1,
            'exp' => $now + 3600,
            'username' => $this->prefix . 'staff',
            'role' => 'staff',
            'id' => $this->prefix . 'staff',
            'full_name' => 'Synthetic API-116B3c3c1 Staff',
            'email' => $this->prefix . 'staff@example.test',
            'institution' => 'SM',
        ], getenv('JWT_SECRET_KEY'), 'HS256');
    }

    private function googleFetcher()
    {
        return new GoogleDocFetcher('https://docs.google.com', function () {
            return [
                'status' => 200,
                'headers' => ['content-type' => 'text/plain; charset=utf-8'],
                'body' => 'Synthetic API-116B3c3c1 syllabus text',
            ];
        });
    }
}

class TestApi116B3c3c1NestedFolioService
{
    public $listing;
    public $terms = [];

    public function searchCoursesStrict($query)
    {
        return $this->listing;
    }

    public function searchTerms()
    {
        return $this->terms;
    }
}
