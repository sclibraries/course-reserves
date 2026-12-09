<?php

require_once __DIR__ . '/../_support/Api116AFixture.php';

use PHPUnit\Framework\Assert;

/** Distinguishes reactivation target lookup and previous-offering selection rules. */
class Api116B3c1b3ReactivateChoicesCest extends Api109FunctionalCest
{
    protected $prefix = 'test-api116b3c1b3-';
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

    /** @dataProvider _lookupAndSourceCases */
    public function choosesTargetAndPreviousOfferingByRule(FunctionalTester $I, \Codeception\Example $example)
    {
        $case = $example[0];
        $course = $this->createCourse($case['name']);
        $incomingFolio = $this->prefix . 'incoming-folio';
        $targetTerm = $this->prefix . 'target-term';
        $pairTargetStart = $case['lookup'] === 'folio' ? null : $case['target_start'];
        $pairTargetId = $this->insertOffering(
            $course['course_id'], 'pair-target', $targetTerm, '02', null, $pairTargetStart
        );
        $expectedTargetId = $pairTargetId;
        if ($case['lookup'] === 'folio') {
            $expectedTargetId = $this->insertOffering(
                $course['course_id'], 'folio-winner', $this->prefix . 'old-term', '03', $incomingFolio, null
            );
        }

        $expectedResourceId = null;
        foreach ($case['sources'] as $source) {
            $sourceOfferingId = $this->insertOffering(
                $course['course_id'], $source['name'], $this->prefix . $source['name'],
                $source['section'], $this->prefix . $source['name'] . '-folio', $source['start']
            );
            $resource = $this->fixtures->createElectronicDestination($sourceOfferingId, $source['name']);
            if ($source['name'] === $case['expected_source']) {
                $expectedResourceId = (int)$resource['resource_id'];
            }
        }

        $this->request($I, 'POST', 'course/reactivate-course', $this->payload(
            $course['permanent_course_uuid'], $incomingFolio, $targetTerm, $case['target_start_iso']
        ));
        $I->seeResponseCodeIs(200);
        $body = $this->response($I);
        Assert::assertSame($expectedTargetId, (int)$body['offering_id']);
        $copiedResourceIds = array_map('intval', \Yii::$app->db->createCommand(
            'SELECT resource_id FROM course_resources WHERE offering_id = :offering_id ORDER BY resource_id',
            [':offering_id' => $expectedTargetId]
        )->queryColumn());
        Assert::assertSame([$expectedResourceId], $copiedResourceIds);
    }

    private function _lookupAndSourceCases()
    {
        return [
            'FOLIO target wins and same section outranks newer section' => [[
                'name' => 'folio-section', 'lookup' => 'folio',
                'target_start' => '2037-01-10 00:00:00', 'target_start_iso' => '2037-01-10T00:00:00Z',
                'expected_source' => 'same-section-prior',
                'sources' => [
                    ['name' => 'same-section-prior', 'section' => '02', 'start' => '2026-01-01 00:00:00'],
                    ['name' => 'newer-other-section', 'section' => '03', 'start' => '2036-12-01 00:00:00'],
                    ['name' => 'same-section-after-target', 'section' => '02', 'start' => '2037-02-01 00:00:00'],
                ],
            ]],
            'pair fallback applies the date ceiling before section fallback' => [[
                'name' => 'pair-date-ceiling', 'lookup' => 'pair',
                'target_start' => '2037-01-10 00:00:00', 'target_start_iso' => '2037-01-10T00:00:00Z',
                'expected_source' => 'latest-other-section-before-target',
                'sources' => [
                    ['name' => 'same-section-after-target', 'section' => '02', 'start' => '2037-02-01 00:00:00'],
                    [
                        'name' => 'latest-other-section-before-target', 'section' => '03',
                        'start' => '2037-01-05 00:00:00',
                    ],
                    ['name' => 'other-section-after-target', 'section' => '04', 'start' => '2037-02-15 00:00:00'],
                ],
            ]],
            'pair fallback has no date ceiling when the target start is missing' => [[
                'name' => 'pair-no-start-date', 'lookup' => 'pair',
                'target_start' => null, 'target_start_iso' => '',
                'expected_source' => 'latest-source-without-target-date',
                'sources' => [
                    ['name' => 'older-source-without-target-date', 'section' => '03', 'start' => '2037-01-01 00:00:00'],
                    [
                        'name' => 'latest-source-without-target-date', 'section' => '04',
                        'start' => '2038-01-01 00:00:00',
                    ],
                ],
            ]],
        ];
    }

    private function createCourse($suffix)
    {
        $uuid = $this->syntheticUuid();
        $course = $this->fixtures->createCourseOffering([
            'permanent_course_uuid' => $uuid,
            'course_name' => $this->prefix . $suffix,
            'course_number' => $this->prefix . $suffix,
        ], [
            'folio_course_id' => $this->prefix . 'initial-folio',
            'term_id' => $this->prefix . 'initial-term',
            'term_name' => 'Initial term',
            'section_name' => '01',
        ]);
        $course['permanent_course_uuid'] = $uuid;
        return $course;
    }

    private function insertOffering($courseId, $suffix, $termId, $section, $folioCourseId, $startDate)
    {
        \Yii::$app->db->createCommand()->insert('course_offerings', [
            'course_id' => $courseId,
            'folio_course_id' => $folioCourseId,
            'term_id' => $termId,
            'term_name' => $suffix,
            'section_name' => $section,
            'start_date' => $startDate,
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function payload($uuid, $folioCourseId, $termId, $startDate)
    {
        return ['params' => [
            'folioCourseId' => $folioCourseId,
            'permanentCourseUUID' => $uuid,
            'courseOfferings' => [
                'course' => ['course_name' => $this->prefix . 'reactivated'],
                'offering' => [
                    'folio_course_id' => $folioCourseId,
                    'term_id' => $termId,
                    'term_name' => 'Target term',
                    'section_name' => '02',
                    'start_date' => $startDate,
                    'end_date' => '2037-06-30T23:59:59Z',
                    'status' => 'active',
                ],
            ],
        ]];
    }
}
