<?php

use PHPUnit\Framework\Assert;

/** Keeps the relink cases beside the named Cest without growing it past the file limit. */
trait Api080CourseLinkRelinkCestCases
{
    public function courseRelinkRejectsMarkerFreeOwnersAndAttachments(FunctionalTester $I)
    {
        foreach (['owner', 'attachment'] as $mode) {
            $suffix = 'published-' . $mode . '-' . bin2hex(random_bytes(3));
            $uuid = $this->insertSubmission($suffix);
            $listing = $this->listing();
            $this->linkCourseSubmission($I, $uuid, $listing);
            $itemId = $this->insertNewItem($this->submissionId($uuid));
            $offeringId = $this->offeringId($uuid);
            $pointer = $this->publishedFixtures->createElectronicDestination($offeringId, $suffix);
            $item = ['kind' => 'new', 'id' => $itemId];
            $registry = new \app\services\PublicationDestinationRegistry();
            $result = $mode === 'owner'
                ? $registry->registerOwned($item, $pointer)
                : $registry->attach($item, $pointer);
            Assert::assertSame(200, $result['status']);
            if ($mode === 'owner') {
                $this->publishedFixtures->trackDestination((int)$result['body']['destination']['id']);
            }
            $target = $this->targetListing($suffix);
            $events = $this->eventCount($uuid);
            $this->post($I, 'course/link-course-offering', [
                'submission_id' => $this->submissionId($uuid), 'selectedCourse' => $target,
            ]);

            $I->seeResponseCodeIs(409);
            Assert::assertSame('items_published', $this->response($I)['error_code']);
            Assert::assertSame($offeringId, $this->offeringId($uuid));
            Assert::assertSame($events, $this->eventCount($uuid));
            $itemRow = $this->publishedFixtures->itemRow(['kind' => 'new', 'id' => $itemId]);
            foreach ([
                'materialized_resource_id', 'materialized_course_resource_id',
                'materialized_physical_reference_id', 'materialized_at',
            ] as $marker) {
                Assert::assertNull($itemRow[$marker]);
            }
        }
    }

    public function courseRelinkRejectsMarkerFreeReuseOwnerOfSameSubmission(FunctionalTester $I)
    {
        $suffix = 'reuse-owner-' . bin2hex(random_bytes(3));
        $uuid = $this->insertSubmission($suffix);
        $source = $this->listing();
        $source['courseListingId'] .= '-' . $suffix;
        $source['id'] = $source['courseListingId'];
        $this->linkCourseSubmission($I, $uuid, $source);
        $offeringId = $this->offeringId($uuid);
        \Yii::$app->db->createCommand()->insert('submission_reuse_resources', [
            'submission_id' => $this->submissionId($uuid),
            'faculty_notes' => 'Synthetic same-submission reuse item',
            'source_snapshot_json' => '{"title":"Synthetic reuse"}',
            'item_status' => 'pending',
        ])->execute();
        $itemId = (int)\Yii::$app->db->getLastInsertID();
        $pointer = $this->publishedFixtures->createElectronicDestination($offeringId, $suffix);
        $owner = (new \app\services\PublicationDestinationRegistry())->registerOwned([
            'kind' => 'reuse', 'id' => $itemId,
        ], $pointer);
        Assert::assertSame(200, $owner['status']);
        $this->publishedFixtures->trackDestination((int)$owner['body']['destination']['id']);
        $this->post($I, 'course/link-course-offering', [
            'submission_id' => $this->submissionId($uuid), 'selectedCourse' => $this->targetListing($suffix),
        ]);

        $I->seeResponseCodeIs(409);
        Assert::assertSame('items_published', $this->response($I)['error_code']);
        Assert::assertSame($offeringId, $this->offeringId($uuid));
    }

    public function courseRelinkFindsAnUnboundTargetByCourseTermSectionPair(FunctionalTester $I)
    {
        $suffix = 'pair-target-' . bin2hex(random_bytes(3));
        $uuid = $this->insertSubmission($suffix);
        $source = $this->listing();
        $source['courseListingId'] .= '-' . $suffix;
        $source['id'] = $source['courseListingId'];
        $this->linkCourseSubmission($I, $uuid, $source);
        $sourceOfferingId = $this->offeringId($uuid);
        $target = $this->targetListing($suffix);
        $targetRows = $this->publishedFixtures->createCourseOffering([
            'course_number' => $target['courseNumber'],
            'course_name' => $target['name'],
            'department_id' => $target['departmentId'],
            'location_id' => $target['courseListingObject']['locationId'],
        ], [
            'folio_course_id' => null,
            'term_id' => $target['courseListingObject']['termId'],
            'term_name' => $target['courseListingObject']['termObject']['name'],
            'section_name' => $target['sectionName'],
        ]);
        $targetOfferingId = $targetRows['offering_id'];
        $this->post($I, 'course/link-course-offering', [
            'submission_id' => $this->submissionId($uuid), 'selectedCourse' => $target,
        ]);

        $I->seeResponseCodeIs(200);
        Assert::assertNotSame($sourceOfferingId, $targetOfferingId);
        Assert::assertSame($targetOfferingId, $this->offeringId($uuid));
        Assert::assertSame($target['courseListingId'], \Yii::$app->db->createCommand(
            'SELECT folio_course_id FROM course_offerings WHERE offering_id = :id',
            [':id' => $targetOfferingId]
        )->queryScalar());
    }

    public function numericCourseLinkAcceptsNullSubmissionUuid(FunctionalTester $I)
    {
        $db = \Yii::$app->db;
        $db->createCommand()->insert('faculty_submissions', [
            'submission_uuid' => null,
            'shibboleth_user_id' => $this->prefix . 'null-uuid-' . bin2hex(random_bytes(3)),
            'term_code' => 'Synthetic FOLIO Term', 'course_code' => 'TST 080',
            'section' => '01', 'course_title' => $this->prefix . 'null-uuid', 'status' => 'submitted',
        ])->execute();
        $submissionId = (int)$db->getLastInsertID();
        $listing = $this->listing();
        $listing['courseListingId'] .= '-null-uuid-' . bin2hex(random_bytes(3));
        $listing['id'] = $listing['courseListingId'];
        $this->post($I, 'course/link-course-offering', [
            'submission_id' => $submissionId, 'selectedCourse' => $listing,
        ]);

        $I->seeResponseCodeIs(200);
        Assert::assertSame((string)$submissionId, $this->response($I)['submission']['submission_id']); // bigint unsigned columns come back as strings
        Assert::assertNull($this->response($I)['submission']['submission_uuid']);
    }

    public function courseRelinkNoOpKeepsThePublishedLinkUnchanged(FunctionalTester $I)
    {
        $suffix = 'no-op-' . bin2hex(random_bytes(3));
        $uuid = $this->insertSubmission($suffix);
        $listing = $this->listing();
        $listing['courseListingId'] .= '-' . $suffix;
        $listing['id'] = $listing['courseListingId'];
        $this->linkCourseSubmission($I, $uuid, $listing);
        $itemId = $this->insertNewItem($this->submissionId($uuid));
        $offeringId = $this->offeringId($uuid);
        $pointer = $this->publishedFixtures->createElectronicDestination($offeringId, $suffix);
        $owner = (new \app\services\PublicationDestinationRegistry())->registerOwned(
            ['kind' => 'new', 'id' => $itemId], $pointer
        );
        Assert::assertSame(200, $owner['status']);
        $this->publishedFixtures->trackDestination((int)$owner['body']['destination']['id']);
        $linkedAt = \Yii::$app->db->createCommand(
            'SELECT linked_at FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $this->submissionId($uuid)]
        )->queryScalar();
        $events = $this->eventCount($uuid);
        $this->post($I, 'course/link-course-offering', [
            'submission_id' => $this->submissionId($uuid), 'selectedCourse' => $listing,
        ]);

        $I->seeResponseCodeIs(200);
        Assert::assertSame($events, $this->eventCount($uuid));
        Assert::assertSame($linkedAt, \Yii::$app->db->createCommand(
            'SELECT linked_at FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $this->submissionId($uuid)]
        )->queryScalar());
    }

    private function targetListing($suffix)
    {
        $listing = $this->listing();
        $listingId = $this->prefix . 'target-listing-' . $suffix;
        $listing['courseListingId'] = $listingId;
        $listing['id'] = $listingId;
        $listing['courseListingObject']['locationId'] = $this->prefix . 'target-location-' . $suffix;
        $this->folio->listings[$listingId] = $listing;
        return $listing;
    }

    private function eventCount($uuid)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE submission_id = :id',
            [':id' => $this->submissionId($uuid)]
        )->queryScalar();
    }
}
