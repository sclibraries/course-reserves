<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api116AFixture.php';
require_once __DIR__ . '/../_support/Api119A3MutationCommand.php';
require_once __DIR__ . '/Api116B3c3c2StaffCreateSupport.php';

use app\services\FolioService;
use app\services\GoogleDocFetcher;
use app\services\GoogleDocFetcherInterface;
use app\services\SyllabusStore;
use PHPUnit\Framework\Assert;

/** Staff listing discovery covers course identity and course/term/section offering matches. */
class Api116B3c3c2StaffCreateTargetsCest extends BaseFunctionalCest
{
    use Api116B3c3c2StaffCreateSupport;

    private $restore;
    private $fixture;
    private $prefix;
    private $folio;
    private $commandClass;
    private $filesBefore = [];
    private $syllabusDirectory;
    private $previousFetcherDefinition;
    private $previousSyllabusDefinition;
    private $materialTypeName;

    public function _before(FunctionalTester $I)
    {
        $this->restore = Api116B1CommittedConnection::swap();
        parent::_before($I);
        $this->prefix = 'test-api116b3c3c2-target-' . substr(md5(uniqid('', true)), 0, 8) . '-';
        $this->fixture = new Api116AFixture($this->prefix);
        $this->syllabusDirectory = \Yii::getAlias('@runtime/syllabi/' . $this->prefix);
        \yii\helpers\FileHelper::createDirectory($this->syllabusDirectory, 0700, true);
        $this->filesBefore = $this->storedFiles();
        $definitions = \Yii::$container->getDefinitions();
        $this->previousFetcherDefinition = $definitions[GoogleDocFetcherInterface::class];
        $this->previousSyllabusDefinition = $definitions[SyllabusStore::class];
        $this->folio = new TestApi116B3c3c2TargetFolioService();
        \Yii::$container->set(FolioService::class, $this->folio);
        \Yii::$container->set(GoogleDocFetcherInterface::class, new GoogleDocFetcher(
            'https://docs.google.com', function () {
                return ['status' => 200, 'headers' => ['content-type' => 'text/plain'],
                    'body' => 'Synthetic API-116B3c3c2 syllabus'];
            }
        ));
        $settings = \Yii::$app->params['syllabus'];
        \Yii::$container->set(SyllabusStore::class, new SyllabusStore(
            \Yii::$container->get(GoogleDocFetcherInterface::class),
            $this->syllabusDirectory,
            $settings['maxUploadBytes']
        ));
        $this->commandClass = \Yii::$app->db->commandClass;
        \Yii::$app->db->commandClass = Api119A3MutationCommand::class;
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
            $this->removeNewFiles();
        } finally {
            \Yii::$container->clear(FolioService::class);
            \Yii::$container->set(GoogleDocFetcherInterface::class, $this->previousFetcherDefinition);
            \Yii::$container->set(SyllabusStore::class, $this->previousSyllabusDefinition);
            call_user_func($this->restore);
        }
    }

    public function courseTermSectionPairIsLockedBeforeCourseAndUnrelatedLocation(FunctionalTester $I)
    {
        $listing = $this->listing('pair');
        $this->folio->listing = $listing;
        $this->materialTypeName = $this->prefix . 'book';
        \Yii::$app->db->createCommand()->insert('material_types', ['name' => $this->materialTypeName])->execute();
        $course = [
            'course_name' => $listing['name'], 'course_number' => $listing['courseNumber'],
            'department_id' => $listing['departmentId'], 'location_id' => $listing['courseListingObject']['locationId'],
        ];
        $offering = ['folio_course_id' => null, 'term_id' => $listing['courseListingObject']['termId'],
            'term_name' => 'Fall 2027', 'section_name' => '01'];
        $target = $this->fixture->createCourseOffering($course, $offering);
        $unrelatedCourse = $course;
        $unrelatedCourse['location_id'] = $this->prefix . 'other-location';
        $this->fixture->createCourseOffering($unrelatedCourse, array_merge($offering, [
            'folio_course_id' => $this->prefix . 'unrelated-listing',
        ]));

        Api119A3MutationCommand::resetQueries();
        $this->post($I, $this->payload($listing, $this->materialTypeName));

        $I->seeResponseCodeIs(201);
        Assert::assertSame($target['offering_id'], (int)\Yii::$app->db->createCommand(
            'SELECT offering_id FROM faculty_submissions WHERE shibboleth_user_id = :owner',
            [':owner' => $this->prefix . 'faculty']
        )->queryScalar());
        $this->assertAttemptReadsAndLockOrder(Api119A3MutationCommand::queries(), 1,
            [$target['offering_id']], [$target['course_id']]);
    }

    public function materialTypeArrayUsesExistingValidationResponse(FunctionalTester $I)
    {
        $listing = $this->listing('invalid-type');
        $this->folio->listing = $listing;

        $this->post($I, $this->payload($listing, ['book', 'video']));

        $I->seeResponseCodeIs(400);
    }

    private function listing($suffix)
    {
        $id = $this->prefix . 'listing-' . $suffix;
        return [
            'id' => $id, 'courseListingId' => $id, 'courseNumber' => $this->prefix . 'course',
            'name' => 'Synthetic API-116B3c3c2 target', 'departmentId' => $this->prefix . 'department',
            'sectionName' => '01', 'courseListingObject' => [
                'termId' => $this->prefix . 'term', 'termObject' => ['name' => 'Fall 2027'],
                'locationId' => $this->prefix . 'location',
            ],
        ];
    }

    private function payload(array $listing, $materialType)
    {
        return [
            'folio_course_listing_id' => $listing['courseListingId'],
            'instructor_username' => $this->prefix . 'faculty@example.test',
            'instructor_display_name' => 'Synthetic Staff Entry',
            'courseInfo' => ['courseCode' => $listing['courseNumber'], 'courseTitle' => $listing['name'],
                'term' => 'Fall 2027', 'section' => '01'],
            'items' => [['resource_data' => ['title' => 'Synthetic material', 'materialType' => $materialType]]],
            'syllabus' => ['google_doc_url' => 'https://docs.google.com/document/d/Abcdefghijklmnopqrstuvwxyz_1234567890/edit'],
        ];
    }

    private function post(FunctionalTester $I, array $payload)
    {
        $now = time();
        $token = \Firebase\JWT\JWT::encode([
            'iat' => $now, 'exp' => $now + 3600, 'username' => $this->prefix . 'staff', 'role' => 'staff',
            'id' => '999116332', 'full_name' => 'Synthetic Staff',
        ], getenv('JWT_SECRET_KEY'), 'HS256');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $token);
        $I->sendJsonRequest('POST', 'staff-entered-submission/create', $payload);
    }
}

class TestApi116B3c3c2TargetFolioService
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
