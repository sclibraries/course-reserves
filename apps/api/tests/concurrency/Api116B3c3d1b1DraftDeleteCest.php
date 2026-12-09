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
        $item = $this->draft('source-sweep', 'reuse');
        $source = $this->electronic('source-sweep');
        \Yii::$app->db->createCommand()->update('submission_reuse_resources', [
            'source_resource_id' => (string)$source['resource_id'],
        ], ['id' => $item['id']])->execute();
        Assert::assertSame(0, $this->count('submission_publication_state', $item['submission_id']));

        $this->startOperation('sweep', 'draft_delete_sweep', [
            'resource_id' => $source['resource_id'],
            'external_note' => 'Synthetic source edit while draft deletion waits',
        ]);
        $this->supervisor->awaitPhase('sweep', 'sweep_locked', 1);
        $this->assertContended($this->lockProbe('submission', $item['submission_id']));
        $this->assertContended($this->lockProbe('reuse_item', $item['id']));

        $this->pauseAt('delete', 'draft_delete_run', [
            'uuid' => $item['uuid'],
            'actor' => $item['actor'],
            'pause_submission' => true,
        ], 'submission_lock');
        $this->releaseIntoWait(
            'delete',
            'submission_lock',
            function () use ($item) {
                return $this->lockProbe('submission', $item['submission_id']);
            },
            '/SELECT \* FROM faculty_submissions WHERE submission_id = .*FOR UPDATE/i'
        );

        $sweep = $this->supervisor->complete('sweep');
        $deleted = $this->supervisor->complete('delete');
        Assert::assertSame(0, $sweep['result']['level_before']);
        Assert::assertSame(0, $sweep['result']['level_after']);
        Assert::assertSame(0, $deleted['result']['level_before']);
        Assert::assertSame(0, $deleted['result']['level_after']);
        Assert::assertSame(204, $deleted['result']['status']);
        $this->assertDeleted($item);
    }

    public function draftDeleteRetriesWhenOfferingChangesDuringItsLockWait(ConcurrencyTester $I)
    {
        $item = $this->draft('offering-move');
        $this->startOperation('delete', 'draft_delete_run', [
            'uuid' => $item['uuid'],
            'actor' => $item['actor'],
            'pause_discovery' => true,
            'pause_offering' => true,
        ]);
        $this->supervisor->awaitPhase('delete', 'discovered', 1);

        $this->startOperation('move', 'draft_delete_move', [
            'submission_id' => $item['submission_id'],
            'old_offering_id' => $this->offering,
            'new_offering_id' => $this->otherOffering,
        ]);
        $this->supervisor->awaitPhase('move', 'offering_changed', 1);
        $this->supervisor->release('delete', 'discovered', 1);
        $this->supervisor->awaitPhase('delete', 'offering_lock', 1);
        $this->releaseIntoWait(
            'delete',
            'offering_lock',
            function () {
                return $this->lockProbe('offering', $this->offering);
            },
            '/FROM `?course_offerings`? WHERE `?offering_id`? IN \(.*FOR UPDATE/i'
        );

        $this->supervisor->release('move', 'offering_changed', 1);
        $moved = $this->supervisor->complete('move');
        $deleted = $this->supervisor->complete('delete');
        Assert::assertSame(0, $moved['result']['level_before']);
        Assert::assertSame(0, $moved['result']['level_after']);
        Assert::assertSame((int)$this->otherOffering, $moved['result']['offering_id']);
        Assert::assertSame(0, $deleted['result']['level_before']);
        Assert::assertSame(0, $deleted['result']['level_after']);
        Assert::assertSame(204, $deleted['result']['status']);
        $offeringLocks = $this->queriesMatching(
            $deleted['queries'],
            '/FROM `?course_offerings`? WHERE `?offering_id`? IN \(/i'
        );
        Assert::assertCount(2, $offeringLocks);
        Assert::assertContains((string)$this->offering, $offeringLocks[0]);
        Assert::assertContains((string)$this->otherOffering, $offeringLocks[1]);
        Assert::assertCount(2, $this->queriesMatching(
            $deleted['queries'],
            '/SELECT \* FROM faculty_submissions WHERE submission_id = .*FOR UPDATE/i'
        ));
        $this->assertDeleted($item);
    }

    public function secondConcurrentDeleteSeesTheCommittedRemovalAsNotFound(ConcurrencyTester $I)
    {
        $item = $this->draft('double-delete');
        $this->pauseAt('first-delete', 'draft_delete_run', [
            'uuid' => $item['uuid'],
            'actor' => $item['actor'],
            'pause_parent_delete' => true,
        ], 'parent_delete');
        $this->pauseAt('second-delete', 'draft_delete_run', [
            'uuid' => $item['uuid'],
            'actor' => $item['actor'],
            'pause_offering' => true,
        ], 'offering_lock');
        $this->releaseIntoWait(
            'second-delete',
            'offering_lock',
            function () {
                return $this->lockProbe('offering', $this->offering);
            },
            '/FROM `?course_offerings`? WHERE `?offering_id`? IN \(.*FOR UPDATE/i'
        );

        $this->supervisor->release('first-delete', 'parent_delete', 1);
        $first = $this->supervisor->complete('first-delete');
        $second = $this->supervisor->complete('second-delete');
        Assert::assertSame(204, $first['result']['status']);
        Assert::assertSame(404, $second['result']['status']);
        Assert::assertSame('Submission not found', $second['result']['body']['message']);
        Assert::assertSame(0, $first['result']['level_before']);
        Assert::assertSame(0, $first['result']['level_after']);
        Assert::assertSame(0, $second['result']['level_before']);
        Assert::assertSame(0, $second['result']['level_after']);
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
        $this->supervisor->awaitPhase('delete', 'discovered', 1);
        $this->startOperation('authorization-change', 'draft_delete_authorization', [
            'submission_id' => $item['submission_id'],
            'permission_id' => $permissionId,
            'course_permission_id' => $scopeId,
            'change' => $example['change'],
        ]);
        $this->supervisor->awaitPhase('authorization-change', 'authorization_changed', 1);
        $this->supervisor->release('delete', 'discovered', 1);
        $this->supervisor->awaitPhase('delete', 'submission_lock', 1);
        $this->releaseIntoWait(
            'delete',
            'submission_lock',
            function () use ($item) {
                return $this->lockProbe('submission', $item['submission_id']);
            },
            '/SELECT \* FROM faculty_submissions WHERE submission_id = .*FOR UPDATE/i'
        );

        $this->supervisor->release('authorization-change', 'authorization_changed', 1);
        $changed = $this->supervisor->complete('authorization-change');
        $deleted = $this->supervisor->complete('delete');
        Assert::assertSame(0, $changed['result']['level_before']);
        Assert::assertSame(0, $changed['result']['level_after']);
        Assert::assertSame(0, $deleted['result']['level_before']);
        Assert::assertSame(0, $deleted['result']['level_after']);
        Assert::assertSame((int)$example['expected'], $deleted['result']['status']);
        Assert::assertNotEmpty($this->queriesMatching(
            $deleted['queries'],
            '/FROM faculty_proxy_permissions WHERE .*FOR UPDATE/i'
        ));
        if ($example['specific']) {
            Assert::assertNotEmpty($this->queriesMatching(
                $deleted['queries'],
                '/FROM faculty_proxy_course_permissions WHERE .*FOR UPDATE/i'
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

    private function queriesMatching(array $queries, $pattern)
    {
        return array_values(array_filter($queries, function ($query) use ($pattern) {
            return preg_match($pattern, $query) === 1;
        }));
    }
}
