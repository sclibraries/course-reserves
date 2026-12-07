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
    public function link($submissionId, $listingId, $identity)
    {
        $initial = FacultySubmission::findOne((int)$submissionId);
        if (!$initial) {
            throw new NotFoundHttpException('Faculty submission not found.');
        }

        $offeringLinks = new CourseOfferingLinkService();
        $listing = $offeringLinks->fetchListing((string)$listingId, $initial->course_code);
        return Transactional::retrying(function () use ($initial, $listing, $offeringLinks, $identity) {
            $sourceOfferingId = Yii::$app->db->createCommand(
                'SELECT offering_id FROM faculty_submissions WHERE submission_id = :id',
                [':id' => (int)$initial->submission_id]
            )->queryScalar();
            $offeringIds = $this->existingOfferingIds($listing);
            if ($sourceOfferingId !== false && $sourceOfferingId !== null) {
                $offeringIds[] = (int)$sourceOfferingId;
            }
            (new PublicationDestinationLock())->lock(['offering_ids' => $offeringIds]);

            $submission = (new SubmissionLinkRepository())->findForUpdate($initial->submission_uuid);
            if ((int)($submission->offering_id ?? 0) !== (int)($sourceOfferingId ?? 0)) {
                throw new ItemAssociationChanged('The submission offering changed during relink.');
            }
            $match = (new SubmissionLinkMatchRule())->evaluate($submission->attributes, $listing);
            if ($match['match'] !== 'exact') {
                return ['status' => 409, 'body' => ['error_code' => 'not_exact_match', 'fields' => $match['fields']]];
            }
            if ((new SubmissionPublishedItemsGuard())->blocks($submission->submission_id)) {
                return ['status' => 409, 'body' => ['error_code' => 'items_published']];
            }

            $before = $this->snapshot($submission);
            $result = $offeringLinks->findOrCreateFromListing($listing);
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

            $folderScaffold = (new SubmissionCourseScaffoldService())->ensureSubmissionCourseScaffold($submission);
            (new WorkflowEventLog())->record(
                $submission->submission_id,
                null,
                ['username' => $submission->linked_by, 'role' => $identity->role],
                'linked',
                null,
                $before,
                $this->snapshot($submission)
            );

            return [
                'status' => 200,
                'body' => [
                    'success' => true,
                    'course' => $result['course']->toArray(),
                    'offering' => $result['offering']->toArray(),
                    'submission' => [
                        'submission_id' => $submission->submission_id,
                        'submission_uuid' => $submission->submission_uuid,
                        'offering_id' => $submission->offering_id,
                        'folio_course_listing_id' => $submission->folio_course_listing_id,
                    ],
                    'folder_scaffold' => $folderScaffold,
                ],
            ];
        });
    }

    private function existingOfferingIds(array $listing)
    {
        $listingObject = $listing['courseListingObject'] ?? [];
        $listingId = $listing['courseListingId'] ?? $listingObject['id'] ?? $listing['id'] ?? null;
        $offeringIds = $listingId
            ? CourseOfferings::find()->select('offering_id')->where(['folio_course_id' => $listingId])->column()
            : [];

        $courseNumber = trim((string)($listing['courseNumber'] ?? ''));
        $termId = $listingObject['termId'] ?? null;
        if ($courseNumber === '' || $termId === null || $termId === '') {
            return $offeringIds;
        }
        $courseQuery = Courses::find()->select('course_id')->where(['course_number' => $courseNumber]);
        $locationId = $listingObject['locationId'] ?? null;
        if ($locationId !== null && $locationId !== '') {
            $courseQuery->andWhere(['location_id' => (string)$locationId]);
        }
        $courseIds = $courseQuery->column();
        if ($courseIds) {
            $section = (string)($listing['sectionName'] ?? $listingObject['sectionName'] ?? '');
            $pairIds = CourseOfferings::find()->select('offering_id')->where([
                'course_id' => $courseIds,
                'term_id' => (string)$termId,
                'section_name' => $section,
            ])->column();
            $offeringIds = array_merge($offeringIds, $pairIds);
        }
        return array_values(array_unique(array_map('intval', $offeringIds)));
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
