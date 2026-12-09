<?php

require_once __DIR__ . '/../Api116B3c1b3CopyForwardAssertions.php';

/** Database fixtures and assertions shared by the copy-forward concurrency cases. */
trait Api116B3c1b2CopyForwardTestSupport
{
    private function courseForOffering($offeringId)
    {
        return \Yii::$app->db->createCommand(
            'SELECT c.course_id, c.permanent_course_uuid, co.folio_course_id, co.term_id, co.term_name, '
            . 'co.section_name, co.start_date, co.end_date FROM course_offerings co '
            . 'INNER JOIN courses c ON c.course_id = co.course_id WHERE co.offering_id = :id',
            [':id' => $offeringId]
        )->queryOne();
    }

    private function copyRequest(array $course, array $offering)
    {
        return [
            'course_id' => $course['course_id'],
            'folio_course_id' => $offering['folio_course_id'],
            'term_id' => $offering['term_id'],
            'term_name' => $offering['term_name'],
            'section_name' => $offering['section_name'],
            'start_date' => $offering['start_date'],
            'end_date' => $offering['end_date'],
        ];
    }

    private function targetOfferingId($courseId, $termId)
    {
        $id = \Yii::$app->db->createCommand(
            'SELECT offering_id FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id '
            . 'AND section_name = :section',
            [':course_id' => $courseId, ':term_id' => $termId, ':section' => '01']
        )->queryScalar();
        return $id === false ? null : (int)$id;
    }

    private function targetOfferingCount($courseId, $termId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id '
            . 'AND section_name = :section',
            [':course_id' => $courseId, ':term_id' => $termId, ':section' => '01']
        )->queryScalar();
    }

    private function courseResourceId($offeringId, $resourceId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT course_resource_id FROM course_resources WHERE offering_id = :offering_id '
            . 'AND resource_id = :resource_id',
            [':offering_id' => $offeringId, ':resource_id' => $resourceId]
        )->queryScalar();
    }

    private function courseResource($id)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM course_resources WHERE course_resource_id = :id', [':id' => $id]
        )->queryOne();
    }

    private function destinationCount($courseResourceId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM publication_destinations WHERE course_resource_id = :id',
            [':id' => $courseResourceId]
        )->queryScalar();
    }

    private function seedPublishedAttachment(array $pointer)
    {
        $owner = $this->item('copy-forward-owner', $pointer['offering_id']);
        $attached = $this->item('copy-forward-attached', $pointer['offering_id']);
        $destinationId = $this->tracker->insertDestination($pointer, [
            'owner_item_kind' => $owner['kind'],
            'owner_item_id' => $owner['id'],
            'owner_live' => 1,
            'ownership_source' => 'published',
        ]);
        $attachmentId = $this->tracker->insertAttachment($destinationId, $attached, [
            'destination_kind' => 'electronic',
            'course_resource_id' => $pointer['course_resource_id'],
            'resource_id' => $pointer['resource_id'],
            'name' => 'Synthetic published attachment snapshot',
        ]);
        return [
            'destination_id' => $destinationId,
            'destination' => $this->destinationRow($destinationId),
            'attachment_id' => $attachmentId,
            'attachment' => $this->row('publication_attachments', 'id = :id', [':id' => $attachmentId]),
        ];
    }

    private function assertCopyState($expectedPair, $courseResourceId, array $publication)
    {
        \PHPUnit\Framework\Assert::assertSame($expectedPair, $this->courseResource($courseResourceId));
        \PHPUnit\Framework\Assert::assertSame(
            $publication['destination'], $this->destinationRow($publication['destination_id'])
        );
        \PHPUnit\Framework\Assert::assertSame(
            $publication['attachment'],
            $this->row('publication_attachments', 'id = :id', [':id' => $publication['attachment_id']])
        );
    }
}
