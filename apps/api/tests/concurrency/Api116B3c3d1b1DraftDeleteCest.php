<?php

require_once __DIR__ . '/../_support/concurrency/Api116B1ConcurrencyCase.php';

use PHPUnit\Framework\Assert;

/** Exercises draft-delete lock waits, moved offerings, and authorization after a wait. */
class Api116B3c3d1b1DraftDeleteCest extends Api116B1ConcurrencyCase
{
    private $proxyPermissionIds = [];

    public function _after(ConcurrencyTester $I)
    {
        if ($this->supervisor !== null) {
            $this->supervisor->stopAll();
        }
        foreach ($this->proxyPermissionIds as $id) {
            \Yii::$app->db->createCommand()->delete('faculty_proxy_course_permissions', [
                'permission_id' => $id,
            ])->execute();
            \Yii::$app->db->createCommand()->delete('faculty_proxy_permissions', [
                'permission_id' => $id,
            ])->execute();
        }
        parent::_after($I);
    }

    public function draftDeleteWaitsForSourceSweepBeforeDeletingChildren(ConcurrencyTester $I)
    {
        $item = $this->draft('source-sweep', 'legacy_reuse');
        $source = $this->electronic('source-sweep');
        \Yii::$app->db->createCommand()->update('submission_reuse_resources', [
            'source_resource_id' => (string)$source['resource_id'],
        ], ['id' => $item['id']])->execute();
        Assert::assertSame(0, $this->count('submission_publication_state', $item['submission_id']));

        $this->startOperation('sweep', 'draft_delete_sweep', [
            'resource_id' => $source['resource_id'],
            'external_note' => 'Synthetic source edit while draft deletion waits',
        ]);
        $sweepPause = $this->supervisor->awaitPhase('sweep', 'locked', 1);
        $this->api116B1AssertPause($sweepPause, 'source_sweep', '/ORDER BY s\.submission_id, item\.id FOR UPDATE/i');
        $this->assertContended($this->lockProbe('submission', $item['submission_id']));
        $this->assertContended($this->lockProbe('reuse_item', $item['id']));

        $deletePause = $this->pauseAt('delete', 'draft_delete_run', [
            'uuid' => $item['uuid'],
            'actor' => $item['actor'],
            'pause_offering' => true,
        ], 'locked');
        $this->api116B1AssertPause($deletePause, 'offering_lock', '/FROM\s+`?course_offerings`?.*FOR UPDATE/i');
        $this->releaseIntoWait(
            'delete',
            'locked',
            function () {
                return $this->lockProbe('offering', $this->offering);
            },
            '/FROM\s+`?course_offerings`?\s+WHERE\s+`?offering_id`?\s+IN\s*\(.*FOR UPDATE/i'
        );

        $this->supervisor->release('sweep', 'locked', 1);
        $sweep = $this->supervisor->complete('sweep');
        $deleted = $this->supervisor->complete('delete');
        $this->api116B1AssertOutsideTransactions($sweep, $deleted);
        Assert::assertSame(204, $deleted['result']['status']);
        $this->assertDeleted($item);
    }

    public function draftDeleteRetriesAndLocksEachExactOfferingBeforeTheSubmission(ConcurrencyTester $I)
    {
        $item = $this->draft('offering-move');
        $this->startOperation('delete', 'draft_delete_run', [
            'uuid' => $item['uuid'],
            'actor' => $item['actor'],
            'pause_discovery' => true,
            'pause_offering' => true,
        ]);
        $discovery = $this->supervisor->awaitPhase('delete', 'discovered', 1);
        $this->api116B1AssertPause($discovery, 'submission_discovery', '/FROM\s+`?faculty_submissions`?.*submission_uuid/i');

        $this->startOperation('move', 'draft_delete_move', [
            'submission_id' => $item['submission_id'],
            'old_offering_id' => $this->offering,
            'new_offering_id' => $this->otherOffering,
        ]);
        $movePause = $this->supervisor->awaitPhase('move', 'locked', 1);
        $this->api116B1AssertPause($movePause, 'offering_changed');
        $this->supervisor->release('delete', 'discovered', 1);
        $offeringPause = $this->supervisor->awaitPhase('delete', 'locked', 1);
        $this->api116B1AssertPause($offeringPause, 'offering_lock', '/FROM\s+`?course_offerings`?.*FOR UPDATE/i');
        $this->releaseIntoWait(
            'delete',
            'locked',
            function () {
                return $this->lockProbe('offering', $this->offering);
            },
            '/FROM\s+`?course_offerings`?\s+WHERE\s+`?offering_id`?\s+IN\s*\(.*FOR UPDATE/i'
        );

        $this->supervisor->release('move', 'locked', 1);
        $moved = $this->supervisor->complete('move');
        $deleted = $this->supervisor->complete('delete');
        $this->api116B1AssertOutsideTransactions($moved);
        Assert::assertSame((int)$this->otherOffering, $moved['result']['offering_id']);
        $this->api116B1AssertOutsideTransactions($deleted);
        Assert::assertSame(204, $deleted['result']['status']);
        $attempts = $this->attemptsFromDiscovery($deleted['queries']);
        Assert::assertCount(2, $attempts);
        foreach ($attempts as $index => $queries) {
            $offeringLock = (string)$this->firstLockingStatement($queries);
            Assert::assertSame(1, preg_match(
                '/FROM\s+`?course_offerings`?\s+WHERE\s+`?offering_id`?\s+IN\s*\(([^)]*)\).*FOR UPDATE/i',
                $offeringLock,
                $matches
            ));
            preg_match_all('/\d+/', $matches[1], $ids);
            $expectedOffering = $index === 0 ? $this->offering : $this->otherOffering;
            Assert::assertSame([(int)$expectedOffering], array_map('intval', $ids[0]));

            $offeringIndex = array_search($offeringLock, $queries, true);
            $submissionLocks = $this->api116B1QueriesMatching(
                $queries,
                '/SELECT\s+\*\s+FROM\s+`?faculty_submissions`?\s+WHERE\s+`?submission_id`?\s*=.*FOR UPDATE/i'
            );
            Assert::assertCount(1, $submissionLocks);
            $submissionIndex = array_search($submissionLocks[0], $queries, true);
            Assert::assertGreaterThan($offeringIndex, $submissionIndex);
        }
        $this->assertDeleted($item);
    }

    public function draftDeleteUsesTheLockedStatusAfterWaitingOnAnUnlinkedSubmission(ConcurrencyTester $I)
    {
        $item = $this->draft('promoted-during-delete');
        $db = \Yii::$app->db;
        $db->createCommand()->update('faculty_submissions', [
            'offering_id' => null,
        ], ['submission_id' => $item['submission_id']])->execute();
        $transaction = $db->beginTransaction();
        try {
            $db->createCommand(
                'SELECT submission_id FROM faculty_submissions WHERE submission_id = :id FOR UPDATE',
                [':id' => $item['submission_id']]
            )->queryOne();
            $pause = $this->pauseAt('delete', 'draft_delete_run', [
                'uuid' => $item['uuid'],
                'actor' => $item['actor'],
                'pause_submission' => true,
            ], 'locked');
            $this->api116B1AssertPause($pause, 'submission_lock', '/SELECT\s+\*\s+FROM\s+`?faculty_submissions`?/i');
            $this->releaseIntoWait(
                'delete',
                'locked',
                function () use ($item) {
                    return $this->lockProbe('submission', $item['submission_id']);
                },
                '/SELECT\s+\*\s+FROM\s+`?faculty_submissions`?\s+WHERE\s+`?submission_id`?\s*=.*FOR UPDATE/i'
            );
            $db->createCommand()->update('faculty_submissions', [
                'status' => 'submitted',
            ], ['submission_id' => $item['submission_id']])->execute();
            $transaction->commit();
        } finally {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
        }

        $deleted = $this->supervisor->complete('delete');
        $this->api116B1AssertOutsideTransactions($deleted);
        Assert::assertSame(409, $deleted['result']['status']);
        Assert::assertSame('not_a_draft', $deleted['result']['body']['error_code']);
        Assert::assertSame([], $this->api116B1QueriesMatching(
            $deleted['queries'],
            '/FROM\s+`?course_offerings`?\s+.*FOR UPDATE/i'
        ));
        $this->assertDraftPresent($item);
        Assert::assertSame('submitted', (string)$db->createCommand(
            'SELECT status FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $item['submission_id']]
        )->queryScalar());
    }

    public function secondConcurrentDeleteSeesTheCommittedRemovalAsNotFound(ConcurrencyTester $I)
    {
        $item = $this->draft('double-delete');
        $firstPause = $this->pauseAt('first-delete', 'draft_delete_run', [
            'uuid' => $item['uuid'],
            'actor' => $item['actor'],
            'pause_parent_delete' => true,
        ], 'locked');
        $this->api116B1AssertPause($firstPause, 'parent_delete', '/DELETE\s+FROM\s+`?faculty_submissions`?/i');
        $secondPause = $this->pauseAt('second-delete', 'draft_delete_run', [
            'uuid' => $item['uuid'],
            'actor' => $item['actor'],
            'pause_offering' => true,
        ], 'locked');
        $this->api116B1AssertPause($secondPause, 'offering_lock', '/FROM\s+`?course_offerings`?.*FOR UPDATE/i');
        $this->releaseIntoWait(
            'second-delete',
            'locked',
            function () {
                return $this->lockProbe('offering', $this->offering);
            },
            '/FROM\s+`?course_offerings`?\s+WHERE\s+`?offering_id`?\s+IN\s*\(.*FOR UPDATE/i'
        );

        $this->supervisor->release('first-delete', 'locked', 1);
        $first = $this->supervisor->complete('first-delete');
        $second = $this->supervisor->complete('second-delete');
        Assert::assertSame(204, $first['result']['status']);
        Assert::assertSame(404, $second['result']['status']);
        Assert::assertSame('Submission not found', $second['result']['body']['message']);
        $this->api116B1AssertOutsideTransactions($first, $second);
        $this->assertDeleted($item);
    }

    /**
     * @example {"case":"promote","permission_type":"view_only","change":"promote","expected":204,"specific":false}
     * @example {"case":"revoke","permission_type":"full_access","change":"revoke","expected":403,"specific":false}
     * @example {"case":"scope-revoke","permission_type":"specific_courses","change":"remove_scope","expected":403,"specific":true}
     */
    public function proxyAuthorizationUsesCurrentGrantAndCourseScopeAfterTheWait(
        ConcurrencyTester $I,
        \Codeception\Example $example
    ) {
        $item = $this->draft('proxy-' . $example['case']);
        $proxyId = 'test-api116b3c3d1b1-' . $example['case'] . '-' . substr(md5(uniqid('', true)), 0, 8);
        $db = \Yii::$app->db;
        $db->createCommand()->insert('faculty_proxy_permissions', [
            'faculty_shibboleth_id' => $item['owner_id'],
            'proxy_shibboleth_id' => $proxyId,
            'permission_type' => $example['permission_type'],
            'status' => 'active',
        ])->execute();
        $permissionId = (int)$db->getLastInsertID();
        $this->proxyPermissionIds[] = $permissionId;
        $scopeId = null;
        if ($example['specific']) {
            $db->createCommand()->insert('faculty_proxy_course_permissions', [
                'permission_id' => $permissionId,
                'folio_course_listing_id' => $item['folio_course_listing_id'],
            ])->execute();
            $scopeId = (int)$db->getLastInsertID();
        }

        $actor = ['user_id' => $proxyId, 'role' => 'faculty'];
        $this->startOperation('delete', 'draft_delete_run', [
            'uuid' => $item['uuid'],
            'actor' => $actor,
            'pause_discovery' => true,
            'pause_submission' => true,
        ]);
        $discovery = $this->supervisor->awaitPhase('delete', 'discovered', 1);
        $this->api116B1AssertPause($discovery, 'submission_discovery', '/FROM\s+`?faculty_submissions`?.*submission_uuid/i');
        $this->startOperation('authorization-change', 'draft_delete_authorization', [
            'submission_id' => $item['submission_id'],
            'permission_id' => $permissionId,
            'course_permission_id' => $scopeId,
            'change' => $example['change'],
        ]);
        $authorizationPause = $this->supervisor->awaitPhase('authorization-change', 'locked', 1);
        $this->api116B1AssertPause($authorizationPause, 'authorization_changed');
        $this->supervisor->release('delete', 'discovered', 1);
        $submissionPause = $this->supervisor->awaitPhase('delete', 'locked', 1);
        $this->api116B1AssertPause($submissionPause, 'submission_lock', '/SELECT\s+\*\s+FROM\s+`?faculty_submissions`?/i');
        $this->releaseIntoWait(
            'delete',
            'locked',
            function () use ($item) {
                return $this->lockProbe('submission', $item['submission_id']);
            },
            '/SELECT\s+\*\s+FROM\s+`?faculty_submissions`?\s+WHERE\s+`?submission_id`?\s*=.*FOR UPDATE/i'
        );

        $this->supervisor->release('authorization-change', 'locked', 1);
        $changed = $this->supervisor->complete('authorization-change');
        $deleted = $this->supervisor->complete('delete');
        $this->api116B1AssertOutsideTransactions($changed, $deleted);
        Assert::assertSame((int)$example['expected'], $deleted['result']['status']);
        Assert::assertNotEmpty($this->api116B1QueriesMatching(
            $deleted['queries'],
            '/FROM\s+`?faculty_proxy_permissions`?\s+WHERE .*FOR UPDATE/i'
        ));
        if ($example['specific']) {
            Assert::assertNotEmpty($this->api116B1QueriesMatching(
                $deleted['queries'],
                '/FROM\s+`?faculty_proxy_course_permissions`?\s+WHERE .*FOR UPDATE/i'
            ));
        }
        if ((int)$example['expected'] === 204) {
            $this->assertDeleted($item);
        } else {
            $this->assertDraftPresent($item);
        }
    }

    private function draft($suffix, $representation = 'new')
    {
        $item = $this->item($suffix, $this->offering, $representation);
        $db = \Yii::$app->db;
        $ownerId = $db->createCommand(
            'SELECT shibboleth_user_id FROM faculty_submissions WHERE submission_id = :id',
            [':id' => $item['submission_id']]
        )->queryScalar();
        $folioCourseId = $db->createCommand(
            'SELECT folio_course_id FROM course_offerings WHERE offering_id = :id',
            [':id' => $this->offering]
        )->queryScalar();
        $db->createCommand()->update('faculty_submissions', [
            'status' => 'draft',
            'folio_course_listing_id' => $folioCourseId,
        ], ['submission_id' => $item['submission_id']])->execute();
        $item['owner_id'] = $ownerId;
        $item['folio_course_listing_id'] = $folioCourseId;
        $item['actor'] = ['user_id' => $ownerId, 'role' => 'faculty'];
        return $item;
    }

    private function assertDeleted(array $item)
    {
        Assert::assertSame(0, $this->count('faculty_submissions', $item['submission_id']));
        Assert::assertSame(0, $this->count('submission_new_resources', $item['submission_id']));
        Assert::assertSame(0, $this->count('submission_reuse_resources', $item['submission_id']));
        Assert::assertSame(0, $this->count('submission_publication_state', $item['submission_id']));
    }

    private function assertDraftPresent(array $item)
    {
        Assert::assertSame(1, $this->count('faculty_submissions', $item['submission_id']));
        Assert::assertSame(1, $this->count(
            $item['kind'] === 'new' ? 'submission_new_resources' : 'submission_reuse_resources',
            $item['submission_id']
        ));
    }

    private function count($table, $submissionId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE submission_id = :id',
            [':id' => $submissionId]
        )->queryScalar();
    }

    /** The delete worker reports no attempt_started; each attempt begins with its submission_uuid discovery. */
    private function attemptsFromDiscovery(array $queries)
    {
        $attempts = [];
        foreach ($queries as $sql) {
            if (preg_match('/FROM\s+`?faculty_submissions`?\s+WHERE\s+`?submission_uuid`?\s*=/i', $sql)) {
                $attempts[] = [];
            }
            if ($attempts) {
                $attempts[count($attempts) - 1][] = $sql;
            }
        }
        return $attempts;
    }
}
