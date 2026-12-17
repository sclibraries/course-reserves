<?php

use PHPUnit\Framework\Assert;

trait Api116B3c3eFacultyInsertRaceSupport
{
    private function assertSourceSweepRace($writer, $expectedStatus)
    {
        $source = $this->sourceWithReusedItem('sweep-' . $writer);
        $writerRequest = $this->writerRequest($writer, $source['resource_id'], 'sweep-' . $writer);
        if ($writer !== 'update') {
            $writerRequest['payload']['pause_source_share_lock'] = false;
        }
        $this->startOperation('sweep', 'draft_delete_sweep', [
            'resource_id' => $source['resource_id'],
            'external_note' => 'Synthetic source edit during faculty item insert',
        ]);
        $sweepPause = $this->supervisor->awaitPhase('sweep', 'locked', 1);
        $this->assertPause($sweepPause, 'source_sweep', '/submission_reuse_resources item .*FOR UPDATE/i');

        $this->startOperation('writer', $writerRequest['operation'], $writerRequest['payload']);
        if ($writer === 'update') {
            $submissionPattern = '/^SELECT \* FROM `?faculty_submissions`? WHERE `?submission_id`? = .*FOR UPDATE/i';
            $this->awaitWaiting('writer', $submissionPattern, 1000);
        } else {
            $this->awaitWriterLockWait('writer', '/^INSERT INTO `?submission_new_resources`?/i');
        }
        $this->supervisor->release('sweep', 'locked', 1);

        $frames = $this->finishWorkers(['sweep', 'writer']);
        $sweep = $frames['sweep']['result'];
        $writerResult = $frames['writer']['result'];
        Assert::assertSame([0, 0], [$sweep['level_before'], $sweep['level_after']]);
        Assert::assertSame($expectedStatus, $writerResult['status'], json_encode($writerResult));
        Assert::assertSame([0, 0], [$writerResult['level_before'], $writerResult['level_after']]);
        Assert::assertNotEmpty($this->queriesMatching(
            $frames['sweep']['queries'],
            '/FROM faculty_submissions s STRAIGHT_JOIN submission_new_resources item .*FOR UPDATE/i'
        ));
        Assert::assertNotEmpty($this->queriesMatching(
            $frames['sweep']['queries'],
            '/FROM faculty_submissions s STRAIGHT_JOIN submission_reuse_resources item .*FOR UPDATE/i'
        ));
        Assert::assertCount(1, $this->queriesMatching(
            $frames['sweep']['queries'],
            '/SELECT \* FROM resources WHERE resource_id = .*FOR UPDATE/i'
        ));
        if ($writer === 'update') {
            Assert::assertCount(1, $this->queriesMatching(
                $frames['writer']['queries'],
                '/^INSERT INTO `?submission_new_resources`?/i'
            ));
            Assert::assertCount(1, $this->queriesMatching($frames['writer']['queries'], $submissionPattern));
        }
        $this->assertInsertedReuse($writerResult, $source['resource_id'], $expectedStatus);
    }

    private function assertReverseResourceEditRace($writer, $expectedStatus)
    {
        $source = $this->sourceWithReusedItem('reverse-' . $writer);
        $writerRequest = $this->writerRequest($writer, $source['resource_id'], 'reverse-' . $writer);
        $this->startOperation('edit', 'faculty_submission_resource_edit', [
            'resource_id' => $source['resource_id'],
            'external_note' => 'Synthetic reverse-order source edit',
        ]);
        $editPause = $this->supervisor->advanceToPhase('edit', 'locked');
        Assert::assertSame(1, (int)$editPause['attempt']);

        $this->startOperation('writer', $writerRequest['operation'], $writerRequest['payload']);
        $sourceLockPause = $this->supervisor->awaitPhase('writer', 'locked', 1);
        $this->assertSourceShareLockPause($sourceLockPause);
        $this->supervisor->release('writer', 'locked', 1);
        $this->awaitWaiting('writer', '/FROM `?resources`? WHERE `?resource_id`? = .*LOCK IN SHARE MODE/i', 1000);
        $this->supervisor->release('edit', 'locked', 1);

        $frames = $this->finishWorkers(['edit', 'writer']);
        $edit = $frames['edit']['result'];
        $writerResult = $frames['writer']['result'];
        Assert::assertSame(200, $edit['status'], json_encode($edit));
        Assert::assertSame(1, $edit['resource_attempts'], 'Resource edit replayed.');
        Assert::assertSame([0, 0], [$edit['level_before'], $edit['level_after']]);
        Assert::assertSame($expectedStatus, $writerResult['status'], json_encode($writerResult));
        Assert::assertSame([0, 0], [$writerResult['level_before'], $writerResult['level_after']]);

        $shareLockIndexes = $this->queryIndexes(
            $frames['writer']['queries'],
            '/FROM `?resources`? WHERE `?resource_id`? = .*LOCK IN SHARE MODE/i'
        );
        $insertIndexes = $this->queryIndexes(
            $frames['writer']['queries'],
            '/^INSERT INTO `?submission_new_resources`?/i'
        );
        Assert::assertCount(2, $shareLockIndexes);
        Assert::assertCount(1, $insertIndexes);
        Assert::assertLessThan($shareLockIndexes[1], $shareLockIndexes[0]);
        Assert::assertLessThan($insertIndexes[0], $shareLockIndexes[1]);
        $this->assertInsertedReuse($writerResult, $source['resource_id'], $expectedStatus);
    }

    private function sourceWithReusedItem($suffix)
    {
        $source = $this->electronic($suffix);
        $item = $this->item($suffix . '-existing', $this->offering, 'legacy_reuse');
        $this->tracker->fixture()->setMarkers($item, ['source_resource_id' => (string)$source['resource_id']]);
        return $source;
    }

    private function writerRequest($writer, $sourceId, $suffix)
    {
        $data = $this->writerData($suffix);
        $data['resources'] = [[
            'resource_data' => ['title' => 'Synthetic reused source item', 'materialType' => 'book'],
            'is_reuse' => true,
            'source_resource_id' => (string)$sourceId,
            'display_order' => 0,
        ]];
        if ($writer === 'update') {
            $draft = $this->emptyDraft($suffix);
            $this->ownerIds[] = $draft['owner_id'];
            $data['draft_version'] = 1;
            return [
                'operation' => 'faculty_submission_update',
                'payload' => [
                    'actor' => ['user_id' => $draft['owner_id'], 'role' => 'faculty'],
                    'data' => $data,
                    'submission_id' => $draft['submission_id'],
                ],
            ];
        }
        $actor = ['user_id' => $this->newOwnerId($suffix), 'role' => 'staff'];
        return [
            'operation' => 'faculty_submission_' . ($writer === 'submit' ? 'submit' : 'create'),
            'payload' => ['actor' => $actor, 'data' => $data],
        ];
    }

    private function writerData($suffix)
    {
        return [
            'courseInfo' => [
                'courseCode' => 'TST 116B3E ' . strtoupper(substr(md5($suffix), 0, 6)),
                'courseTitle' => 'Synthetic API-116B3c3e ' . $suffix,
                'section' => '01',
                'term' => 'Fall 2027',
                'instructors' => 'Synthetic Faculty',
            ],
            'resources' => [],
        ];
    }

    private function emptyDraft($suffix)
    {
        $draft = $this->item('empty-draft-' . $suffix);
        $holder = $this->item('empty-draft-holder-' . $suffix);
        $db = \Yii::$app->db;
        $db->createCommand()->update('faculty_submissions', [
            'status' => 'draft',
            'draft_version' => 1,
        ], ['submission_id' => $draft['submission_id']])->execute();
        $db->createCommand()->update('submission_new_resources', [
            'submission_id' => $holder['submission_id'],
        ], ['id' => $draft['id']])->execute();
        $draft['owner_id'] = $db->createCommand(
            'SELECT shibboleth_user_id FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $draft['submission_id']]
        )->queryScalar();
        return $draft;
    }

    private function assertSourceShareLockPause(array $frame)
    {
        Assert::assertSame('source_resource_share_lock', $frame['context']['pause_point']);
        Assert::assertSame(
            1,
            preg_match('/FROM `?resources`? WHERE `?resource_id`? = .*LOCK IN SHARE MODE/i',
                $frame['context']['sql'])
        );
    }

    private function finishWorkers(array $labels)
    {
        $frames = [];
        while (count($frames) < count($labels)) {
            $active = array_values(array_diff($labels, array_keys($frames)));
            list($label, $frame) = $this->supervisor->nextAny($active);
            if ($frame['phase'] !== 'result') {
                $this->supervisor->release($label, $frame['phase'], $frame['attempt']);
            } else {
                Assert::assertTrue($frame['ok'], json_encode($frame));
                $frames[$label] = $frame;
            }
        }
        foreach ($labels as $label) {
            $frames[$label] = $this->supervisor->finish($label, $frames[$label]);
        }
        return $frames;
    }

    private function assertInsertedReuse(array $result, $sourceId, $expectedStatus)
    {
        Assert::assertSame($expectedStatus, $result['status'], json_encode($result));
        Assert::assertNotEmpty($result['submission_id']);
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM submission_new_resources WHERE submission_id = :submission '
            . 'AND source_resource_id = :source',
            [':submission' => $result['submission_id'], ':source' => (string)$sourceId]
        )->queryScalar());
    }

    private function assertPause(array $frame, $pausePoint, $sqlPattern)
    {
        Assert::assertSame($pausePoint, $frame['context']['pause_point'] ?? null);
        Assert::assertSame(1, preg_match($sqlPattern, $frame['context']['sql'] ?? ''));
    }

    private function queriesMatching(array $queries, $pattern)
    {
        return array_values(array_filter($queries, function ($query) use ($pattern) {
            return preg_match($pattern, $query) === 1;
        }));
    }

    private function queryIndexes(array $queries, $pattern)
    {
        $indexes = [];
        foreach ($queries as $index => $query) {
            if (preg_match($pattern, $query)) {
                $indexes[] = $index;
            }
        }
        return $indexes;
    }

    private function awaitWriterLockWait($label, $statementPattern)
    {
        $deadline = microtime(true) + 8.0;
        while (microtime(true) <= $deadline) {
            $thread = \Yii::$app->db->createCommand(
                'SELECT trx_state, trx_query FROM information_schema.INNODB_TRX '
                . 'WHERE trx_mysql_thread_id = :id',
                [':id' => $this->connections[$label]]
            )->queryOne();
            if ($thread && $thread['trx_state'] === 'LOCK WAIT'
                && preg_match($statementPattern, (string)$thread['trx_query'])
            ) {
                return;
            }
            $this->supervisor->assertSilent($label, 0.05);
        }
        Assert::fail($label . ' did not wait on the expected row insert: ' . json_encode($thread));
    }

    private function newOwnerId($suffix)
    {
        $ownerId = 'test-api116b3c3e-' . $suffix . '-' . substr(md5(uniqid('', true)), 0, 8);
        $this->ownerIds[] = $ownerId;
        return $ownerId;
    }

}
