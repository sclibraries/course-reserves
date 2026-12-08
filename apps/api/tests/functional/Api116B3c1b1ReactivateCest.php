<?php

require_once __DIR__ . '/../_support/Api116AFixture.php';

use PHPUnit\Framework\Assert;

/** Pins the existing staff course reactivation request and copy-forward behavior. */
class Api116B3c1b1ReactivateCest extends Api109FunctionalCest
{
    protected $prefix = 'test-api116b3c1b1-';
    private $fixtures;

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->fixtures = new Api116AFixture($this->prefix);
    }

    public function _after(FunctionalTester $I)
    {
        if ($this->fixtures) {
            $this->fixtures->cleanup();
        }
        parent::_after($I);
    }

    public function testErrorsKeepLegacyPrecedenceAndConflictBodies(FunctionalTester $I)
    {
        $unknownUuid = $this->syntheticUuid();
        $this->request($I, 'POST', 'course/reactivate-course', [
            'params' => ['permanentCourseUUID' => $unknownUuid],
        ]);
        $I->seeResponseCodeIs(404);
        $this->assertErrorBody($this->response($I), 'Not Found', 'Course not found.', 404);

        $course = $this->createCourse('missing-offering', [
            'folio_course_id' => 'test-api116b3c1b1-source-missing',
            'term_id' => 'test-api116b3c1b1-source-missing',
            'term_name' => 'Prior term',
            'section_name' => '01',
        ]);
        $this->request($I, 'POST', 'course/reactivate-course', [
            'params' => ['permanentCourseUUID' => $course['permanent_course_uuid']],
        ]);
        $I->seeResponseCodeIs(400);
        $this->assertErrorBody($this->response($I), 'Bad Request', 'Missing offering data.', 400);

        $other = $this->createCourse('guard-a-other', [
            'folio_course_id' => 'test-api116b3c1b1-guard-a-owned',
            'term_id' => 'test-api116b3c1b1-guard-a-term',
            'term_name' => 'Prior term',
            'section_name' => '01',
        ]);
        $this->request($I, 'POST', 'course/reactivate-course', $this->payload(
            $course['permanent_course_uuid'],
            'test-api116b3c1b1-guard-a-owned',
            'test-api116b3c1b1-guard-a-new-term',
            'Guard A term',
            '02'
        ));
        $I->seeResponseCodeIs(500);
        $this->assertErrorBody(
            $this->response($I),
            'Internal Server Error',
            sprintf(
                'Reactivate failed: FOLIO course test-api116b3c1b1-guard-a-owned is already linked to course_id=%d. '
                . 'Please correct the listing in FOLIO or use Reactivate on that course.',
                $other['course_id']
            ),
            500
        );

        $this->request($I, 'POST', 'course/reactivate-course', $this->payload(
            $course['permanent_course_uuid'],
            'test-api116b3c1b1-guard-b-incoming',
            'test-api116b3c1b1-source-missing',
            'Prior term',
            '01'
        ));
        $I->seeResponseCodeIs(500);
        $this->assertErrorBody(
            $this->response($I),
            'Internal Server Error',
            'Reactivate failed: This course already has an offering for term_id=test-api116b3c1b1-source-missing '
            . '(folio=test-api116b3c1b1-source-missing). Incoming folio=test-api116b3c1b1-guard-b-incoming '
            . 'does not match. Please verify in FOLIO.',
            500
        );
    }

    public function testCreatedAndReusedTargetsReturnEveryLegacyResponseField(FunctionalTester $I)
    {
        $created = $this->createCourse('created', [
            'folio_course_id' => 'test-api116b3c1b1-created-source',
            'term_id' => 'test-api116b3c1b1-created-source',
            'term_name' => 'Prior term',
            'section_name' => '01',
            'start_date' => '2026-01-01 00:00:00',
            'end_date' => '2026-05-01 00:00:00',
        ]);
        $createdPayload = $this->payload(
            $created['permanent_course_uuid'],
            'test-api116b3c1b1-created-target',
            'test-api116b3c1b1-created-term',
            'Fall 2037',
            '02'
        );
        $this->request($I, 'POST', 'course/reactivate-course', $createdPayload);
        $I->seeResponseCodeIs(200);
        $createdBody = $this->response($I);
        $this->assertSuccessBody($createdBody, $created['course_id'], true);
        Assert::assertSame('test-api116b3c1b1-created-target', $createdBody['offering']['folio_course_id']);
        Assert::assertSame('test-api116b3c1b1-created-term', $createdBody['offering']['term_id']);
        Assert::assertSame('02', $createdBody['offering']['section_name']);
        Assert::assertSame('2037-01-10 00:00:00', $createdBody['offering']['start_date']);
        Assert::assertSame('2037-06-30 23:59:59', $createdBody['offering']['end_date']);

        $reused = $this->createCourse('reused', [
            'folio_course_id' => 'test-api116b3c1b1-reused-target',
            'term_id' => 'test-api116b3c1b1-reused-term',
            'term_name' => 'Old term label',
            'section_name' => '03',
            'start_date' => '2036-01-01 00:00:00',
            'end_date' => '2036-06-30 23:59:59',
        ]);
        $this->request($I, 'POST', 'course/reactivate-course', $this->payload(
            $reused['permanent_course_uuid'],
            'test-api116b3c1b1-reused-target',
            'test-api116b3c1b1-reused-term',
            'Fall 2037',
            '03'
        ));
        $I->seeResponseCodeIs(200);
        $reusedBody = $this->response($I);
        $this->assertSuccessBody($reusedBody, $reused['course_id'], false);
        Assert::assertSame('test-api116b3c1b1-reused-term', $reusedBody['offering']['term_id']);
        Assert::assertSame('Fall 2037', $reusedBody['offering']['term_name']);
        Assert::assertSame('2037-01-10 00:00:00', $reusedBody['offering']['start_date']);
        Assert::assertSame('2037-06-30 23:59:59', $reusedBody['offering']['end_date']);
    }

    public function testCopyUsesIndependentVisibilityRulesAndSkipsExistingPair(FunctionalTester $I)
    {
        $target = $this->createCourse('visibility', [
            'folio_course_id' => 'test-api116b3c1b1-visibility-target',
            'term_id' => 'test-api116b3c1b1-visibility-term',
            'term_name' => 'Fall 2037',
            'section_name' => '01',
            'start_date' => '2037-01-10 00:00:00',
            'end_date' => '2037-06-30 23:59:59',
        ]);
        $sourceOfferingId = $this->insertOffering(
            $target['course_id'],
            'visibility-source',
            'test-api116b3c1b1-visibility-source-term',
            '2026-01-01 00:00:00',
            '2026-05-01 00:00:00'
        );
        $resourceVisibility = $this->fixtures->createElectronicDestination($sourceOfferingId, 'resource-visibility');
        $linkVisibility = $this->fixtures->createElectronicDestination($sourceOfferingId, 'link-visibility');
        $existingPair = $this->fixtures->createElectronicDestination($sourceOfferingId, 'existing-pair');
        $db = \Yii::$app->db;
        $db->createCommand()->update('course_resources', [
            'order' => 21,
            'start_visibility' => '2026-01-01',
            'end_visibility' => '2026-05-01',
            'use_resource_visibility' => 1,
            'primary_link_start_visibility' => null,
            'primary_link_end_visibility' => null,
            'use_primary_link_visibility' => 0,
        ], ['course_resource_id' => $resourceVisibility['course_resource_id']])->execute();
        $db->createCommand()->update('course_resources', [
            'order' => 42,
            'start_visibility' => null,
            'end_visibility' => null,
            'use_resource_visibility' => 0,
            'primary_link_start_visibility' => '2026-02-01',
            'primary_link_end_visibility' => '2026-04-01',
            'use_primary_link_visibility' => 1,
        ], ['course_resource_id' => $linkVisibility['course_resource_id']])->execute();

        $db->createCommand()->insert('course_resources', [
            'offering_id' => $target['offering_id'],
            'resource_id' => $existingPair['resource_id'],
            'order' => 88,
            'start_visibility' => '2025-01-01',
            'end_visibility' => '2025-02-01',
            'use_resource_visibility' => 0,
            'primary_link_start_visibility' => '2025-03-01',
            'primary_link_end_visibility' => '2025-04-01',
            'use_primary_link_visibility' => 0,
        ])->execute();
        $existingCourseResourceId = (int)$db->getLastInsertID();
        $this->fixtures->trackCourseResource($existingCourseResourceId);
        $existingBefore = $this->courseResource($existingCourseResourceId);

        $this->request($I, 'POST', 'course/reactivate-course', $this->payload(
            $target['permanent_course_uuid'],
            'test-api116b3c1b1-visibility-target',
            'test-api116b3c1b1-visibility-term',
            'Fall 2037',
            '01'
        ));
        $I->seeResponseCodeIs(200);
        $body = $this->response($I);
        $this->assertSuccessBody($body, $target['course_id'], false);
        Assert::assertSame($existingBefore, $this->courseResource($existingCourseResourceId));

        $resourceCopy = $this->courseResourceFor($target['offering_id'], $resourceVisibility['resource_id']);
        Assert::assertSame('21', $resourceCopy['order']);
        Assert::assertSame('2037-01-10', $resourceCopy['start_visibility']);
        Assert::assertSame('2037-06-30', $resourceCopy['end_visibility']);
        Assert::assertSame('1', $resourceCopy['use_resource_visibility']);
        Assert::assertNull($resourceCopy['primary_link_start_visibility']);
        Assert::assertNull($resourceCopy['primary_link_end_visibility']);
        Assert::assertSame('0', $resourceCopy['use_primary_link_visibility']);

        $linkCopy = $this->courseResourceFor($target['offering_id'], $linkVisibility['resource_id']);
        Assert::assertSame('42', $linkCopy['order']);
        Assert::assertNull($linkCopy['start_visibility']);
        Assert::assertNull($linkCopy['end_visibility']);
        Assert::assertSame('0', $linkCopy['use_resource_visibility']);
        Assert::assertSame('2037-01-10', $linkCopy['primary_link_start_visibility']);
        Assert::assertSame('2037-06-30', $linkCopy['primary_link_end_visibility']);
        Assert::assertSame('1', $linkCopy['use_primary_link_visibility']);
    }

    public function testSelectedSourceOfferingIsUsedEvenWhenItHasNoResources(FunctionalTester $I)
    {
        $target = $this->createCourse('empty-selected-source', [
            'folio_course_id' => 'test-api116b3c1b1-empty-target',
            'term_id' => 'test-api116b3c1b1-empty-target-term',
            'term_name' => 'Fall 2037',
            'section_name' => '01',
            'start_date' => '2037-01-10 00:00:00',
            'end_date' => '2037-06-30 23:59:59',
        ]);
        $olderOfferingId = $this->insertOffering(
            $target['course_id'],
            'older-resource-source',
            'test-api116b3c1b1-older-source-term',
            '2026-01-01 00:00:00',
            '2026-05-01 00:00:00'
        );
        $olderResource = $this->fixtures->createElectronicDestination($olderOfferingId, 'older-source-resource');
        $this->insertOffering(
            $target['course_id'],
            'empty-selected-source',
            'test-api116b3c1b1-empty-source-term',
            '2026-08-01 00:00:00',
            '2026-12-01 00:00:00'
        );

        $this->request($I, 'POST', 'course/reactivate-course', $this->payload(
            $target['permanent_course_uuid'],
            'test-api116b3c1b1-empty-target',
            'test-api116b3c1b1-empty-target-term',
            'Fall 2037',
            '01'
        ));
        $I->seeResponseCodeIs(200);
        $body = $this->response($I);
        $this->assertSuccessBody($body, $target['course_id'], false);
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE offering_id = :offering_id',
            [':offering_id' => $target['offering_id']]
        )->queryScalar());
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE offering_id = :offering_id AND resource_id = :resource_id',
            [':offering_id' => $olderOfferingId, ':resource_id' => $olderResource['resource_id']]
        )->queryScalar());
    }

    private function createCourse($suffix, array $offering)
    {
        $uuid = $this->syntheticUuid();
        $record = $this->fixtures->createCourseOffering([
            'permanent_course_uuid' => $uuid,
            'course_name' => 'test-api116b3c1b1-' . $suffix . ' original name',
            'course_number' => 'test-api116b3c1b1-' . $suffix,
            'department_id' => 'test-api116b3c1b1-original-department',
            'department_name' => 'Original department',
            'location_id' => 'test-api116b3c1b1-original-location',
            'location_name' => 'Original location',
        ], array_merge([
            'folio_course_id' => 'test-api116b3c1b1-' . $suffix . '-initial',
            'term_id' => 'test-api116b3c1b1-' . $suffix . '-initial-term',
            'term_name' => 'Initial term',
            'section_name' => '01',
        ], $offering));
        $record['permanent_course_uuid'] = $uuid;
        return $record;
    }

    private function insertOffering($courseId, $suffix, $termId, $startDate, $endDate)
    {
        \Yii::$app->db->createCommand()->insert('course_offerings', [
            'course_id' => $courseId,
            'folio_course_id' => 'test-api116b3c1b1-' . $suffix,
            'term_id' => $termId,
            'term_name' => $suffix,
            'section_name' => '01',
            'start_date' => $startDate,
            'end_date' => $endDate,
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function payload($courseUuid, $folioCourseId, $termId, $termName, $section)
    {
        return [
            'params' => [
                'folioCourseId' => $folioCourseId,
                'permanentCourseUUID' => $courseUuid,
                'courseOfferings' => [
                    'course' => [
                        'course_name' => 'test-api116b3c1b1-reactivated course name',
                        'course_number' => 'test-api116b3c1b1-reactivated course number',
                        'section_name' => $section,
                        'department_id' => 'test-api116b3c1b1-reactivated-department',
                        'department_name' => 'Reactivated department',
                        'location_id' => 'test-api116b3c1b1-reactivated-location',
                        'location_name' => 'Reactivated location',
                    ],
                    'offering' => [
                        'folio_course_id' => $folioCourseId,
                        'term_id' => $termId,
                        'term_name' => $termName,
                        'start_date' => '2037-01-10T00:00:00Z',
                        'end_date' => '2037-06-30T23:59:59Z',
                        'section_name' => $section,
                        'status' => 'active',
                    ],
                ],
            ],
        ];
    }

    private function assertSuccessBody(array $body, $courseId, $created)
    {
        Assert::assertSame(['course', 'offering', 'current_offering_id', 'offering_id'], array_keys($body));
        Assert::assertSame(\app\models\Courses::findOne($courseId)->toArray(), $body['course']);

        $offering = \app\models\CourseOfferings::findOne((int)$body['offering']['offering_id'])->toArray();
        if ($created) {
            $createdFields = [
                'course_id', 'folio_course_id', 'term_id', 'term_name', 'section_name', 'start_date',
                'end_date', 'status', 'offering_id',
            ];
            $actualFields = array_keys($body['offering']);
            sort($createdFields);
            sort($actualFields);
            Assert::assertSame($createdFields, $actualFields);
            $offering = array_intersect_key($offering, array_flip($createdFields));
        }
        $responseOffering = $body['offering'];
        ksort($offering);
        ksort($responseOffering);
        Assert::assertSame($offering, $responseOffering);
        Assert::assertSame($body['offering']['offering_id'], $body['current_offering_id']);
        Assert::assertSame($body['offering']['offering_id'], $body['offering_id']);
    }

    private function assertErrorBody(array $body, $name, $message, $status)
    {
        Assert::assertSame($name, $body['name']);
        Assert::assertSame($message, $body['message']);
        Assert::assertSame(0, $body['code']);
        Assert::assertSame($status, $body['status']);
    }

    private function courseResource($courseResourceId)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM course_resources WHERE course_resource_id = :id', [':id' => $courseResourceId]
        )->queryOne();
    }

    private function courseResourceFor($offeringId, $resourceId)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM course_resources WHERE offering_id = :offering_id AND resource_id = :resource_id',
            [':offering_id' => $offeringId, ':resource_id' => $resourceId]
        )->queryOne();
    }
}
