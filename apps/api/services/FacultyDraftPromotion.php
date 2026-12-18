<?php

namespace app\services;

use Yii;
use app\models\FacultySubmission;
use yii\web\ForbiddenHttpException;

/** Applies the submitted transition to a locked faculty draft. */
class FacultyDraftPromotion
{
    private $payloads;
    private $contexts;
    private $publicationStates;

    public function __construct(
        SubmissionPayloadService $payloads,
        FacultySubmissionContext $contexts,
        SubmissionPublicationStateRepository $publicationStates
    ) {
        $this->payloads = $payloads;
        $this->contexts = $contexts;
        $this->publicationStates = $publicationStates;
    }

    public function promote($submission, array $actor, array $access, $transaction)
    {
        $payload = $this->payloads->rawPayload($submission->submission_id);
        if ($access['access'] === 'proxy') {
            $payload['acting_for_faculty_id'] = $submission->shibboleth_user_id;
        }
        $context = $this->contexts->resolve($actor, $payload);
        if (isset($context['error_code'])) {
            $transaction->rollBack();
            Yii::$app->response->statusCode = $context['status_code'];
            return ['error_code' => $context['error_code']];
        }
        if ($context['owner_id'] !== $submission->shibboleth_user_id) {
            if ($access['access'] !== 'co_instructor') {
                throw new ForbiddenHttpException('Draft ownership no longer matches the course roster');
            }
            $context['owner_id'] = $submission->shibboleth_user_id;
        }
        $this->payloads->validate(
            $payload['courseInfo'] ?? [],
            $this->payloads->validationResources($this->payloads->payloadResources($payload))
        );

        $this->contexts->apply($submission, $context);
        $submission->status = FacultySubmission::STATUS_SUBMITTED;
        $submission->submitted_at = date('Y-m-d H:i:s');
        SubmissionConfirmationState::request(
            $submission,
            !empty(($payload['metadata'] ?? [])['emailConfirmation'])
        );
        if (!$submission->save()) {
            throw new \RuntimeException('Failed to submit draft: ' . json_encode($submission->errors));
        }
        $this->publicationStates->ensureForSubmission($submission->submission_id);
        return ['status' => FacultySubmission::STATUS_SUBMITTED];
    }
}
