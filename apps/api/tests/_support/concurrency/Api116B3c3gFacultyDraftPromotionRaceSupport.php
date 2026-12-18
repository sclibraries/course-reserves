<?php

use PHPUnit\Framework\Assert;

trait Api116B3c3gFacultyDraftPromotionRaceSupport
{
    private function assertConcurrentPromotions()
    {
        $fixture = $this->promotionDraftFixture('double-submit');
        $promotion = [
            'actor' => $fixture['actor'],
            'submission_id' => $fixture['submission_id'],
        ];
        $rowLock = '/^SELECT \* FROM `?faculty_submissions`?.*submission_id.*FOR UPDATE/i';
        $paused = $this->pauseAt('first', 'faculty_submission_promote', array_merge($promotion, [
            'pause_submission_lock' => true,
        ]), 'locked');
        $this->assertPause($paused, 'faculty_submission_row', $rowLock);

        $this->startOperation('second', 'faculty_submission_promote', $promotion);
        $this->awaitWaiting('second', $rowLock, 1000);
        $this->supervisor->release('first', 'locked', 1);

        $frames = $this->finishWorkers(['first', 'second']);
        $first = $frames['first']['result'];
        $second = $frames['second']['result'];
        Assert::assertSame(200, $first['status'], json_encode($first));
        Assert::assertSame('submitted', $first['body']['status']);
        Assert::assertSame(400, $second['status'], json_encode($second));
        Assert::assertSame('Submission is not a draft', $second['error']);
        Assert::assertSame([0, 0], [$first['level_before'], $first['level_after']]);
        Assert::assertSame([0, 0], [$second['level_before'], $second['level_after']]);
        Assert::assertSame('submitted', \Yii::$app->db->createCommand(
            'SELECT status FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $fixture['submission_id']]
        )->queryScalar());
    }

    private function assertDraftPromotionRace($order)
    {
        $fixture = $this->promotionDraftFixture($order);
        $updateData = $fixture['payload'];
        $updateData['draft_version'] = 1;
        $updateData['metadata']['emailConfirmation'] = true;
        $update = [
            'actor' => $fixture['actor'],
            'data' => $updateData,
            'submission_id' => $fixture['submission_id'],
        ];
        $promotion = [
            'actor' => $fixture['actor'],
            'submission_id' => $fixture['submission_id'],
        ];
        $rowLock = '/^SELECT \* FROM `?faculty_submissions`?.*submission_id.*FOR UPDATE/i';

        if ($order === 'update-first') {
            $paused = $this->pauseAt('update', 'faculty_submission_update', array_merge($update, [
                'pause_submission_lock' => true,
            ]), 'locked');
            $this->assertPause($paused, 'faculty_submission_row', $rowLock);
            $this->startOperation('promotion', 'faculty_submission_promote', $promotion);
            $this->awaitWaiting('promotion', $rowLock, 1000);
            $this->supervisor->release('update', 'locked', 1);
        } else {
            $paused = $this->pauseAt('promotion', 'faculty_submission_promote', array_merge($promotion, [
                'pause_submission_lock' => true,
            ]), 'locked');
            $this->assertPause($paused, 'faculty_submission_row', $rowLock);
            $this->startOperation('update', 'faculty_submission_update', $update);
            $this->awaitWaiting('update', $rowLock, 1000);
            $this->supervisor->release('promotion', 'locked', 1);
        }

        $frames = $this->finishWorkers(['update', 'promotion']);
        $updateResult = $frames['update']['result'];
        $promotionResult = $frames['promotion']['result'];
        Assert::assertSame([0, 0], [$updateResult['level_before'], $updateResult['level_after']]);
        Assert::assertSame([0, 0], [$promotionResult['level_before'], $promotionResult['level_after']]);
        Assert::assertSame(200, $promotionResult['status'], json_encode($promotionResult));
        Assert::assertSame('submitted', $promotionResult['body']['status']);

        $rawPayload = \Yii::$app->db->createCommand(
            'SELECT raw_payload FROM submission_metadata WHERE submission_id = :id',
            [':id' => $fixture['submission_id']]
        )->queryScalar();
        $submission = \Yii::$app->db->createCommand(
            'SELECT status, email_confirmation_status, email_confirmation_requested_at '
            . 'FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $fixture['submission_id']]
        )->queryOne();
        Assert::assertSame('submitted', $submission['status']);
        if ($order === 'update-first') {
            Assert::assertSame(200, $updateResult['status'], json_encode($updateResult));
            Assert::assertTrue(json_decode($rawPayload, true)['metadata']['emailConfirmation']);
            Assert::assertSame('requested', $submission['email_confirmation_status']);
            Assert::assertNotEmpty($submission['email_confirmation_requested_at']);
        } else {
            Assert::assertSame(400, $updateResult['status'], json_encode($updateResult));
            Assert::assertSame('Submission is not a draft', $updateResult['error']);
            Assert::assertSame($fixture['raw_payload'], $rawPayload);
            Assert::assertSame('not_requested', $submission['email_confirmation_status']);
            Assert::assertNull($submission['email_confirmation_requested_at']);
        }
    }

    private function promotionDraftFixture($suffix)
    {
        $ownerId = 'test-api116b3c3g-race-' . $suffix . '-' . substr(md5(uniqid('', true)), 0, 8);
        $smithId = sprintf('999%06d', mt_rand(0, 999999));
        $courseId = 'TST-116B3G-01';
        $period = 'AP_209909';
        $rosterRow = [
            'academic_period' => $period,
            'course_id' => $courseId,
            'smith_id' => $smithId,
        ];
        $this->promotionRosterRows[] = $rosterRow;
        $this->ownerIds[] = $ownerId;
        \Yii::$app->db->createCommand()->insert('course_assignments', array_merge($rosterRow, [
            'course_title' => 'Synthetic API-116B3c3g promotion course',
            'role' => 'Instructor',
        ]))->execute();

        $payload = [
            'its_course_id' => $courseId,
            'academic_period' => $period,
            'courseInfo' => [
                'courseCode' => 'TST 116B3G',
                'courseTitle' => 'Synthetic API-116B3c3g promotion course',
                'term' => 'Synthetic API-116B3c3g term',
                'section' => '01',
                'instructors' => 'Synthetic API-116B3c3g Faculty',
            ],
            'resources' => [[
                'resource_data' => ['title' => 'Synthetic API-116B3c3g race reading'],
                'display_order' => 0,
            ]],
            'folders' => [],
            'metadata' => [
                'emailConfirmation' => false,
                'submittedBy' => ['fullName' => 'Synthetic API-116B3c3g Faculty'],
                'totalItems' => 1,
                'totalFolders' => 0,
                'ungroupedItems' => 1,
            ],
        ];
        $uuid = '78000000-0000-4000-8000-' . substr(md5(uniqid('', true)), 0, 12);
        $submissionId = TestSubmissionFixture::create($uuid, $ownerId, [
            'term_code' => $payload['courseInfo']['term'],
            'course_code' => $payload['courseInfo']['courseCode'],
            'section' => $payload['courseInfo']['section'],
            'course_title' => $payload['courseInfo']['courseTitle'],
            'its_course_id' => $courseId,
            'academic_period' => $period,
            'status' => 'draft',
            'draft_version' => 1,
        ]);
        (new \app\services\SubmissionPayloadService())->replace(
            $submissionId,
            $payload,
            ['user_id' => $ownerId]
        );

        return [
            'submission_id' => $submissionId,
            'raw_payload' => \Yii::$app->db->createCommand(
                'SELECT raw_payload FROM submission_metadata WHERE submission_id = :id',
                [':id' => $submissionId]
            )->queryScalar(),
            'payload' => $payload,
            'actor' => [
                'user_id' => $ownerId,
                'role' => 'faculty',
                'internal_id' => $smithId,
                'display_name' => 'Synthetic API-116B3c3g Faculty',
            ],
        ];
    }
}
