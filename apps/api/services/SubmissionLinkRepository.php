<?php

namespace app\services;

use app\models\FacultySubmission;
use yii\web\NotFoundHttpException;

/** Loads a submission under a row lock for link and correction transactions. */
class SubmissionLinkRepository
{
    public function findForUpdate($uuid)
    {
        $submission = FacultySubmission::findBySql(
            'SELECT * FROM {{%faculty_submissions}} WHERE [[submission_uuid]] = :uuid FOR UPDATE',
            [':uuid' => $uuid]
        )->one();
        if (!$submission) throw new NotFoundHttpException('Submission not found.');

        return $submission;
    }

    public function findByIdForUpdate($submissionId)
    {
        $submission = FacultySubmission::findBySql(
            'SELECT * FROM {{%faculty_submissions}} WHERE [[submission_id]] = :id FOR UPDATE',
            [':id' => (int)$submissionId]
        )->one();
        if (!$submission) throw new NotFoundHttpException('Faculty submission not found.');

        return $submission;
    }
}
