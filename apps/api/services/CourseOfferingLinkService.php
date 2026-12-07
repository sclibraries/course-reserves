<?php

namespace app\services;

use Yii;
use app\components\FolioCourseQuery;
use app\models\CourseOfferings;
use app\models\Courses;
use yii\db\IntegrityException;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\ServerErrorHttpException;

/** Shared FOLIO course and offering lookup/create behavior for all linking paths. */
class CourseOfferingLinkService
{
    private $folioService;

    public function __construct($folioService = null)
    {
        $this->folioService = $folioService ?: Yii::$container->get(FolioService::class);
    }

    public function fetchListing($listingId, $courseCode = null)
    {
        try {
            $courses = $this->folioService->searchCoursesStrict(
                '(' . FolioCourseQuery::courseListingIdClause($listingId) . ')'
            );
        } catch (\Exception $exception) {
            $reference = strtoupper(bin2hex(random_bytes(3)));
            Yii::error(
                $reference . ' ' . str_replace(["\r", "\n"], ' ', $exception->getMessage()),
                'folio'
            );
            throw FolioListingLookupException::unavailable($reference);
        }

        if (!is_array($courses) || empty($courses)) {
            throw FolioListingLookupException::notFound();
        }
        if (isset($courses['courseListingId'])) {
            $courses = [$courses];
        }

        $matchRule = new SubmissionLinkMatchRule();
        foreach ($courses as $course) {
            if ($matchRule->matchesCourseNumber($courseCode ?: '', $course)) {
                return $course;
            }
        }

        return reset($courses);
    }

    public function findOrCreateFromListing(array $listing, $currentReads = false)
    {
        $listingObject = $listing['courseListingObject'] ?? [];
        $term = $listingObject['termObject'] ?? [];
        $listingId = $listing['courseListingId'] ?? $listingObject['id'] ?? $listing['id'] ?? null;
        if (empty($listing['courseNumber']) || empty($listing['name']) || empty($listing['departmentId']) ||
            empty($listingId) || empty($listingObject['termId']) || empty($term['name'])) {
            throw new BadRequestHttpException('FOLIO listing is missing required course or term data.');
        }

        list($courseData, $offeringData) = $this->listingData($listing);
        return $this->findOrCreate($courseData, $offeringData, $currentReads);
    }

    public function existingOfferingIdsFromListing(array $listing)
    {
        list($courseData, $offeringData) = $this->listingData($listing);
        $criteria = $this->lookupCriteria($courseData, $offeringData);
        $course = $this->findCourse($criteria['course'], false);
        $offerings = [];
        foreach ($this->findExistingOfferings($criteria, $course ? $course->course_id : null, false) as $offering) {
            if ($offering) $offerings[] = (int)$offering->offering_id;
        }
        return array_values(array_unique($offerings));
    }

    public function findOrCreate(array $courseData, array $offeringData, $currentReads = false)
    {
        $this->validateData($courseData, $offeringData);
        $criteria = $this->lookupCriteria($courseData, $offeringData);
        $courseNumber = trim((string)$courseData['course_number']);
        $courseName = trim((string)$courseData['course_name']);
        $departmentId = (string)$courseData['department_id'];
        $locationId = isset($courseData['location_id']) ? (string)$courseData['location_id'] : null;
        $locationName = $courseData['location_name'] ?? null;
        $departmentName = $courseData['department_name'] ?? null;
        $folioId = trim((string)$offeringData['folio_course_id']);
        $termId = (string)$offeringData['term_id'];
        $termName = (string)$offeringData['term_name'];
        $section = isset($offeringData['section_name']) ? (string)$offeringData['section_name'] : '';
        $startDate = $this->isoToMysql($offeringData['start_date'] ?? null);
        $endDate = $this->isoToMysql($offeringData['end_date'] ?? null);

        $course = $this->findCourse($criteria['course'], $currentReads);
        if (!$course) {
            $course = new Courses();
            $course->course_number = $courseNumber;
            if ($locationId !== null && $locationId !== '') {
                $course->location_id = $locationId;
            }
        }
        $course->course_name = $courseName;
        $course->department_id = $departmentId;
        if ($departmentName !== null) $course->department_name = (string)$departmentName;
        if ($locationName !== null) $course->location_name = (string)$locationName;
        if (!$course->save()) {
            throw new ServerErrorHttpException('Course save failed: ' . json_encode($course->getErrors()));
        }

        list($existingByFolio, $existingPair) = $this->findExistingOfferings(
            $criteria,
            $course->course_id,
            $currentReads
        );
        if ($existingByFolio && (int)$existingByFolio->course_id !== (int)$course->course_id) {
            throw new ConflictHttpException('FOLIO course is already linked to a different course.');
        }
        $pair = $criteria['pair'];
        $pair['course_id'] = (int)$course->course_id;
        if ($existingPair && $existingPair->folio_course_id && $existingPair->folio_course_id !== $folioId) {
            throw new ConflictHttpException('This course already has an offering for this term and section.');
        }

        $offering = $existingByFolio ?: $existingPair;
        $created = false;
        if (!$offering) {
            $offering = new CourseOfferings();
            $offering->course_id = $course->course_id;
            $offering->folio_course_id = $folioId;
            $offering->term_id = $termId;
            $offering->term_name = $termName;
            $offering->section_name = $section;
            $created = true;
        } else {
            $offering->section_name = $section;
            if (empty($offering->folio_course_id)) $offering->folio_course_id = $folioId;
            if ($termName !== '') $offering->term_name = $termName;
        }
        if ($startDate !== null) $offering->start_date = $startDate;
        if ($endDate !== null) $offering->end_date = $endDate;
        $offering->status = $this->computeOfferingStatus($offering->start_date, $offering->end_date);

        try {
            $saved = $offering->save();
        } catch (IntegrityException $exception) {
            $saved = false;
        }
        if (!$saved) {
            $winner = $this->findOffering($criteria['folio'], $currentReads)
                ?: $this->findOffering($pair, $currentReads);
            if (!$winner) {
                throw new ConflictHttpException('Course offering was created concurrently; retry the link.');
            }
            if ((int)$winner->course_id !== (int)$course->course_id ||
                ($winner->folio_course_id && $winner->folio_course_id !== $folioId)) {
                throw new ConflictHttpException('Course offering conflicts with another FOLIO listing.');
            }
            $offering = $winner;
            $created = false;
        }

        return ['course' => $course, 'offering' => $offering, 'offering_created' => $created];
    }

    private function listingData(array $listing)
    {
        $listingObject = $listing['courseListingObject'] ?? [];
        $term = $listingObject['termObject'] ?? [];
        $listingId = $listing['courseListingId'] ?? $listingObject['id'] ?? $listing['id'] ?? null;
        return [
            [
                'course_number' => $listing['courseNumber'] ?? null,
                'course_name' => $listing['name'] ?? null,
                'department_id' => $listing['departmentId'] ?? null,
                'department_name' => $listing['departmentObject']['name'] ?? null,
                'location_id' => $listingObject['locationId'] ?? null,
                'location_name' => $listingObject['locationObject']['name'] ?? null,
            ],
            [
                'folio_course_id' => $listingId,
                'term_id' => $listingObject['termId'] ?? null,
                'term_name' => $term['name'] ?? null,
                'section_name' => $listing['sectionName'] ?? $listingObject['sectionName'] ?? '',
                'start_date' => $term['startDate'] ?? null,
                'end_date' => $term['endDate'] ?? null,
            ],
        ];
    }

    private function lookupCriteria(array $courseData, array $offeringData)
    {
        $course = ['course_number' => trim((string)($courseData['course_number'] ?? ''))];
        $locationId = isset($courseData['location_id']) ? (string)$courseData['location_id'] : null;
        if ($locationId !== null && $locationId !== '') $course['location_id'] = $locationId;
        $folioId = trim((string)($offeringData['folio_course_id'] ?? ''));
        $termId = $offeringData['term_id'] ?? null;
        $pair = null;
        if ($termId !== null && $termId !== '') {
            $pair = [
                'term_id' => (string)$termId,
                'section_name' => isset($offeringData['section_name']) ? (string)$offeringData['section_name'] : '',
            ];
        }
        return [
            'course' => $course,
            'folio' => $folioId !== '' ? ['folio_course_id' => $folioId] : null,
            'pair' => $pair,
        ];
    }

    private function findCourse(array $criteria, $forUpdate)
    {
        return $forUpdate
            ? $this->findCurrent(Courses::class, 'courses', $criteria)
            : Courses::findOne($criteria);
    }

    private function findOffering($criteria, $forUpdate)
    {
        if ($criteria === null) return null;
        return $forUpdate
            ? $this->findCurrent(CourseOfferings::class, 'course_offerings', $criteria)
            : CourseOfferings::findOne($criteria);
    }

    private function findExistingOfferings(array $criteria, $courseId, $currentReads)
    {
        $pair = $criteria['pair'];
        if ($pair && $courseId) $pair['course_id'] = (int)$courseId;
        return [
            $this->findOffering($criteria['folio'], $currentReads),
            $pair && $courseId ? $this->findOffering($pair, $currentReads) : null,
        ];
    }

    private function findCurrent($class, $table, array $criteria)
    {
        $where = [];
        $params = [];
        $index = 0;
        foreach ($criteria as $column => $value) {
            if ($value === null) {
                $where[] = '[[' . $column . ']] IS NULL';
                $index++;
                continue;
            }
            $parameter = ':lookup' . $index;
            $where[] = '[[' . $column . ']] = ' . $parameter;
            $params[$parameter] = $value;
            $index++;
        }
        $row = Yii::$app->db->createCommand(
            'SELECT * FROM {{%' . $table . '}} WHERE ' . implode(' AND ', $where) . ' LIMIT 1 FOR UPDATE',
            $params
        )->queryOne();
        if (!$row) return null;
        $model = $class::instantiate($row);
        $class::populateRecord($model, $row);
        $model->afterFind();
        return $model;
    }

    private function validateData(array $course, array $offering)
    {
        foreach (['course_number', 'course_name', 'department_id'] as $field) {
            if (!isset($course[$field]) || $course[$field] === '') {
                throw new BadRequestHttpException('Missing course field: ' . $field);
            }
        }
        foreach (['folio_course_id', 'term_id', 'term_name'] as $field) {
            if (!isset($offering[$field]) || $offering[$field] === '') {
                throw new BadRequestHttpException('Missing offering field: ' . $field);
            }
        }
    }

    private function isoToMysql($value)
    {
        if (!$value) return null;
        $date = new \DateTimeImmutable($value);
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function computeOfferingStatus($start, $end)
    {
        if (!$start || !$end) return 'active';
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $startDate = new \DateTimeImmutable($start, new \DateTimeZone('UTC'));
        $endDate = new \DateTimeImmutable($end, new \DateTimeZone('UTC'));
        return ($now >= $startDate && $now <= $endDate) ? 'active' : 'inactive';
    }
}
