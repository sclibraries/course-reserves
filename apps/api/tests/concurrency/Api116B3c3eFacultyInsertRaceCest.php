<?php

require_once __DIR__ . '/../_support/concurrency/Api116B1ConcurrencyCase.php';

use PHPUnit\Framework\Assert;

/** Pins faculty item inserts against source invalidation and its reverse lock order. */
class Api116B3c3eFacultyInsertRaceCest extends Api116B1ConcurrencyCase
{
    public function _after(ConcurrencyTester $I)
    {
        $this->supervisor->stopAll();
        parent::_after($I);
    }

    /**
     * @example {"writer":"create","status":201}
     * @example {"writer":"update","status":200}
     */
    public function testPausedSourceSweepCurrentlySerializesDraftInsert(
        ConcurrencyTester $I,
        \Codeception\Example $example
    )
    {
        $this->assertSourceSweepRace($example['writer'], (int)$example['status']);
    }

    public function testPausedSourceSweepCurrentlySerializesSubmitComplete(ConcurrencyTester $I)
    {
        $this->assertSourceSweepRace('submit', 200);
    }

    /**
     * @example {"writer":"create","status":500}
     * @example {"writer":"update","status":500}
     */
    public function testReverseResourceEditLockOrderCurrentlyReturns500(
        ConcurrencyTester $I,
        \Codeception\Example $example
    )
    {
        $this->assertReverseResourceEditRace($example['writer'], (int)$example['status']);
    }

    public function testReverseResourceEditLockOrderSubmitCompleteCurrentlyReturns400(ConcurrencyTester $I)
    {
        $this->assertReverseResourceEditRace('submit', 400);
    }

    private function assertSourceSweepRace($writer, $expectedStatus)
    {
        $source = $this->sourceWithReusedItem('sweep-' . $writer);
        $writerRequest = $this->writerRequest($writer, $source['resource_id'], 'sweep-' . $writer);
        $this->startOperation('sweep', 'draft_delete_sweep', [
            'resource_id' => $source['resource_id'],
            'external_note' => 'Synthetic source edit during faculty item insert',
        ]);
        $sweepPause = $this->supervisor->awaitPhase('sweep', 'locked', 1);
        $this->assertPause($sweepPause, 'source_sweep', '/submission_reuse_resources item .*FOR UPDATE/i');

        $this->startOperation('writer', $writerRequest['operation'], $writerRequest['payload']);
        $sourceLockPause = $this->supervisor->awaitPhase('writer', 'locked', 1);
        Assert::assertSame('source_resource_share_lock', $sourceLockPause['context']['pause_point']);
        Assert::assertSame(
            1,
            preg_match('/FROM `?resources`? WHERE `?resource_id`? = .*LOCK IN SHARE MODE/i',
                $sourceLockPause['context']['sql'])
        );
        $this->supervisor->release('writer', 'locked', 1);
        $this->awaitWorkerLockWait('writer');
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
        Assert::assertCount(1, $this->queriesMatching(
            $frames['writer']['queries'],
            '/^INSERT INTO `?submission_new_resources`?/i'
        ));
        Assert::assertCount(1, $this->queriesMatching(
            $frames['writer']['queries'],
            '/FROM `?resources`? WHERE `?resource_id`? = .*LOCK IN SHARE MODE/i'
        ));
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
        Assert::assertSame('source_resource_share_lock', $sourceLockPause['context']['pause_point']);
        Assert::assertSame(
            1,
            preg_match('/FROM `?resources`? WHERE `?resource_id`? = .*LOCK IN SHARE MODE/i',
                $sourceLockPause['context']['sql'])
        );
        $this->supervisor->release('writer', 'locked', 1);
        $this->awaitWorkerLockWait('writer');
        $this->supervisor->release('edit', 'locked', 1);

        $frames = $this->finishWorkers(['edit', 'writer']);
        $edit = $frames['edit']['result'];
        $writerResult = $frames['writer']['result'];
        Assert::assertSame(200, $edit['status'], json_encode($edit));
        Assert::assertSame(1, $edit['resource_attempts'], 'Resource edit replayed.');
        Assert::assertSame([0, 0], [$edit['level_before'], $edit['level_after']]);
        Assert::assertSame($expectedStatus, $writerResult['status'], json_encode($writerResult));
        Assert::assertSame([0, 0], [$writerResult['level_before'], $writerResult['level_after']]);
        Assert::assertCount(1, $this->queriesMatching(
            $frames['writer']['queries'],
            '/FROM `?resources`? WHERE `?resource_id`? = .*LOCK IN SHARE MODE/i'
        ));
        Assert::assertCount(0, $this->queriesMatching(
            $frames['writer']['queries'],
            '/^INSERT INTO `?submission_new_resources`?/i'
        ));
        $this->assertWriterDeadlock($writerResult, $expectedStatus);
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
        $actor = ['user_id' => 'test-api116b3c3e-' . $suffix, 'role' => 'staff'];
        $data = [
            'courseInfo' => [
                'courseCode' => 'TST 116B3E ' . strtoupper(substr(md5($suffix), 0, 6)),
                'courseTitle' => 'Synthetic API-116B3c3e ' . $suffix,
                'section' => '01',
                'term' => 'Fall 2027',
                'instructors' => 'Synthetic Faculty',
            ],
            'resources' => [[
                'resource_data' => ['title' => 'Synthetic reused source item', 'materialType' => 'book'],
                'is_reuse' => true,
                'source_resource_id' => (string)$sourceId,
                'display_order' => 0,
            ]],
        ];
        if ($writer === 'update') {
            $draft = $this->emptyDraft($suffix);
            $actor = ['user_id' => $draft['owner_id'], 'role' => 'faculty'];
            $data['draft_version'] = 1;
            return [
                'operation' => 'faculty_submission_update',
                'payload' => ['actor' => $actor, 'data' => $data, 'submission_id' => $draft['submission_id']],
            ];
        }
        return [
            'operation' => 'faculty_submission_' . ($writer === 'submit' ? 'submit' : 'create'),
            'payload' => ['actor' => $actor, 'data' => $data],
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

    private function awaitWorkerLockWait($label)
    {
        $deadline = microtime(true) + 8.0;
        while (microtime(true) < $deadline) {
            $transaction = \Yii::$app->db->createCommand(
                'SELECT trx_state, trx_query FROM information_schema.INNODB_TRX '
                . 'WHERE trx_mysql_thread_id = :id',
                [':id' => $this->connections[$label]]
            )->queryOne();
            if (!$transaction) {
                return;
            }
            if ($transaction['trx_state'] === 'LOCK WAIT') {
                Assert::assertSame(1, preg_match(
                    '/FROM `?resources`? WHERE `?resource_id`? = .*LOCK IN SHARE MODE/i',
                    (string)$transaction['trx_query']
                ));
                return;
            }
            usleep(10000);
        }
        Assert::fail($label . ' did not reach an InnoDB lock wait.');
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
        if ($expectedStatus >= 400) {
            $this->assertWriterDeadlock($result, $expectedStatus);
            return;
        }
        Assert::assertNotEmpty($result['submission_id']);
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM submission_new_resources WHERE submission_id = :submission '
            . 'AND source_resource_id = :source',
            [':submission' => $result['submission_id'], ':source' => (string)$sourceId]
        )->queryScalar());
    }

    private function assertWriterDeadlock(array $result, $status)
    {
        Assert::assertSame($status, $result['status'], json_encode($result));
        if ($status === 500) {
            Assert::assertSame(1213, $result['mysql_code'], json_encode($result));
        } else {
            Assert::assertSame(400, $status);
            Assert::assertSame(1, preg_match('/1213|Deadlock/i', $result['error']));
        }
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
}
