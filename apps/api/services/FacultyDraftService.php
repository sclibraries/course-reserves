<?php

namespace app\services;

use Yii;
use app\components\Roles;
use app\models\FacultySubmission;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;

/** Owns the faculty draft lifecycle and shared submit-complete promotion. */
class FacultyDraftService
{
    private $ownership;
    private $payloads;
    private $contexts;
    private $submittedSubmissions;
    private $publicationStates;
    private $writeLocks;

    public function __construct(
        ?SubmissionOwnershipPolicy $ownership = null,
        ?SubmissionPayloadService $payloads = null,
        ?FacultySubmissionContext $contexts = null,
        ?SubmissionPublicationStateRepository $publicationStates = null,
        ?FacultyDraftWriteLock $writeLocks = null
    )
    {
        $this->ownership = $ownership ?: new SubmissionOwnershipPolicy();
        $this->payloads = $payloads ?: new SubmissionPayloadService();
        $this->contexts = $contexts ?: new FacultySubmissionContext($this->ownership);
        $this->submittedSubmissions = new SubmittedSubmissionCreator($this->contexts, $this->payloads);
        $this->publicationStates = $publicationStates ?: new SubmissionPublicationStateRepository();
        $this->writeLocks = $writeLocks ?: new FacultyDraftWriteLock($this->contexts);
    }

    public function create(array $actor, array $data)
    {
        $resolved = $this->resolveAndValidate($actor, $data, true);
        if (isset($resolved['status_code'])) {
            return $resolved;
        }
        $context = $resolved['context'];
        try {
            return Transactional::retrying(function () use ($context, $data, $actor) {
                $existing = $this->writeLocks->lockForCourse($context);
                if ($existing) {
                    if ($existing->status !== FacultySubmission::STATUS_DRAFT) {
                        throw new BadRequestHttpException('Submission already exists for this course and section');
                    }
                    return [
                        'status_code' => 200,
                        'body' => [
                            'submission_uuid' => $existing->submission_uuid,
                            'status' => FacultySubmission::STATUS_DRAFT,
                            'draft_version' => (int)$existing->draft_version,
                            'existing' => true,
                        ],
                    ];
                }

                $submission = Transactional::run(function () use ($context, $data, $actor) {
                    $submission = $this->contexts->newSubmission($context, FacultySubmission::STATUS_DRAFT);
                    $submission->draft_version = 1;
                    if (!$submission->save()) {
                        throw new \RuntimeException('Failed to save draft: ' . json_encode($submission->errors));
                    }
                    $this->payloads->replace($submission->submission_id, $data, $actor);
                    return $submission;
                });
                return [
                    'status_code' => 201,
                    'body' => [
                        'submission_uuid' => $submission->submission_uuid,
                        'status' => FacultySubmission::STATUS_DRAFT,
                        'draft_version' => 1,
                    ],
                ];
            });
        } catch (ItemContention $exception) {
            return ['status_code' => 409, 'body' => $this->contentionBody($exception)];
        }
    }

    public function submitComplete(array $actor, array $data)
    {
        $resolved = $this->resolveAndValidate($actor, $data);
        if (isset($resolved['status_code'])) {
            Yii::$app->response->statusCode = $resolved['status_code'];
            return $resolved['body'];
        }
        $context = $resolved['context'];
        try {
            $result = Transactional::retrying(function () use ($context, $actor, $data) {
                $this->writeLocks->lockForCourse($context);
                return $this->submittedSubmissions->create($context, $actor, $data);
            });
        } catch (ItemContention $exception) {
            Yii::$app->response->statusCode = 409;
            return $this->contentionBody($exception);
        } catch (\Throwable $exception) {
            $reference = FailureReference::generate();
            Yii::error(
                'Submission creation failed reference=' . $reference . ': ' . $exception,
                __METHOD__
            );
            Yii::$app->response->statusCode = 400;
            return ['message' => 'Failed to create submission.', 'reference' => $reference];
        }
        if ($result['duplicate']) {
            throw new BadRequestHttpException('Submission already exists for this course and section');
        }
        return FacultySubmissionPresenter::submitCompleteResponse([
            'success' => true,
            'message' => 'Submission completed successfully',
            'submission' => $result['submission'],
            'stats' => $this->payloads->submissionStats($data),
        ]);
    }

    public function updateDraft($submission, array $actor, array $data)
    {
        try {
            return Transactional::retrying(function ($transaction) use ($submission, $actor, $data) {
                $submission = $this->writeLocks->lockByUuid($submission->submission_uuid);
                $this->assertDraftEditable($submission, $actor, true);
                if (!isset($data['draft_version']) || !is_numeric($data['draft_version'])) {
                    $transaction->rollBack();
                    Yii::$app->response->statusCode = 422;
                    return ['error_code' => 'draft_version_required'];
                }
                if ((int)$data['draft_version'] !== (int)$submission->draft_version) {
                    $transaction->rollBack();
                    Yii::$app->response->statusCode = 409;
                    return [
                        'error_code' => 'draft_conflict',
                        'draft_version' => (int)$submission->draft_version,
                    ];
                }

                $this->ownership->assertUpdateDoesNotChangeOwnership($data);
                $payload = array_merge($this->payloads->rawPayload($submission->submission_id), $data);
                if (isset($data['courseInfo']) && is_array($data['courseInfo'])) {
                    $payload['courseInfo'] = array_merge($payload['courseInfo'] ?? [], $data['courseInfo']);
                }
                if (array_key_exists('items', $data) && !array_key_exists('resources', $data)) {
                    unset($payload['resources']);
                    $payload['items'] = $data['items'];
                }
                $course = $payload['courseInfo'] ?? [
                    'courseCode' => $submission->course_code,
                    'courseTitle' => $submission->course_title,
                    'term' => $submission->term_code,
                    'section' => $submission->section,
                ];
                $this->payloads->validateDraft($course, $this->payloads->payloadResources($payload));
                $payload['courseInfo'] = $course;
                $folderError = $this->payloads->folderNameError($payload);
                if ($folderError !== null) {
                    $transaction->rollBack();
                    Yii::$app->response->statusCode = 422;
                    return $folderError;
                }

                $this->applyDraftCourseFields($submission, $payload);
                $this->payloads->replace($submission->submission_id, $payload, $actor);
                $submission->draft_version = (int)$submission->draft_version + 1;
                if (!$submission->save()) {
                    throw new \RuntimeException('Failed to save draft: ' . json_encode($submission->errors));
                }
                return ['draft_version' => (int)$submission->draft_version];
            });
        } catch (ItemContention $exception) {
            Yii::$app->response->statusCode = 409;
            return $this->contentionBody($exception);
        }
    }

    public function submitDraft($submission, array $actor)
    {
        $this->assertDraftEditable($submission, $actor);
        $payload = $this->payloads->rawPayload($submission->submission_id);
        $access = $this->ownership->accessDetails($submission, $actor);
        if ($access['access'] === 'proxy') {
            $payload['acting_for_faculty_id'] = $submission->shibboleth_user_id;
        }
        $context = $this->contexts->resolve($actor, $payload);
        if (isset($context['error_code'])) {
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

        return Transactional::run(function () use ($submission, $context, $payload) {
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
        });
    }

    public function deleteDraft($uuid, array $actor)
    {
        return (new FacultyDraftDeletionService($this->ownership, $this->payloads))
            ->delete($uuid, $actor);
    }

    private function resolveAndValidate(array $actor, array $data, $draft = false)
    {
        $context = $this->contexts->resolve($actor, $data);
        if (isset($context['error_code'])) {
            return [
                'status_code' => $context['status_code'],
                'body' => ['error_code' => $context['error_code']],
            ];
        }
        $resources = $this->payloads->payloadResources($data);
        if ($draft) {
            $this->payloads->validateDraft($data['courseInfo'], $resources);
        } else {
            $this->payloads->validate($data['courseInfo'], $this->payloads->validationResources($resources));
        }
        $folderError = $this->payloads->folderNameError($data);
        if ($folderError !== null) {
            return ['status_code' => 422, 'body' => $folderError];
        }
        return ['context' => $context];
    }

    private function assertDraftEditable($submission, array $actor, $currentRead = false)
    {
        if ($submission->status !== FacultySubmission::STATUS_DRAFT) {
            throw new BadRequestHttpException('Submission is not a draft');
        }
        if (Roles::isStaff($actor['role'] ?? null)
            || !$this->ownership->canAccess($submission, $actor, true, $currentRead)
        ) {
            throw new ForbiddenHttpException('Only the faculty owner or editing proxy may change this draft');
        }
        if ($submission->isLocked()) {
            Yii::$app->response->statusCode = 423;
            throw new BadRequestHttpException('Draft is locked');
        }
    }

    private function applyDraftCourseFields($submission, array $payload)
    {
        $course = $payload['courseInfo'] ?? [];
        if (isset($course['courseTitle'])) {
            $submission->course_title = $course['courseTitle'];
        } elseif (isset($payload['course_title'])) {
            $submission->course_title = $payload['course_title'];
        }
        if (isset($payload['submission_notes'])) {
            $submission->submission_notes = $payload['submission_notes'];
        }
        if (isset($payload['needed_by_date'])) {
            $submission->needed_by_date = $payload['needed_by_date'];
        }
    }

    private function contentionBody(ItemContention $exception)
    {
        $cause = $exception->getPrevious();
        if ($cause !== null) {
            Yii::error(
                'Submission write contention reference=' . $exception->reference . ': ' . $cause,
                __METHOD__
            );
        }
        return [
            'error_code' => 'save_contention',
            'message' => 'Items kept changing. Your changes are still here; try saving again.',
            'reference' => $exception->reference,
        ];
    }
}
