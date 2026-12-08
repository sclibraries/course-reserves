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

    public function run($uuid, array $listing, array $actor, $reason, $override, array $resolvedAttributes, $retryable)
    {
        $discovered = $this->findSubmission($uuid);
        $sourceOfferingId = (int)($discovered->offering_id ?? 0);
        $targetOfferingIds = $this->courseOfferingService->existingOfferingIdsFromListing($listing);
        $offeringIds = $targetOfferingIds;
        if ($sourceOfferingId) $offeringIds[] = $sourceOfferingId;
        $offeringIds = array_values(array_unique(array_map('intval', $offeringIds)));
        sort($offeringIds, SORT_NUMERIC);
        (new PublicationDestinationLock())->lock(['offering_ids' => $offeringIds]);

        $currentTargetIds = array_values(array_unique(array_map(
            'intval',
            $this->courseOfferingService->existingOfferingIdsFromListing($listing, true)
        )));
        if ($retryable && array_diff($currentTargetIds, $offeringIds)) {
            throw new ItemAssociationChanged('The target offering set changed during link.');
        }

        $submission = (new SubmissionLinkRepository())->findForUpdate($uuid);
        if ((int)($submission->offering_id ?? 0) !== $sourceOfferingId) {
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
        if (empty($matchAttributes['roster_term_id']) && !empty($resolvedAttributes['roster_term_id'])) {
            $matchAttributes['roster_term_id'] = $resolvedAttributes['roster_term_id'];
            $matchAttributes['term_code'] = $resolvedAttributes['term_code'];
        }
        $match = $this->matchRule->evaluate($matchAttributes, $listing);
        if (!$override && $match['match'] !== 'exact') {
            return ['status' => 409, 'body' => [
                'error_code' => 'not_exact_match',
                'fields' => $match['fields'],
                'term_verified' => $match['term_verified'],
            ]];
        }
        if (empty($submission->roster_term_id) && !empty($matchAttributes['roster_term_id'])) {
            $submission->roster_term_id = $matchAttributes['roster_term_id'];
            $submission->term_code = $matchAttributes['term_code'];
        }

        $result = $this->courseOfferingService->findOrCreateFromListing($listing, true);
        $targetOfferingId = (int)$result['offering']->offering_id;
        if ($retryable && empty($result['offering_created']) && !in_array($targetOfferingId, $offeringIds, true)) {
            throw new ItemAssociationChanged('The target offering changed during link.');
        }

        $submission->link_state = 'linked';
        $submission->link_flag = $override ? 'mismatch_override' : null;
        $submission->offering_id = $result['offering']->offering_id;
        $submission->folio_course_listing_id = $result['offering']->folio_course_id;
        $submission->linked_at = date('Y-m-d H:i:s');
        $submission->linked_by = $actor['username'];
        if (!$submission->save()) {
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
}
