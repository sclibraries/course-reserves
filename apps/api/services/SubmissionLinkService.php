<?php

namespace app\services;

use Yii;
use app\models\FacultySubmission;
use app\models\SubmissionCommunication;
use yii\db\IntegrityException;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\ServerErrorHttpException;

/** Coordinates course matching, link changes, faculty correction messages, and event logging. */
class SubmissionLinkService
{
    private $folioService;
    private $courseOfferingService;
    private $matchRule;
    private $candidateService;
    private $eventLog;
    private $communicationService;

    public function __construct(
        $folioService = null,
        ?CourseOfferingLinkService $courseOfferingService = null,
        ?SubmissionLinkMatchRule $matchRule = null,
        ?SubmissionLinkCandidateService $candidateService = null,
        ?WorkflowEventLog $eventLog = null,
        ?SubmissionCommunicationService $communicationService = null
    ) {
        $this->folioService = $folioService ?: Yii::$container->get(FolioService::class);
        $this->courseOfferingService = $courseOfferingService ?: new CourseOfferingLinkService($this->folioService);
        $this->matchRule = $matchRule ?: new SubmissionLinkMatchRule();
        $this->candidateService = $candidateService ?: new SubmissionLinkCandidateService($this->folioService, $this->matchRule);
        $this->eventLog = $eventLog ?: new WorkflowEventLog();
        $this->communicationService = $communicationService ?: new SubmissionCommunicationService();
    }

    public function candidates($uuid, $manualQuery = null)
    {
        $submission = $this->findSubmission($uuid);
        if ($blocked = $this->draftConflict($submission)) return $blocked;
        return $this->candidateService->candidates($submission, $manualQuery);
    }

    public function timeline($uuid)
    {
        $submission = $this->findSubmission($uuid);
        if ($blocked = $this->draftConflict($submission)) return $blocked;
        return ['items' => $this->eventLog->timeline($submission->submission_id)];
    }

    public function link($uuid, $listingId, array $actor)
    {
        return $this->linkListing($uuid, $listingId, $actor, null, false);
    }

    public function fetchListing($listingId, $courseCode)
    {
        return $this->courseOfferingService->fetchListing($listingId, $courseCode);
    }

    public function discoverTargetIdsFromListing(array $listing)
    {
        return $this->courseOfferingService->discoverIdsFromListing($listing);
    }

    public function linkFetchedListing($uuid, $listingId, array $actor, array $listing)
    {
        return $this->linkListing($uuid, $listingId, $actor, null, false, $listing);
    }

    public function override($uuid, $listingId, $reason, array $actor)
    {
        $reason = $this->requiredReason($reason);
        return $this->linkListing($uuid, $listingId, $actor, $reason, true);
    }

    public function correct($uuid, array $data, array $actor)
    {
        $reason = $this->requiredReason($data['reason'] ?? null);
        if (array_key_exists('term_code', $data) || array_key_exists('roster_term_id', $data) || array_key_exists('academic_period', $data)) {
            return ['status' => 422, 'body' => ['error_code' => 'term_change_not_allowed']];
        }
        if (!array_key_exists('course_code', $data) && !array_key_exists('section', $data)) {
            throw new BadRequestHttpException('course_code or section is required.');
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $submission = $this->findSubmissionForUpdate($uuid);
            if ($blocked = $this->draftConflict($submission, true)) {
                $transaction->rollBack();
                return $blocked;
            }
            if ($submission->link_state === 'linked') {
                $transaction->rollBack();
                return ['status' => 409, 'body' => ['error_code' => 'already_linked']];
            }
            $before = SubmissionLinkSnapshot::fromSubmission($submission);
            foreach (['course_code', 'section'] as $field) {
                if (array_key_exists($field, $data)) {
                    $submission->$field = trim((string)$data[$field]);
                }
            }
            if (!$submission->save()) {
                throw new ServerErrorHttpException('Failed to correct submission: ' . json_encode($submission->getErrors()));
            }

            $message = (new SubmissionCorrectionMessageBuilder())->build(
                $before,
                SubmissionLinkSnapshot::fromSubmission($submission)
            );
            $created = $this->communicationService->create($submission, [
                'message' => $message,
                'subject' => 'Course information updated',
                'visibility' => SubmissionCommunication::VISIBILITY_FACULTY,
            ], [
                'id' => $actor['username'],
                'name' => 'Library staff',
                'email' => null,
            ], false);
            if (empty($created['saved'])) {
                throw new ServerErrorHttpException('Failed to create faculty correction message.');
            }

            $this->eventLog->record(
                $submission->submission_id,
                null,
                $actor,
                'corrected',
                $reason,
                $before,
                SubmissionLinkSnapshot::fromSubmission($submission)
            );
            // TODO(API-045): emit the submission_corrected email event here.
            $transaction->commit();
            return ['status' => 200, 'body' => (new SubmissionLinkPresenter())->present($submission)];
        } catch (\Throwable $exception) {
            if ($transaction->isActive) $transaction->rollBack();
            throw $exception;
        }
    }

    public function unlink($uuid, $reason, array $actor)
    {
        $reason = $this->requiredReason($reason);
        return Transactional::retrying(function () use ($uuid, $reason, $actor) {
            $discovered = $this->findSubmission($uuid);
            $offeringId = (int)($discovered->offering_id ?? 0);
            (new PublicationDestinationLock())->lock([
                'offering_ids' => $offeringId ? [$offeringId] : [],
            ]);
            $submission = $this->findSubmissionForUpdate($uuid);
            if ((int)($submission->offering_id ?? 0) !== $offeringId) {
                throw new ItemAssociationChanged('The submission offering changed during unlink.');
            }
            if ($blocked = $this->draftConflict($submission, true)) return $blocked;
            if ($submission->link_state !== 'linked') {
                return ['status' => 409, 'body' => ['error_code' => 'submission_not_linked']];
            }
            $guard = new SubmissionPublishedItemsGuard();
            $itemState = $guard->itemsForSubmission($submission->submission_id);
            if ($itemState['has_materialized_marker'] || $guard->blocks($itemState['items'])) {
                return ['status' => 409, 'body' => ['error_code' => 'items_published']];
            }

            $before = SubmissionLinkSnapshot::fromSubmission($submission);
            $submission->link_state = 'needs_linking';
            $submission->link_flag = null;
            $submission->offering_id = null;
            $submission->folio_course_listing_id = null;
            $submission->linked_at = null;
            $submission->linked_by = null;
            if (!$submission->save()) {
                throw new ServerErrorHttpException('Failed to unlink submission: ' . json_encode($submission->getErrors()));
            }
            $this->eventLog->record(
                $submission->submission_id,
                null,
                $actor,
                'unlinked',
                $reason,
                $before,
                SubmissionLinkSnapshot::fromSubmission($submission)
            );
            return ['status' => 200, 'body' => (new SubmissionLinkPresenter())->present($submission)];
        });
    }

    private function linkListing($uuid, $listingId, array $actor, $reason, $override, $listing = null)
    {
        if (!$listingId) throw new BadRequestHttpException('folio_course_listing_id is required.');
        $submission = $this->findSubmission($uuid);
        if ($blocked = $this->draftConflict($submission, true)) return $blocked;
        if ($submission->link_state === 'linked') {
            return ['status' => 409, 'body' => [
                'error_code' => 'already_linked',
                'linked_by' => $submission->linked_by,
            ]];
        }

        if ($listing === null) {
            try {
                $listing = $this->courseOfferingService->fetchListing($listingId, $submission->course_code);
            } catch (FolioListingLookupException $exception) {
                return $exception->getResult();
            }
        }

        $preflightRosterTermWasEmpty = empty($submission->roster_term_id);
        $matchAttributes = (new SubmissionRosterTermResolver($this->folioService))
            ->attributesForMatch($submission->attributes);
        // The top-level wrapper or staff-create caller owns retries for every link attempt.
        $retryable = true;
        $attemptNumber = 0;
        try {
            return Transactional::retrying(function () use (
                $uuid,
                $listing,
                $actor,
                $reason,
                $override,
                $matchAttributes,
                $retryable,
                $preflightRosterTermWasEmpty,
                &$attemptNumber
            ) {
                $attemptNumber++;
                return (new SubmissionLinkAttempt($this->courseOfferingService, $this->matchRule, $this->eventLog))
                    ->run(
                        $uuid,
                        $listing,
                        $actor,
                        $reason,
                        $override,
                        $matchAttributes,
                        $retryable,
                        $attemptNumber,
                        $preflightRosterTermWasEmpty
                    );
            });
        } catch (IntegrityException $exception) {
            return ['status' => 409, 'body' => ['error_code' => 'unique_key_conflict']];
        } catch (ConflictHttpException $exception) {
            return ['status' => 409, 'body' => ['error_code' => 'course_offering_conflict']];
        }
    }

    private function findSubmission($uuid)
    {
        $submission = FacultySubmission::find()->where(['submission_uuid' => $uuid])->one();
        if (!$submission) throw new \yii\web\NotFoundHttpException('Submission not found.');
        return $submission;
    }

    private function findSubmissionForUpdate($uuid)
    {
        return (new SubmissionLinkRepository())->findForUpdate($uuid);
    }

    private function requiredReason($reason)
    {
        $reason = trim((string)$reason);
        if ($reason === '') throw new BadRequestHttpException('reason is required.');
        return $reason;
    }

    private function draftConflict($submission, $asResult = false)
    {
        $body = (new SubmittedSubmissionScope())->guardStatus($submission->status);
        return $body === null ? null : ($asResult ? ['status' => 409, 'body' => $body] : $body);
    }
}
