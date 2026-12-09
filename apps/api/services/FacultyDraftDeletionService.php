<?php

namespace app\services;

use Yii;
use app\components\Roles;
use app\models\FacultySubmission;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/** Discards a draft while serializing with publication invalidation. */
class FacultyDraftDeletionService
{
    private $ownership;
    private $payloads;
    private $submissionLocks;

    public function __construct(
        SubmissionOwnershipPolicy $ownership,
        SubmissionPayloadService $payloads,
        ?ItemWriteLock $submissionLocks = null
    ) {
        $this->ownership = $ownership;
        $this->payloads = $payloads;
        $this->submissionLocks = $submissionLocks ?: new ItemWriteLock();
    }

    public function delete($uuid, array $actor)
    {
        $result = Transactional::retrying(function ($transaction) use ($uuid, $actor) {
            $discovered = FacultySubmission::find()->where(['submission_uuid' => $uuid])->one();
            if (!$discovered) {
                throw new NotFoundHttpException('Submission not found');
            }

            $offeringId = PublicationDestinationLock::positiveId($discovered->offering_id);
            if ($offeringId !== null) {
                (new PublicationDestinationLock())->lock(['offering_ids' => [$offeringId]]);
            }

            $submission = $this->submissionLocks->lockSubmission($discovered->submission_id);
            if (!$submission) {
                throw new NotFoundHttpException('Submission not found');
            }
            if (PublicationDestinationLock::positiveId($submission->offering_id) !== $offeringId) {
                throw new ItemAssociationChanged('The submission offering changed during draft deletion.');
            }
            if ($submission->status !== FacultySubmission::STATUS_DRAFT) {
                $transaction->rollBack();
                return ['status_code' => 409, 'body' => ['error_code' => 'not_a_draft']];
            }
            if (Roles::isStaff($actor['role'] ?? null)) {
                throw new ForbiddenHttpException('Only the faculty owner or proxy may discard a draft');
            }

            $access = $this->ownership->accessDetails($submission, $actor, true);
            if ($access['access'] !== 'owner' &&
                ($access['access'] !== 'proxy' || empty($access['proxy_can_edit']))) {
                throw new ForbiddenHttpException('Only the faculty owner or an editing proxy may discard a draft');
            }

            $this->payloads->deletePayload($submission->submission_id, true);
            $submission->delete();
            return null;
        });

        if (is_array($result) && isset($result['status_code'])) {
            Yii::$app->response->statusCode = $result['status_code'];
            return $result['body'];
        }
        Yii::$app->response->statusCode = 204;
        return null;
    }
}
