<?php

namespace app\services;

use Yii;
use app\models\CourseOfferings;

/** Offering reads used by reactivation discovery and its locked decisions. */
class CourseCopyForwardOfferingLookup
{
    public function discoverCourseIds($courseId)
    {
        return PublicationDestinationLock::ids(Yii::$app->db->createCommand(
            'SELECT offering_id FROM course_offerings WHERE course_id = :course_id ORDER BY offering_id',
            [':course_id' => $courseId]
        )->queryColumn());
    }

    public function discoverFolioId($folioCourseId)
    {
        return Yii::$app->db->createCommand(
            'SELECT offering_id FROM course_offerings WHERE folio_course_id = :folio_course_id',
            [':folio_course_id' => $folioCourseId]
        )->queryScalar();
    }

    public function currentForCourse($courseId)
    {
        return CourseOfferings::findBySql(
            'SELECT * FROM course_offerings WHERE course_id = :course_id ORDER BY offering_id FOR UPDATE',
            [':course_id' => $courseId]
        )->all();
    }

    public function currentByFolio($folioCourseId)
    {
        return CourseOfferings::findBySql(
            'SELECT * FROM course_offerings WHERE folio_course_id = :folio_course_id LIMIT 1 FOR UPDATE',
            [':folio_course_id' => $folioCourseId]
        )->one();
    }

    public function currentByPair($courseId, $termId, $section)
    {
        return CourseOfferings::findBySql(
            'SELECT * FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id '
            . 'AND section_name = :section LIMIT 1 FOR UPDATE',
            [':course_id' => $courseId, ':term_id' => $termId, ':section' => $section]
        )->one();
    }

    public function previous($courseId, CourseOfferings $target, $section)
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
}
