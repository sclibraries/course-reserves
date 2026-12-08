<?php

namespace app\services;

use app\models\FacultySubmission;
use yii\web\NotFoundHttpException;
use yii\web\ServerErrorHttpException;

/** Performs one offering-first attempt to link a submission to a FOLIO listing. */
class SubmissionLinkAttempt
{
    private $courseOfferingService;
    private $matchRule;
    private $eventLog;

    public function __construct(
        CourseOfferingLinkService $courseOfferingService,
        SubmissionLinkMatchRule $matchRule,
        WorkflowEventLog $eventLog
    ) {
        $this->courseOfferingService = $courseOfferingService;
        $this->matchRule = $matchRule;
        $this->eventLog = $eventLog;
    }

    public function run(
        $uuid,
        array $listing,
        array $actor,
        $reason,
        $override,
        array $resolvedAttributes,
        $retryable,
        $attemptNumber = 1,
        $preflightRosterTermWasEmpty = true
    )
    {
        $discovered = $this->findSubmission($uuid);
        $sourceOfferingId = (int)($discovered->offering_id ?? 0);
        $targetOfferingIds = $this->normalizedIds(
            $this->courseOfferingService->existingOfferingIdsFromListing($listing)
        );
        $offeringIds = $targetOfferingIds;
        if ($sourceOfferingId) $offeringIds[] = $sourceOfferingId;
        $offeringIds = array_values(array_unique(array_map('intval', $offeringIds)));
        sort($offeringIds, SORT_NUMERIC);
        (new PublicationDestinationLock())->lock(['offering_ids' => $offeringIds]);

        $submission = (new SubmissionLinkRepository())->findForUpdate($uuid);
        if ($retryable && (int)($submission->offering_id ?? 0) !== $sourceOfferingId) {
            throw new ItemAssociationChanged('The submission offering changed during link.');
        }
        if ($body = (new SubmittedSubmissionScope())->guardStatus($submission->status)) {
            return ['status' => 409, 'body' => $body];
        }
        if ($submission->link_state === 'linked') {
            return ['status' => 409, 'body' => [
                'error_code' => 'already_linked',
                'linked_by' => $submission->linked_by,
            ]];
        }

        $before = SubmissionLinkSnapshot::fromSubmission($submission);
        $matchAttributes = $submission->attributes;
        $resolvedTermIsCurrent = $preflightRosterTermWasEmpty
            && empty($submission->roster_term_id)
            && !empty($resolvedAttributes['roster_term_id'])
            && (string)$submission->academic_period === (string)($resolvedAttributes['academic_period'] ?? '');
        $resolvedTermIsStale = $preflightRosterTermWasEmpty
            && empty($submission->roster_term_id)
            && !empty($resolvedAttributes['roster_term_id'])
            && !$resolvedTermIsCurrent;
        if ($resolvedTermIsStale && $retryable && (int)$attemptNumber === 1) {
            throw new ItemAssociationChanged('The submission academic period changed during link.');
        }
        if ($resolvedTermIsCurrent) {
            $matchAttributes['roster_term_id'] = $resolvedAttributes['roster_term_id'];
            $matchAttributes['term_code'] = $resolvedAttributes['term_code'];
        } elseif ($resolvedTermIsStale && !$override) {
            $matchAttributes['roster_term_id'] = null;
            $matchAttributes['term_code'] = '';
        }
        $match = $this->matchRule->evaluate($matchAttributes, $listing);
        if (!$override && $match['match'] !== 'exact') {
            return ['status' => 409, 'body' => [
                'error_code' => 'not_exact_match',
                'fields' => $match['fields'],
                'term_verified' => $match['term_verified'],
            ]];
        }

        $currentTargetIds = $this->normalizedIds(
            $this->courseOfferingService->existingOfferingIdsFromListing($listing, true)
        );
        if ($retryable && $currentTargetIds !== $targetOfferingIds) {
            throw new ItemAssociationChanged('The target offering set changed during link.');
        }
        if (empty($submission->roster_term_id) && !empty($matchAttributes['roster_term_id'])) {
            $submission->roster_term_id = $matchAttributes['roster_term_id'];
            $submission->term_code = $matchAttributes['term_code'];
        }

        $result = $this->courseOfferingService->findOrCreateFromListing($listing, true);
        $targetOfferingId = (int)$result['offering']->offering_id;
        if ($retryable && empty($result['offering_created']) && !in_array($targetOfferingId, $targetOfferingIds, true)) {
            throw new ItemAssociationChanged('The target offering changed during link.');
        }

        $submission->link_state = 'linked';
        $submission->link_flag = $override ? 'mismatch_override' : null;
        $submission->offering_id = $result['offering']->offering_id;
        $submission->folio_course_listing_id = $result['offering']->folio_course_id;
        $submission->linked_at = date('Y-m-d H:i:s');
        $submission->linked_by = $actor['username'];
        if (!CurrentReadValidator::validateAndSave($submission)) {
            throw new ServerErrorHttpException('Failed to link submission: ' . json_encode($submission->getErrors()));
        }

        (new SubmissionCourseScaffoldService())->ensureSubmissionCourseScaffold($submission, true);
        $this->eventLog->record(
            $submission->submission_id,
            null,
            $actor,
            $override ? 'link_override' : 'linked',
            $reason,
            $before,
            SubmissionLinkSnapshot::fromSubmission($submission)
        );
        $response = (new SubmissionLinkPresenter())->present($submission);
        $response['course'] = $result['course']->toArray();
        $response['offering'] = $result['offering']->toArray();
        return ['status' => 200, 'body' => $response];
    }

    private function findSubmission($uuid)
    {
        $submission = FacultySubmission::find()->where(['submission_uuid' => $uuid])->one();
        if (!$submission) throw new NotFoundHttpException('Submission not found.');
        return $submission;
    }

    private function normalizedIds(array $ids)
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }
}
