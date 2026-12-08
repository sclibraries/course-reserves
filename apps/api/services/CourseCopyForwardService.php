<?php

namespace app\services;

use Yii;

/** Applies the legacy course reactivation update and resource copy-forward. */
class CourseCopyForwardService
{
    public function reactivate(
        $course,
        $payloadCourse,
        $folioCourseId,
        $termId,
        $termName,
        $section,
        $startMysql,
        $endMysql,
        $tx
    ) {
        // Refresh parent descriptors inside the transaction so the rename is atomic with the copy.
        if ($payloadCourse) {
            $c = $payloadCourse;
            if (!empty($c['course_name']))     $course->course_name   = trim((string)$c['course_name']);
            if (!empty($c['department_id']))   $course->department_id = (string)$c['department_id'];
            if (array_key_exists('department_name', $c)) $course->department_name = (string)$c['department_name'];
            if (array_key_exists('location_id',   $c))   $course->location_id     = (string)$c['location_id'];
            if (array_key_exists('location_name', $c))   $course->location_name   = (string)$c['location_name'];
            if (!$course->save()) {
                throw new \yii\web\ServerErrorHttpException(
                    'Course update failed: ' . json_encode($course->getErrors())
                );
            }
        }

        // Guard A: folioCourseId already linked to a different course.
        if ($folioCourseId !== '') {
            $existingByFolio = \app\models\CourseOfferings::findOne(['folio_course_id' => $folioCourseId]);
            if ($existingByFolio && (int)$existingByFolio->course_id !== (int)$course->course_id) {
                throw new \yii\web\ConflictHttpException(sprintf(
                    'FOLIO course %s is already linked to course_id=%d. ' .
                    'Please correct the listing in FOLIO or use Reactivate on that course.',
                    $folioCourseId, $existingByFolio->course_id
                ));
            }
        } else {
            $existingByFolio = null;
        }

        // Guard B: same (course,term) but different folio id.
        $existingPair = \app\models\CourseOfferings::findOne([
            'course_id' => $course->course_id,
            'term_id'   => $termId,
            'section_name' => $section,
        ]);
        if ($existingPair && $existingPair->folio_course_id && $folioCourseId !== '' &&
            $existingPair->folio_course_id !== $folioCourseId) {
            throw new \yii\web\ConflictHttpException(sprintf(
                'This course already has an offering for term_id=%s (folio=%s). ' .
                'Incoming folio=%s does not match. Please verify in FOLIO.',
                $termId, $existingPair->folio_course_id, $folioCourseId
            ));
        }

        /** @var \app\models\CourseOfferings|null $offering */
        $offering = $existingByFolio ?: $existingPair;
        if (!$offering) {
            $offering = new \app\models\CourseOfferings();
            $offering->course_id = $course->course_id;
            $offering->term_id   = $termId;
            $offering->term_name = $termName;
            $offering->section_name = $section;
            if ($folioCourseId !== '') $offering->folio_course_id = $folioCourseId;
        } else {
            if ($folioCourseId !== '') $offering->folio_course_id = $folioCourseId; // no-op if same
            if ($termName !== '')      $offering->term_name       = $termName;
            $offering->section_name = $section; // normalize
        }

        if ($startMysql !== null) $offering->start_date = $startMysql;
        if ($endMysql   !== null) $offering->end_date   = $endMysql;
        $offering->status = CourseOfferingDates::computeOfferingStatus($offering->start_date, $offering->end_date);

        if (!$offering->save()) {
            // Unique/race fallback.
            $winner = \app\models\CourseOfferings::findOne(array(
                'course_id'    => $course->course_id,
                'term_id'      => $termId,
                'section_name' => $section,
            ));
            if (!$winner && $folioCourseId !== '') {
                $winner = \app\models\CourseOfferings::findOne(array('folio_course_id' => $folioCourseId));
            }
            if (!$winner) {
                throw new \yii\web\ServerErrorHttpException(
                    'Failed to save offering: ' . json_encode($offering->getErrors())
                );
            }
            $offering = $winner;
        }

        // Copy only from the most recent previous offering, with each visibility rule independent.
        $targetStart = $offering->start_date;
        $query = \app\models\CourseOfferings::find()
            ->where(array('course_id' => $course->course_id))
            ->andWhere(array('<>', 'offering_id', $offering->offering_id))
            ->andWhere(array('section_name' => $section));
        if ($targetStart) {
            $query->andWhere(array('<=', 'start_date', $targetStart));
        }
        $prev = $query->orderBy(array('start_date' => SORT_DESC, 'created_at' => SORT_DESC))->one();

        if (!$prev) {
            $query = \app\models\CourseOfferings::find()
                ->where(array('course_id' => $course->course_id))
                ->andWhere(array('<>', 'offering_id', $offering->offering_id));
            if ($targetStart) {
                $query->andWhere(array('<=', 'start_date', $targetStart));
            }
            $prev = $query->orderBy(array('start_date' => SORT_DESC, 'created_at' => SORT_DESC))->one();
        }

        if ($prev) {
            $startVis = $offering->start_date ? date('Y-m-d', strtotime($offering->start_date)) : null;
            $endVis = $offering->end_date ? date('Y-m-d', strtotime($offering->end_date)) : null;
            $sql = "
                INSERT IGNORE INTO course_resources
                    (offering_id, resource_id, `order`, start_visibility, end_visibility,
                    use_resource_visibility, primary_link_start_visibility, primary_link_end_visibility,
                    use_primary_link_visibility)
                SELECT
                    :newOfferingId,
                    cr.resource_id,
                    COALESCE(cr.`order`, 999),
                    CASE WHEN (cr.use_resource_visibility = 1 OR cr.start_visibility IS NOT NULL
                        OR cr.end_visibility IS NOT NULL) THEN :startVis ELSE NULL END,
                    CASE WHEN (cr.use_resource_visibility = 1 OR cr.start_visibility IS NOT NULL
                        OR cr.end_visibility IS NOT NULL) THEN :endVis ELSE NULL END,
                    CASE WHEN (cr.use_resource_visibility = 1 OR cr.start_visibility IS NOT NULL
                        OR cr.end_visibility IS NOT NULL) THEN 1 ELSE 0 END,
                    CASE WHEN (cr.use_primary_link_visibility = 1 OR cr.primary_link_start_visibility IS NOT NULL
                        OR cr.primary_link_end_visibility IS NOT NULL) THEN :startVis ELSE NULL END,
                    CASE WHEN (cr.use_primary_link_visibility = 1 OR cr.primary_link_start_visibility IS NOT NULL
                        OR cr.primary_link_end_visibility IS NOT NULL) THEN :endVis ELSE NULL END,
                    CASE WHEN (cr.use_primary_link_visibility = 1 OR cr.primary_link_start_visibility IS NOT NULL
                        OR cr.primary_link_end_visibility IS NOT NULL) THEN 1 ELSE 0 END
                FROM course_resources cr
                WHERE cr.offering_id = :prevOfferingId
                AND NOT EXISTS (
                    SELECT 1 FROM course_resources x
                    WHERE x.offering_id = :newOfferingId AND x.resource_id = cr.resource_id
                )
            ";
            Yii::$app->db->createCommand($sql, [
                ':newOfferingId' => $offering->offering_id,
                ':prevOfferingId' => $prev->offering_id,
                ':startVis' => $startVis,
                ':endVis' => $endVis,
            ])->execute();
        }

        $tx->commit();
        return [
            'course' => $course->toArray(),
            'offering' => $offering->toArray(),
            'current_offering_id' => $offering->offering_id,
            'offering_id' => $offering->offering_id,
        ];
    }
}
