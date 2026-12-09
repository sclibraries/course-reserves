<?php

namespace app\services;

use app\models\CourseOfferings;
use app\models\Courses;
use yii\db\IntegrityException;
use yii\web\NotFoundHttpException;
use yii\web\ServerErrorHttpException;

/** Applies the legacy course reactivation update and resource copy-forward. */
class CourseCopyForwardService
{
    private $probe;
    private $destinationLocks;
    private $validator;
    private $offeringLookup;

    public function __construct(?PublicationDestinationProbe $probe = null)
    {
        $this->probe = $probe ?: new NullPublicationDestinationProbe();
        $this->destinationLocks = new PublicationDestinationLock();
        $this->validator = new ResourceMutationValidator();
        $this->offeringLookup = new CourseCopyForwardOfferingLookup();
    }

    public function reactivate(
        $courseId,
        $payloadCourse,
        $folioCourseId,
        $termId,
        $termName,
        $section,
        $startMysql,
        $endMysql,
        $requestedCourseUuid = null
    ) {
        $attempt = 0;
        return Transactional::retrying(function () use (
            $courseId,
            $payloadCourse,
            $folioCourseId,
            $termId,
            $termName,
            $section,
            $startMysql,
            $endMysql,
            $requestedCourseUuid,
            &$attempt
        ) {
            $attempt++;
            $this->probe->checkpoint('attempt_started', $attempt);
            $courseOfferingIds = $this->offeringLookup->discoverCourseIds($courseId);
            $knownOfferingIds = $courseOfferingIds;
            $discoveredFolioOfferingId = null;
            if ($folioCourseId !== '') {
                $discoveredFolioOfferingId = $this->offeringLookup->discoverFolioId($folioCourseId);
                if ($discoveredFolioOfferingId !== false && $discoveredFolioOfferingId !== null) {
                    $knownOfferingIds[] = $discoveredFolioOfferingId;
                }
            }
            $knownOfferingIds = PublicationDestinationLock::ids($knownOfferingIds);
            $this->probe->checkpoint('discovered', $attempt, ['offering_ids' => $knownOfferingIds]);
            $this->destinationLocks->lock(['offering_ids' => $knownOfferingIds]);

            // Keep existing offerings before the course in the global lock order. An empty course has no offering
            // rows to lock, so its course row remains the first locking read as characterized by the API.
            $existingByFolio = null;
            if ($knownOfferingIds) {
                $existingByFolio = $this->assertOfferingSetUnchanged(
                    $courseId,
                    $courseOfferingIds,
                    $folioCourseId,
                    $discoveredFolioOfferingId
                );
            }

            $course = Courses::findBySql(
                'SELECT * FROM courses WHERE course_id = :id FOR UPDATE',
                [':id' => $courseId]
            )->one();
            if (!$course) {
                throw new ServerErrorHttpException('Course not found.');
            }
            if ($requestedCourseUuid !== null && (string)$course->permanent_course_uuid !== $requestedCourseUuid) {
                throw new NotFoundHttpException('Course not found.');
            }
            $this->probe->checkpoint('locked', $attempt, ['offering_ids' => $knownOfferingIds]);
            if (!$knownOfferingIds) {
                $existingByFolio = $this->assertOfferingSetUnchanged(
                    $course->course_id,
                    $courseOfferingIds,
                    $folioCourseId,
                    $discoveredFolioOfferingId
                );
            }

            $existingPair = $this->offeringLookup->currentByPair($course->course_id, $termId, $section);
            $this->assertNoConflicts($course, $existingByFolio, $existingPair, $folioCourseId, $termId);
            $this->updateCourse($course, $payloadCourse);

            $offering = $existingByFolio ?: $existingPair;
            if (!$offering) {
                $offering = new CourseOfferings();
                $offering->course_id = $course->course_id;
                $offering->term_id = $termId;
                $offering->term_name = $termName;
                $offering->section_name = $section;
                if ($folioCourseId !== '') {
                    $offering->folio_course_id = $folioCourseId;
                }
            } else {
                if ($folioCourseId !== '') {
                    $offering->folio_course_id = $folioCourseId;
                }
                if ($termName !== '') {
                    $offering->term_name = $termName;
                }
                $offering->section_name = $section;
            }

            if ($startMysql !== null) {
                $offering->start_date = $startMysql;
            }
            if ($endMysql !== null) {
                $offering->end_date = $endMysql;
            }
            $offering->status = CourseOfferingDates::computeOfferingStatus($offering->start_date, $offering->end_date);
            $offering = $this->saveOfferingOrFindWinner(
                $offering,
                $course->course_id,
                $termId,
                $section,
                $folioCourseId
            );

            $source = $this->offeringLookup->previous($course->course_id, $offering, $section);
            if ($source) {
                (new CourseCopyForwardResourceCopier())->copy($source->offering_id, $offering);
            }
            $this->probe->checkpoint('after_insert', $attempt);

            return [
                'course' => $course->toArray(),
                'offering' => $offering->toArray(),
                'current_offering_id' => $offering->offering_id,
                'offering_id' => $offering->offering_id,
            ];
        });
    }

    private function updateCourse(Courses $course, $payloadCourse)
    {
        if (!$payloadCourse) {
            return;
        }
        if (!empty($payloadCourse['course_name'])) {
            $course->course_name = trim((string)$payloadCourse['course_name']);
        }
        if (!empty($payloadCourse['department_id'])) {
            $course->department_id = (string)$payloadCourse['department_id'];
        }
        foreach (['department_name', 'location_id', 'location_name'] as $field) {
            if (array_key_exists($field, $payloadCourse)) {
                $course->$field = (string)$payloadCourse[$field];
            }
        }

        if (!$this->validator->validate($course, [], true) || !$course->save(false)) {
            throw new ServerErrorHttpException('Course update failed: ' . json_encode($course->getErrors()));
        }
    }

    private function assertNoConflicts(Courses $course, $existingByFolio, $existingPair, $folioCourseId, $termId)
    {
        if ($existingByFolio && (int)$existingByFolio->course_id !== (int)$course->course_id) {
            throw new \yii\web\ConflictHttpException(sprintf(
                'FOLIO course %s is already linked to course_id=%d. ' .
                'Please correct the listing in FOLIO or use Reactivate on that course.',
                $folioCourseId,
                $existingByFolio->course_id
            ));
        }
        if ($existingPair && $existingPair->folio_course_id && $folioCourseId !== '' &&
            $existingPair->folio_course_id !== $folioCourseId) {
            throw new \yii\web\ConflictHttpException(sprintf(
                'This course already has an offering for term_id=%s (folio=%s). ' .
                'Incoming folio=%s does not match. Please verify in FOLIO.',
                $termId,
                $existingPair->folio_course_id,
                $folioCourseId
            ));
        }
    }

    private function saveOfferingOrFindWinner(
        CourseOfferings $offering,
        $courseId,
        $termId,
        $section,
        $folioCourseId
    ) {
        $saved = $this->validator->validate($offering, ['course_id'], true)
            ? $this->saveOffering($offering)
            : false;
        if ($saved) {
            return $offering;
        }

        $winner = $this->offeringLookup->currentByPair($courseId, $termId, $section);
        if (!$winner && $folioCourseId !== '') {
            $winner = $this->offeringLookup->currentByFolio($folioCourseId);
        }
        if (!$winner) {
            throw new ServerErrorHttpException(
                'Failed to save offering: ' . json_encode($offering->getErrors())
            );
        }
        return $winner;
    }

    private function saveOffering(CourseOfferings $offering)
    {
        $isNewRecord = $offering->getIsNewRecord();
        try {
            return $offering->save(false);
        } catch (IntegrityException $exception) {
            if ($isNewRecord && (int)($exception->errorInfo[1] ?? 0) === 1062) {
                throw new PublicationDestinationRestartRequired(
                    'Course offering was created concurrently.',
                    0,
                    $exception
                );
            }
            throw $exception;
        }
    }

    private function assertOfferingSetUnchanged($courseId, array $courseOfferingIds, $folioCourseId, $discoveredFolioId)
    {
        $currentOfferings = $this->offeringLookup->currentForCourse($courseId);
        $currentOfferingIds = PublicationDestinationLock::ids(array_map(function ($offering) {
            return $offering->offering_id;
        }, $currentOfferings));
        if ($currentOfferingIds !== PublicationDestinationLock::ids($courseOfferingIds)) {
            throw new ItemAssociationChanged('The course offerings changed during reactivation.');
        }

        $existingByFolio = $folioCourseId === ''
            ? null
            : $this->offeringLookup->currentByFolio($folioCourseId);
        $currentFolioId = $existingByFolio ? (string)$existingByFolio->offering_id : null;
        $discoveredFolioId = $discoveredFolioId === false || $discoveredFolioId === null
            ? null
            : (string)$discoveredFolioId;
        if ($currentFolioId !== $discoveredFolioId) {
            throw new ItemAssociationChanged('The course offerings changed during reactivation.');
        }
        return $existingByFolio;
    }
}
