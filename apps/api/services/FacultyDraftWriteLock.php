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

        return $this->lockDiscoveredRow($discovered);
    }

    /** Finds a draft by its requested route ID, then locks its offering and current row. */
    public function lockById($submissionId)
    {
        $discovered = FacultySubmission::findOne((int)$submissionId);
        if (!$discovered) {
            throw new NotFoundHttpException('Submission not found');
        }

        return $this->lockDiscoveredRow($discovered, true);
    }

    /** Locks a discovered parent after its offering and verifies the complete discovery snapshot. */
    private function lockDiscoveredRow(FacultySubmission $discovered, $missingIsNotFound = false)
    {
        $offeringId = PublicationDestinationLock::positiveId($discovered->offering_id);
        if ($offeringId !== null) {
            $this->destinations->lock(['offering_ids' => [$offeringId]]);
        }
        $submission = $this->submissions->lockSubmission($discovered->submission_id);
        if (!$submission) {
            if ($missingIsNotFound) {
                throw new NotFoundHttpException('Submission not found');
            }
            throw new ItemAssociationChanged('The submission changed during faculty write discovery.');
        }
        if ($submission->getAttributes() !== $discovered->getAttributes()) {
            throw new ItemAssociationChanged('The submission changed during faculty write discovery.');
        }

        return $submission;
    }
}
