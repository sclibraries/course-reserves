<?php

namespace app\services;

use Yii;
use app\models\CourseOfferings;
use app\models\Courses;
use app\models\FacultySubmission;
use yii\web\NotFoundHttpException;

/** Links a staff-selected FOLIO listing to a submission under the publication lock order. */
class CourseSubmissionLinkService
{
    private $offeringLinks;

    public function __construct(?CourseOfferingLinkService $offeringLinks = null)
    {
        $this->offeringLinks = $offeringLinks ?: new CourseOfferingLinkService();
    }

    public function link($submissionId, $listingId, $identity)
    {
        $initial = FacultySubmission::findOne((int)$submissionId);
        if (!$initial) {
            throw new NotFoundHttpException('Faculty submission not found.');
        }

        $offeringLinks = $this->offeringLinks;
        $listing = $offeringLinks->fetchListing((string)$listingId, $initial->course_code);
        return Transactional::retrying(function () use ($initial, $listing, $listingId, $offeringLinks, $identity) {
            $sourceOfferingId = Yii::$app->db->createCommand(
                'SELECT offering_id FROM faculty_submissions WHERE submission_id = :id',
                [':id' => (int)$initial->submission_id]
            )->queryScalar();
            $offeringIds = $offeringLinks->existingOfferingIdsFromListing($listing);
            if ($sourceOfferingId !== false && $sourceOfferingId !== null) {
                $offeringIds[] = (int)$sourceOfferingId;
            }
            $offeringIds = array_values(array_unique(array_map('intval', $offeringIds)));
            (new PublicationDestinationLock())->lock(['offering_ids' => $offeringIds]);

            $submission = (new SubmissionLinkRepository())->findByIdForUpdate($initial->submission_id);
            if ((int)($submission->offering_id ?? 0) !== (int)($sourceOfferingId ?? 0)) {
                throw new ItemAssociationChanged('The submission offering changed during relink.');
            }
            $match = (new SubmissionLinkMatchRule())->evaluate($submission->attributes, $listing);
            if ($match['match'] !== 'exact') {
                return ['status' => 409, 'body' => ['error_code' => 'not_exact_match', 'fields' => $match['fields']]];
            }

            if ($submission->link_state === 'linked'
                && (int)$submission->offering_id > 0
                && trim((string)$submission->folio_course_listing_id) === trim((string)$listingId)
                && in_array((int)$submission->offering_id, $offeringIds, true)) {
                $offering = CourseOfferings::findOne((int)$submission->offering_id);
                $course = $offering ? Courses::findOne((int)$offering->course_id) : null;
                if ($offering && $course) {
                    $folderScaffold = (new SubmissionCourseScaffoldService())
                        ->ensureSubmissionCourseScaffold($submission, true);
                    return $this->success($submission, $course, $offering, $folderScaffold);
                }
            }

            $guard = new SubmissionPublishedItemsGuard();
            $itemState = $guard->itemsForSubmission($submission->submission_id);
            if ($guard->blocks($itemState['items'])) {
                return ['status' => 409, 'body' => ['error_code' => 'items_published']];
            }

            $before = $this->snapshot($submission);
            $result = $offeringLinks->findOrCreateFromListing($listing, true);
            $targetOfferingId = (int)$result['offering']->offering_id;
            if (empty($result['offering_created']) && !in_array($targetOfferingId, $offeringIds, true)) {
                throw new ItemAssociationChanged('The target offering changed during relink.');
            }
            $submission->offering_id = $result['offering']->offering_id;
            $submission->folio_course_listing_id = $result['offering']->folio_course_id;
            $submission->link_state = 'linked';
            $submission->link_flag = null;
            $submission->linked_at = date('Y-m-d H:i:s');
            $submission->linked_by = $identity->username ?? (string)$identity->id;
            if (!$submission->save()) {
                throw new \yii\web\ServerErrorHttpException(
                    'Failed to update submission: ' . json_encode($submission->getErrors())
                );
            }

            $folderScaffold = (new SubmissionCourseScaffoldService())->ensureSubmissionCourseScaffold($submission, true);
            (new WorkflowEventLog())->record(
                $submission->submission_id,
                null,
                ['username' => $submission->linked_by, 'role' => $identity->role],
                'linked',
                null,
                $before,
                $this->snapshot($submission)
            );

            return $this->success($submission, $result['course'], $result['offering'], $folderScaffold);
        });
    }

    private function success(FacultySubmission $submission, Courses $course, CourseOfferings $offering, array $folderScaffold)
    {
        return [
            'status' => 200,
            'body' => [
                'success' => true,
                'course' => $course->toArray(),
                'offering' => $offering->toArray(),
                'submission' => [
                    'submission_id' => $submission->submission_id,
                    'submission_uuid' => $submission->submission_uuid,
                    'offering_id' => $submission->offering_id,
                    'folio_course_listing_id' => $submission->folio_course_listing_id,
                ],
                'folder_scaffold' => $folderScaffold,
            ],
        ];
    }

    private function snapshot(FacultySubmission $submission)
    {
        return [
            'link_state' => $submission->link_state,
            'link_flag' => $submission->link_flag,
            'offering_id' => $submission->offering_id,
            'folio_course_listing_id' => $submission->folio_course_listing_id,
            'linked_at' => $submission->linked_at,
            'linked_by' => $submission->linked_by,
        ];
    }
}
