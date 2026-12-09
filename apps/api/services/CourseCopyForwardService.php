<?php

namespace app\services;

use Yii;
use app\models\CourseOfferings;
use app\models\Courses;
use yii\db\IntegrityException;
use yii\web\ServerErrorHttpException;

/** Applies the legacy course reactivation update and resource copy-forward. */
class CourseCopyForwardService
{
    private $probe;
    private $destinationLocks;
    private $validator;

    public function __construct(?PublicationDestinationProbe $probe = null)
    {
        $this->probe = $probe ?: new NullPublicationDestinationProbe();
        $this->destinationLocks = new PublicationDestinationLock();
        $this->validator = new ResourceMutationValidator();
    }

    public function reactivate(
        $courseId,
        $payloadCourse,
        $folioCourseId,
        $termId,
        $termName,
        $section,
        $startMysql,
        $endMysql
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
            &$attempt
        ) {
            $attempt++;
            $this->probe->checkpoint('attempt_started', $attempt);
            $courseOfferingIds = $this->offeringIdsForCourse($courseId);
            $knownOfferingIds = $courseOfferingIds;
            if ($folioCourseId !== '') {
                $folioOfferingId = Yii::$app->db->createCommand(
                    'SELECT offering_id FROM course_offerings WHERE folio_course_id = :folio_course_id',
                    [':folio_course_id' => $folioCourseId]
                )->queryScalar();
                if ($folioOfferingId !== false && $folioOfferingId !== null) {
                    $knownOfferingIds[] = $folioOfferingId;
                }
            }
            $knownOfferingIds = PublicationDestinationLock::ids($knownOfferingIds);
            $this->probe->checkpoint('discovered', $attempt, ['offering_ids' => $knownOfferingIds]);
            $this->destinationLocks->lock(['offering_ids' => $knownOfferingIds]);

            $course = Courses::findBySql(
                'SELECT * FROM courses WHERE course_id = :id FOR UPDATE',
                [':id' => $courseId]
            )->one();
            if (!$course) {
                throw new ServerErrorHttpException('Course not found.');
            }
            $this->probe->checkpoint('locked', $attempt, ['offering_ids' => $knownOfferingIds]);
            $currentOfferings = $this->offeringsForCourse($course->course_id);
            $currentOfferingIds = PublicationDestinationLock::ids(array_map(function ($offering) {
                return $offering->offering_id;
            }, $currentOfferings));
            if ($currentOfferingIds !== PublicationDestinationLock::ids($courseOfferingIds)) {
                throw new ItemAssociationChanged('The course offerings changed during reactivation.');
            }

            $this->updateCourse($course, $payloadCourse);
            $existingByFolio = $folioCourseId === '' ? null : $this->offeringByFolio($folioCourseId);
            $existingPair = $this->offeringByPair($course->course_id, $termId, $section);
            $this->assertNoConflicts($course, $existingByFolio, $existingPair, $folioCourseId, $termId);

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

            $source = $this->previousOffering($course->course_id, $offering, $section);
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

        $winner = $this->offeringByPair($courseId, $termId, $section);
        if (!$winner && $folioCourseId !== '') {
            $winner = $this->offeringByFolio($folioCourseId);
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
        try {
            return $offering->save(false);
        } catch (IntegrityException $exception) {
            if ((int)($exception->errorInfo[1] ?? 0) === 1062) {
                throw new PublicationDestinationRestartRequired(
                    'Course offering was created concurrently.',
                    0,
                    $exception
                );
            }
            throw $exception;
        }
    }

    private function previousOffering($courseId, CourseOfferings $target, $section)
    {
        $parameters = [':course_id' => $courseId, ':offering_id' => $target->offering_id];
        $dateLimit = '';
        if ($target->start_date) {
            $dateLimit = ' AND start_date <= :start_date';
            $parameters[':start_date'] = $target->start_date;
        }
        $sameSection = CourseOfferings::findBySql(
            'SELECT * FROM course_offerings WHERE course_id = :course_id AND offering_id <> :offering_id '
            . 'AND section_name = :section' . $dateLimit
            . ' ORDER BY start_date DESC, created_at DESC LIMIT 1 FOR UPDATE',
            $parameters + [':section' => $section]
        )->one();
        if ($sameSection) {
            return $sameSection;
        }
        return CourseOfferings::findBySql(
            'SELECT * FROM course_offerings WHERE course_id = :course_id AND offering_id <> :offering_id '
            . $dateLimit . ' ORDER BY start_date DESC, created_at DESC LIMIT 1 FOR UPDATE',
            $parameters
        )->one();
    }

    private function offeringIdsForCourse($courseId)
    {
        return PublicationDestinationLock::ids(Yii::$app->db->createCommand(
            'SELECT offering_id FROM course_offerings WHERE course_id = :course_id ORDER BY offering_id',
            [':course_id' => $courseId]
        )->queryColumn());
    }

    private function offeringsForCourse($courseId)
    {
        return CourseOfferings::findBySql(
            'SELECT * FROM course_offerings WHERE course_id = :course_id ORDER BY offering_id FOR UPDATE',
            [':course_id' => $courseId]
        )->all();
    }

    private function offeringByFolio($folioCourseId)
    {
        return CourseOfferings::findBySql(
            'SELECT * FROM course_offerings WHERE folio_course_id = :folio_course_id LIMIT 1 FOR UPDATE',
            [':folio_course_id' => $folioCourseId]
        )->one();
    }

    private function offeringByPair($courseId, $termId, $section)
    {
        return CourseOfferings::findBySql(
            'SELECT * FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id '
            . 'AND section_name = :section LIMIT 1 FOR UPDATE',
            [':course_id' => $courseId, ':term_id' => $termId, ':section' => $section]
        )->one();
    }
}
