<?php

use app\services\PublicationDestinationLock;
use app\services\PublicationDestinationLookup;
use app\services\Transactional;
use PHPUnit\Framework\Assert;

trait Api116ADestinationRefreshCases
{
    public function refreshWritesOnlyChangedCurrentAttachmentSnapshots(FunctionalTester $I)
    {
        $changed = $this->attachedDestination('refresh-changed', $this->owner);
        $unchanged = $this->attachedDestination('refresh-unchanged', $this->attached);
        $retired = $this->attachedDestination('refresh-retired', $this->otherItem);
        \Yii::$app->db->createCommand()->update('publication_destinations', [
            'retired_at' => '2026-11-30 12:00:00',
        ], ['id' => $retired['id']])->execute();
        $retiredAttachment = $this->attachmentRows($this->otherItem)[0];
        \Yii::$app->db->createCommand()->update('publication_attachments', [
            'attached_snapshot_json' => '{"name":"Synthetic retired stale snapshot"}',
        ], ['id' => $retiredAttachment['id']])->execute();
        $nulledItem = $this->fixtures->createItem('refresh-nulled-item', $this->offering);
        $nulled = $this->attachedDestination('refresh-nulled', $nulledItem);
        $detachedItem = $this->fixtures->createItem('refresh-detached-item', $this->offering);
        $detached = $this->attachedDestination('refresh-detached', $detachedItem);
        $caseItem = $this->fixtures->createItem('refresh-case-item', $this->offering);
        $casePointer = $this->fixtures->createElectronicDestination($this->offering, 'refresh-case');
        \Yii::$app->db->createCommand()->update('resources', [
            'name' => 'Synthetic case before',
        ], ['resource_id' => $casePointer['resource_id']])->execute();
        $caseOnlyId = $this->insertDestination($casePointer);
        $this->success(Transactional::run(function () use ($caseItem, $caseOnlyId) {
            return $this->registry()->attach(Api116AFixture::itemKey($caseItem), $caseOnlyId);
        }));
        $physical = $this->fixtures->createPhysicalDestination(
            $this->offering,
            'refresh-lookup',
            '99999999-9999-4999-8999-999999991166'
        );
        $physicalDestinationId = $this->insertDestination($physical);
        $lookups = Transactional::run(function () use ($changed, $physical, $retired) {
            (new PublicationDestinationLock())->lock(['offering_ids' => [$this->offering]]);
            $lookup = new PublicationDestinationLookup();
            return [
                $lookup->forResource($changed['pointer']['resource_id']),
                $lookup->forCourseResources([$changed['pointer']['course_resource_id']]),
                $lookup->forPhysicalReferences([$physical['physical_reference_id']]),
                $lookup->forCourseResources([$retired['pointer']['course_resource_id']]),
            ];
        });
        Assert::assertSame([[$changed['id']], [$changed['id']], [$physicalDestinationId], []], $lookups);

        $this->insertPublicationState($this->owner);
        $ownerBefore = $this->fixtures->itemRow($this->owner);
        $stateBefore = $this->stateRow($this->owner);
        $changedBefore = $this->attachmentRows($this->owner)[0];
        $destinationBefore = $this->destinationRow($changed['id']);
        \Yii::$app->db->createCommand()->update('publication_attachments', [
            'attached_snapshot_json' => '{"name":"Synthetic old snapshot"}',
            'updated_at' => '2020-01-01 00:00:00',
        ], ['id' => $changedBefore['id']])->execute();
        $unchangedRow = $this->attachmentRows($this->attached)[0];
        \Yii::$app->db->createCommand()->update('publication_attachments', [
            'updated_at' => '2020-01-01 00:00:00',
        ], ['id' => $unchangedRow['id']])->execute();
        $unchangedBefore = $this->attachmentRows($this->attached)[0];
        $retiredBefore = $this->attachmentRows($this->otherItem)[0];

        \Yii::$app->db->createCommand()->delete('course_resources', [
            'course_resource_id' => $nulled['pointer']['course_resource_id'],
        ])->execute();
        $nulledBefore = $this->attachmentRows($nulledItem)[0];
        $this->success(Transactional::run(function () use ($detachedItem) {
            return $this->registry()->detach(Api116AFixture::itemKey($detachedItem));
        }));
        $detachedAttachment = $this->attachmentRows($detachedItem)[0];
        \Yii::$app->db->createCommand()->update('publication_attachments', [
            'attached_snapshot_json' => '{"name":"Synthetic detached stale snapshot"}',
        ], ['id' => $detachedAttachment['id']])->execute();
        $detachedBefore = $this->attachmentRows($detachedItem)[0];
        $caseBefore = $this->attachmentRows($caseItem)[0];
        \Yii::$app->db->createCommand()->update('resources', [
            'name' => 'Synthetic Case before',
        ], ['resource_id' => $casePointer['resource_id']])->execute();
        $caseOldJson = $caseBefore['attached_snapshot_json'];

        $ids = [$changed['id'], $unchanged['id'], $retired['id'], $nulled['id'], $detached['id'], $caseOnlyId];
        $updated = Transactional::run(function () use ($ids) {
            return $this->registry()->refresh($ids);
        });
        Assert::assertSame(2, $updated);
        $changedAfter = $this->attachmentRows($this->owner)[0];
        Assert::assertSame($this->snapshotJsonFor($changed['pointer']), $changedAfter['attached_snapshot_json']);
        Assert::assertNotSame('2020-01-01 00:00:00', $changedAfter['updated_at']);
        Assert::assertSame($destinationBefore, $this->destinationRow($changed['id']));
        Assert::assertSame($ownerBefore, $this->fixtures->itemRow($this->owner));
        Assert::assertSame($stateBefore, $this->stateRow($this->owner));
        Assert::assertSame($changedBefore['live'], $changedAfter['live']);
        Assert::assertSame($changedBefore['detached_at'], $changedAfter['detached_at']);
        Assert::assertSame($unchangedBefore, $this->attachmentRows($this->attached)[0]);
        Assert::assertSame($retiredBefore, $this->attachmentRows($this->otherItem)[0]);
        Assert::assertSame($nulledBefore, $this->attachmentRows($nulledItem)[0]);
        Assert::assertSame($detachedBefore, $this->attachmentRows($detachedItem)[0]);
        $caseAfter = $this->attachmentRows($caseItem)[0];
        Assert::assertNotSame($caseOldJson, $caseAfter['attached_snapshot_json']);
        Assert::assertSame('Synthetic Case before', json_decode($caseAfter['attached_snapshot_json'], true)['name']);
    }

    public function updateRefreshesAttachedSnapshotsOutsideTheFingerprintGate(FunctionalTester $I)
    {
        $setup = $this->sharedResource('route-update');
        \Yii::$app->db->createCommand()->delete('resource_links', [
            'resource_id' => $setup['pointer']['resource_id'],
        ])->execute();
        $this->request($I, 'PUT', 'resource/update', [
            'external_note' => 'Synthetic refreshed external note',
        ], ['id' => $setup['pointer']['resource_id']]);
        $I->seeResponseCodeIs(200);
        foreach ($setup['items'] as $item) {
            $snapshot = $this->snapshotFor($item);
            Assert::assertSame('Synthetic refreshed external note', $snapshot['external_note']);
            Assert::assertSame([], $snapshot['links']);
        }
    }

    public function malformedCourseResourceIdsDoNotChangeAnyAssociation(FunctionalTester $I)
    {
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'malformed-course-resource');
        $before = \Yii::$app->db->createCommand(
            'SELECT * FROM course_resources WHERE resource_id = :id ORDER BY course_resource_id',
            [':id' => $pointer['resource_id']]
        )->queryAll();
        $targetId = (int)$pointer['course_resource_id'];
        foreach ([[$targetId], (string)$targetId . 'abc', (string)$targetId . '.9'] as $malformed) {
            $this->request($I, 'PUT', 'resource/update', [
                'course_resource_id' => $malformed,
                'use_resource_visibility' => 1,
                'external_note' => 'Synthetic malformed target edit',
            ], ['id' => $pointer['resource_id']]);
            $I->seeResponseCodeIs(200);
            Assert::assertSame($before, \Yii::$app->db->createCommand(
                'SELECT * FROM course_resources WHERE resource_id = :id ORDER BY course_resource_id',
                [':id' => $pointer['resource_id']]
            )->queryAll());
        }
        $this->request($I, 'PUT', 'resource/update', [
            'course_resource_id' => $targetId + 1000000,
            'use_resource_visibility' => 1,
            'external_note' => 'Synthetic malformed target edit',
        ], ['id' => $pointer['resource_id']]);
        $I->seeResponseCodeIs(200);
        Assert::assertSame($before, \Yii::$app->db->createCommand(
            'SELECT * FROM course_resources WHERE resource_id = :id ORDER BY course_resource_id',
            [':id' => $pointer['resource_id']]
        )->queryAll());
        $flipped = (int)$before[0]['use_resource_visibility'] ? 0 : 1;
        $this->request($I, 'PUT', 'resource/update', [
            'course_resource_id' => null,
            'use_resource_visibility' => $flipped,
        ], ['id' => $pointer['resource_id']]);
        $I->seeResponseCodeIs(200);
        Assert::assertSame((string)$flipped, (string)\Yii::$app->db->createCommand(
            'SELECT use_resource_visibility FROM course_resources WHERE course_resource_id = :id',
            [':id' => $targetId]
        )->queryScalar());
    }
}
