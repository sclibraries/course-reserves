<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api116AFixture.php';
require_once __DIR__ . '/../_support/Api119A3MutationCommand.php';

use app\services\FolioService;
use PHPUnit\Framework\Assert;

class Api116B3c3c1SubmissionLinkCest extends BaseFunctionalCest
{
    private $prefix;
    private $restore;
    private $fixture;
    private $folio;
    private $commandClass;
    private $staffToken;
    private $folderNames = [];

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->restore = Api116B1CommittedConnection::swap();
        $this->prefix = 'test-api116b3c3c1-' . substr(md5(uniqid('', true)), 0, 8) . '-';
        $this->folderNames = [];
        $this->fixture = new Api116AFixture($this->prefix);
        $this->folio = new TestApi116B3c3c1FolioService();
        \Yii::$container->set(FolioService::class, $this->folio);
        $db = \Yii::$app->db;
        $this->commandClass = $db->commandClass;
        $db->commandClass = Api119A3MutationCommand::class;
        Api119A3MutationCommand::clearConfiguration();
        $this->staffToken = $this->token();
    }

    public function _after(FunctionalTester $I)
    {
        Api119A3MutationCommand::clearConfiguration();
        \Yii::$app->db->commandClass = $this->commandClass;
        try {
            \Yii::$app->db->createCommand(
                'DELETE FROM course_offerings WHERE folio_course_id LIKE :prefix',
                [':prefix' => $this->prefix . 'listing-%']
            )->execute();
            \Yii::$app->db->createCommand(
                'DELETE FROM courses WHERE course_number LIKE :prefix',
                [':prefix' => $this->prefix . '%']
            )->execute();
            $this->fixture->cleanup();
            foreach ($this->folderNames as $folderName) {
                \Yii::$app->db->createCommand()->delete('folders', ['name' => $folderName])->execute();
            }
        } finally {
            \Yii::$container->clear(FolioService::class);
            call_user_func($this->restore);
        }
    }

    public function linkRetriesDeadlockAndCommitsOneEvent(FunctionalTester $I)
    {
        $item = $this->submission('retry');
        $listing = $this->listing('retry');
        $this->folio->listing = $listing;
        $registryBefore = $this->registryCounts();
        Api119A3MutationCommand::failNext('/INSERT INTO `?workflow_events`?/i');

        $this->link($I, $item['uuid'], $listing['courseListingId']);

        $I->seeResponseCodeIs(200);
        Assert::assertSame(1, Api119A3MutationCommand::matches());
        $observer = $this->observer();
        try {
            $submission = $observer->createCommand(
                'SELECT link_state, offering_id FROM faculty_submissions WHERE submission_id = :id',
                [':id' => $item['submission_id']]
            )->queryOne();
            Assert::assertSame('linked', $submission['link_state']);
            Assert::assertNotEmpty($submission['offering_id']);
            Assert::assertSame(1, (int)$observer->createCommand(
                'SELECT COUNT(*) FROM courses WHERE course_number = :number',
                [':number' => $listing['courseNumber']]
            )->queryScalar());
            Assert::assertSame(1, (int)$observer->createCommand(
                'SELECT COUNT(*) FROM course_offerings WHERE folio_course_id = :listing',
                [':listing' => $listing['courseListingId']]
            )->queryScalar());
            Assert::assertSame(1, (int)$observer->createCommand(
                'SELECT COUNT(*) FROM workflow_events WHERE submission_id = :id AND event_type = "linked"',
                [':id' => $item['submission_id']]
            )->queryScalar());
            $courseFolderId = $observer->createCommand(
                'SELECT course_folder_id FROM submission_folders WHERE submission_id = :id',
                [':id' => $item['submission_id']]
            )->queryScalar();
            Assert::assertNotEmpty($courseFolderId);
            Assert::assertSame(1, (int)$observer->createCommand(
                'SELECT COUNT(*) FROM folders WHERE folder_id = :id AND name = :name',
                [':id' => $courseFolderId, ':name' => $this->folderNames[0]]
            )->queryScalar());
            Assert::assertSame(0, (int)$observer->createCommand(
                'SELECT COUNT(*) FROM publication_destinations WHERE offering_id = :id',
                [':id' => $submission['offering_id']]
            )->queryScalar());
            Assert::assertSame($registryBefore, $this->registryCounts($observer));
        } finally {
            $observer->close();
        }
        Assert::assertSame(0, Api116B1CommittedConnection::level());
    }

    public function offeringConflictRollsBackTheNewCourse(FunctionalTester $I)
    {
        $listing = $this->listing('conflict', $this->prefix . 'new-course', 'test-api116b3c3c1-new-location');
        $item = $this->submission('conflict', $listing['courseNumber']);
        $this->folio->listing = $listing;
        $conflictingRows = $this->fixture->createCourseOffering([
            'course_number' => 'TST 116B3C3C1 OTHER',
            'course_name' => 'Synthetic conflicting course',
            'department_id' => $this->prefix . 'department',
            'location_id' => 'test-api116b3c3c1-other-location',
        ], [
            'folio_course_id' => $listing['courseListingId'],
            'term_id' => $listing['courseListingObject']['termId'],
            'term_name' => $listing['courseListingObject']['termObject']['name'],
            'section_name' => '1',
        ]);
        $offeringBefore = \Yii::$app->db->createCommand(
            'SELECT course_id, folio_course_id, term_id, term_name, section_name '
            . 'FROM course_offerings WHERE offering_id = :id',
            [':id' => $conflictingRows['offering_id']]
        )->queryOne();

        $this->link($I, $item['uuid'], $listing['courseListingId']);

        $I->seeResponseCodeIs(409);
        Assert::assertSame('course_offering_conflict', $this->response($I)['error_code']);
        $observer = $this->observer();
        try {
            Assert::assertSame(0, (int)$observer->createCommand(
                'SELECT COUNT(*) FROM courses WHERE course_number = :number',
                [':number' => $listing['courseNumber']]
            )->queryScalar());
            Assert::assertSame('needs_linking', $observer->createCommand(
                'SELECT link_state FROM faculty_submissions WHERE submission_id = :id',
                [':id' => $item['submission_id']]
            )->queryScalar());
            Assert::assertSame($offeringBefore, $observer->createCommand(
                'SELECT course_id, folio_course_id, term_id, term_name, section_name '
                . 'FROM course_offerings WHERE offering_id = :id',
                [':id' => $conflictingRows['offering_id']]
            )->queryOne());
            Assert::assertSame(0, (int)$observer->createCommand(
                'SELECT COUNT(*) FROM workflow_events WHERE submission_id = :id',
                [':id' => $item['submission_id']]
            )->queryScalar());
            Assert::assertSame(0, (int)$observer->createCommand(
                'SELECT COUNT(*) FROM folders WHERE name = :name',
                [':name' => $this->folderNames[0]]
            )->queryScalar());
        } finally {
            $observer->close();
        }
    }

    public function exhaustedDeadlocksReturnContentionAndLeaveNoWrites(FunctionalTester $I)
    {
        $item = $this->submission('exhaustion');
        $listing = $this->listing('exhaustion');
        $this->folio->listing = $listing;
        Api119A3MutationCommand::failNext('/INSERT INTO `?workflow_events`?/i', 3);

        $this->link($I, $item['uuid'], $listing['courseListingId']);

        $I->seeResponseCodeIs(409);
        Assert::assertSame('item_contention', $this->response($I)['error_code']);
        Assert::assertSame(3, Api119A3MutationCommand::matches());
        Assert::assertSame(0, Api116B1CommittedConnection::level());
        $observer = $this->observer();
        try {
            Assert::assertSame(0, (int)$observer->createCommand(
                'SELECT COUNT(*) FROM courses WHERE course_number = :number',
                [':number' => $listing['courseNumber']]
            )->queryScalar());
            Assert::assertSame('needs_linking', $observer->createCommand(
                'SELECT link_state FROM faculty_submissions WHERE submission_id = :id',
                [':id' => $item['submission_id']]
            )->queryScalar());
            Assert::assertSame(0, (int)$observer->createCommand(
                'SELECT COUNT(*) FROM workflow_events WHERE submission_id = :id',
                [':id' => $item['submission_id']]
            )->queryScalar());
            Assert::assertSame(0, (int)$observer->createCommand(
                'SELECT COUNT(*) FROM folders WHERE name = :name',
                [':name' => $this->folderNames[0]]
            )->queryScalar());
        } finally {
            $observer->close();
        }
    }

    private function submission($suffix, $courseCode = null)
    {
        $item = $this->fixture->createItem($suffix, null);
        \Yii::$app->db->createCommand()->update('faculty_submissions', [
            'course_code' => $courseCode ?: $this->prefix . 'course',
            'section' => '01',
            'link_state' => 'needs_linking',
            'offering_id' => null,
            'folio_course_listing_id' => null,
            'linked_at' => null,
            'linked_by' => null,
        ], ['submission_id' => $item['submission_id']])->execute();
        $folderName = $this->prefix . 'week-1';
        \Yii::$app->db->createCommand()->insert('submission_folders', [
            'submission_id' => $item['submission_id'],
            'folder_name' => $folderName,
            'display_order' => 0,
        ])->execute();
        $this->folderNames[] = $folderName;
        return $item;
    }

    private function listing($suffix, $courseNumber = null, $locationId = 'test-api116b3c3c1-location')
    {
        $id = $this->prefix . 'listing-' . $suffix;
        $courseNumber = $courseNumber ?: $this->prefix . 'course';
        return [
            'courseListingId' => $id,
            'courseNumber' => $courseNumber,
            'name' => 'Synthetic API-116B3c3c1 course',
            'departmentId' => $this->prefix . 'department',
            'departmentObject' => ['name' => 'Synthetic Department'],
            'sectionName' => '1',
            'courseListingObject' => [
                'termId' => $this->prefix . 'term',
                'termObject' => [
                    'name' => 'Fall 2027',
                    'startDate' => '2027-01-01T00:00:00.000Z',
                    'endDate' => '2027-06-01T00:00:00.000Z',
                ],
                'locationId' => $locationId,
                'locationObject' => ['name' => 'Synthetic Library'],
            ],
        ];
    }

    private function link(FunctionalTester $I, $uuid, $listingId)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->staffToken);
        $I->sendJsonRequest('POST', 'workflow-link/link', [
            'folio_course_listing_id' => $listingId,
        ], ['uuid' => $uuid]);
    }

    private function token()
    {
        return \Firebase\JWT\JWT::encode([
            'iat' => time() - 1,
            'exp' => time() + 3600,
            'username' => $this->prefix . 'staff',
            'role' => 'staff',
            'id' => $this->prefix . 'staff',
            'full_name' => 'Synthetic Staff',
            'email' => $this->prefix . 'staff@example.test',
            'institution' => 'SM',
        ], getenv('JWT_SECRET_KEY'), 'HS256');
    }

    private function response(FunctionalTester $I)
    {
        return json_decode($I->grabPageSource(), true);
    }

    private function observer()
    {
        $observer = Api116B1CommittedConnection::unforced(\Yii::$app->db);
        $observer->open();
        return $observer;
    }

    private function registryCounts($db = null)
    {
        $db = $db ?: \Yii::$app->db;
        $counts = [];
        foreach (['publication_destinations', 'publication_attachments', 'submission_publication_state'] as $table) {
            $counts[$table] = (int)$db->createCommand('SELECT COUNT(*) FROM ' . $table)->queryScalar();
        }
        return $counts;
    }
}

class TestApi116B3c3c1FolioService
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
