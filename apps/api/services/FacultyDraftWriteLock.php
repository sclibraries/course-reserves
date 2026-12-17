<?php

namespace app\services;

use app\models\FacultySubmission;
use yii\web\NotFoundHttpException;

/** Discovers and locks a draft parent in the faculty write lock order. */
class FacultyDraftWriteLock
{
    private $contexts;
    private $submissions;
    private $destinations;

    public function __construct(
        ?FacultySubmissionContext $contexts = null,
        ?ItemWriteLock $submissions = null,
        ?PublicationDestinationLock $destinations = null
    ) {
        $this->contexts = $contexts ?: new FacultySubmissionContext();
        $this->submissions = $submissions ?: new ItemWriteLock();
        $this->destinations = $destinations ?: new PublicationDestinationLock();
    }

    /** Returns the locked course submission, or confirms the course key is still empty. */
    public function lockForCourse(array $context)
    {
        $discovered = $this->contexts->findForCourse($context);
        if (!$discovered) {
            if ($this->contexts->findForCourse($context, true)) {
                throw new ItemAssociationChanged('A submission appeared during faculty write discovery.');
            }
            return null;
        }

        $offeringId = PublicationDestinationLock::positiveId($discovered->offering_id);
        if ($offeringId !== null) {
            $this->destinations->lock(['offering_ids' => [$offeringId]]);
        }
        $submission = $this->submissions->lockSubmission($discovered->submission_id);
        if (!$submission
            || PublicationDestinationLock::positiveId($submission->offering_id) !== $offeringId
            || $submission->status !== $discovered->status
            || (int)$submission->draft_version !== (int)$discovered->draft_version
        ) {
            throw new ItemAssociationChanged('The submission changed during faculty write discovery.');
        }

        return $submission;
    }

    /** Finds a draft by UUID, then locks its offering and current submission row. */
    public function lockByUuid($uuid)
    {
        $discovered = FacultySubmission::find()->where(['submission_uuid' => $uuid])->one();
        if (!$discovered) {
            throw new NotFoundHttpException('Submission not found');
        }

        $offeringId = PublicationDestinationLock::positiveId($discovered->offering_id);
        if ($offeringId !== null) {
            $this->destinations->lock(['offering_ids' => [$offeringId]]);
        }
        $submission = $this->submissions->lockSubmission($discovered->submission_id);
        if (!$submission) {
            throw new NotFoundHttpException('Submission not found');
        }
        if (PublicationDestinationLock::positiveId($submission->offering_id) !== $offeringId) {
            throw new ItemAssociationChanged('The submission offering changed during draft update.');
        }

        return $submission;
    }
}
