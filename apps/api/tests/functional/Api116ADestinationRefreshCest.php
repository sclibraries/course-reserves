<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';

use PHPUnit\Framework\Assert;
use app\services\PublicationDestinationLock;
use app\services\PublicationDestinationLookup;
use app\services\Transactional;

class Api116ADestinationRefreshCest extends Api116ADestinationRegistryTestBase
{
    private $extraCourseResourceIds = [];

    public function _after(FunctionalTester $I)
    {
        $db = \Yii::$app->db;
        foreach ($this->extraCourseResourceIds as $id) {
            $destinationIds = $db->createCommand(
                'SELECT id FROM publication_destinations WHERE course_resource_id = :id', [':id' => $id]
            )->queryColumn();
            if ($destinationIds) {
                $db->createCommand()->delete(
                    'publication_attachments', ['destination_id' => $destinationIds]
                )->execute();
                $db->createCommand()->delete('publication_destinations', ['id' => $destinationIds])->execute();
            }
            $db->createCommand()->delete('course_resources', ['course_resource_id' => $id])->execute();
        }
        $this->extraCourseResourceIds = [];
        parent::_after($I);
    }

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

        $ids = [
            $changed['id'], $unchanged['id'], $retired['id'], $nulled['id'], $detached['id'], $caseOnlyId,
        ];
        $updated = Transactional::run(function () use ($ids) {
            return $this->registry()->refresh($ids);
        });

        Assert::assertSame(2, $updated);
        $changedAfter = $this->attachmentRows($this->owner)[0];
        Assert::assertSame(
            $this->snapshotJsonFor($changed['pointer']),
            $changedAfter['attached_snapshot_json']
        );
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

    public function refreshRequiresAnActiveTransaction(FunctionalTester $I)
    {
        $restore = Api116B1CommittedConnection::swap();
        try {
            $this->registry()->refresh([]);
            Assert::fail('Refresh without a transaction must be refused.');
        } catch (\LogicException $exception) {
            Assert::assertSame('Current evidence reads require an active transaction.', $exception->getMessage());
        } finally {
            call_user_func($restore);
        }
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

    public function addLinkRefreshesAttachedSnapshotsAfterSave(FunctionalTester $I)
    {
        $setup = $this->sharedResource('route-add-link');
        \Yii::$app->db->createCommand()->delete('resource_links', [
            'resource_id' => $setup['pointer']['resource_id'],
        ])->execute();
        $url = 'https://example.test/test-api116a-refresh-link';

        $this->request($I, 'POST', 'resource/add-link', [
            'url' => $url,
            'title' => 'Synthetic refreshed link',
        ], ['resourceId' => $setup['pointer']['resource_id']]);
        $I->seeResponseCodeIs(200);

        foreach ($setup['items'] as $item) {
            $snapshot = $this->snapshotFor($item);
            Assert::assertSame($url, $snapshot['links'][0]['url']);
            Assert::assertSame('Synthetic refreshed link', $snapshot['links'][0]['title']);
        }
    }

    public function deleteLinkRefreshesAttachedSnapshotsAfterDelete(FunctionalTester $I)
    {
        $setup = $this->sharedResource('route-delete-link');
        $linkId = (int)\Yii::$app->db->createCommand(
            'SELECT link_id FROM resource_links WHERE resource_id = :id',
            [':id' => $setup['pointer']['resource_id']]
        )->queryScalar();

        $this->request($I, 'DELETE', 'resource/delete-link', [], ['id' => $linkId]);
        $I->seeResponseCodeIs(200);

        foreach ($setup['items'] as $item) {
            Assert::assertSame([], $this->snapshotFor($item)['links']);
        }
    }

    public function updateRefreshesARequestedForeignCourseResource(FunctionalTester $I)
    {
        $source = $this->fixtures->createElectronicDestination($this->offering, 'foreign-source');
        $target = $this->fixtures->createElectronicDestination($this->otherOffering, 'foreign-target');
        $item = $this->fixtures->createItem('foreign-target-item', $this->otherOffering);
        $destinationId = $this->insertDestination($target);
        $this->success(Transactional::run(function () use ($item, $destinationId) {
            return $this->registry()->attach(Api116AFixture::itemKey($item), $destinationId);
        }));

        $this->request($I, 'PUT', 'resource/update', [
            'course_resource_id' => $target['course_resource_id'],
            'use_resource_visibility' => 1,
        ], ['id' => $source['resource_id']]);
        $I->seeResponseCodeIs(200);

        Assert::assertSame('1', $this->snapshotFor($item)['use_resource_visibility']);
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

    public function folderRenameRefreshesElectronicAndPhysicalAttachments(FunctionalTester $I)
    {
        $folderId = $this->insertFolder('test-api116a-registry-rename-folder');
        $fallback = $this->fixtures->createElectronicDestination($this->offering, 'folder-rename-fallback');
        \Yii::$app->db->createCommand()->update('resources', ['folder_id' => $folderId], [
            'resource_id' => $fallback['resource_id'],
        ])->execute();
        $explicit = $this->fixtures->createElectronicDestination($this->offering, 'folder-rename-explicit');
        \Yii::$app->db->createCommand()->update('course_resources', ['folder_id' => $folderId], [
            'course_resource_id' => $explicit['course_resource_id'],
        ])->execute();
        $this->attachPointer($fallback, $this->owner);
        $this->attachPointer($explicit, $this->attached);

        $physical = $this->fixtures->createPhysicalDestination(
            $this->offering,
            'folder-rename-physical',
            '99999999-9999-4999-8999-999999991167'
        );
        \Yii::$app->db->createCommand()->update('physical_resource_references', ['folder_id' => $folderId], [
            'reference_id' => $physical['physical_reference_id'],
        ])->execute();
        $this->setIdentity($this->otherItem, '99999999-9999-4999-8999-999999991167');
        $this->attachPointer($physical, $this->otherItem);
        $this->seedStalePhysicalSnapshot($this->otherItem);

        $this->request($I, 'PUT', 'folder/update', [
            'name' => 'test-api116a-registry-renamed-folder',
        ], ['id' => $folderId]);
        $I->seeResponseCodeIs(200);
        $response = $this->response($I);
        Assert::assertSame((string)$folderId, (string)$response['folder_id']);
        Assert::assertSame('test-api116a-registry-renamed-folder', $response['name']);

        Assert::assertSame('test-api116a-registry-renamed-folder', $this->snapshotFor($this->owner)['folder_name']);
        Assert::assertSame('test-api116a-registry-renamed-folder', $this->snapshotFor($this->attached)['folder_name']);
        $physicalSnapshot = $this->snapshotFor($this->otherItem);
        Assert::assertSame((string)$folderId, (string)$physicalSnapshot['folder_id']);
        Assert::assertSame(
            'test-api116a-registry-live physical folder-rename-physical',
            $physicalSnapshot['display_name']
        );
        Assert::assertNotSame('2020-01-01 00:00:00', $this->attachmentRows($this->otherItem)[0]['updated_at']);
    }

    public function folderDeleteRefreshesElectronicAndPhysicalAttachments(FunctionalTester $I)
    {
        $folderId = $this->insertFolder('test-api116a-registry-delete-folder');
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'folder-delete-fallback');
        \Yii::$app->db->createCommand()->update('resources', ['folder_id' => $folderId], [
            'resource_id' => $pointer['resource_id'],
        ])->execute();
        $this->attachPointer($pointer, $this->owner);

        $physical = $this->fixtures->createPhysicalDestination(
            $this->offering,
            'folder-delete-physical',
            '99999999-9999-4999-8999-999999991168'
        );
        \Yii::$app->db->createCommand()->update('physical_resource_references', ['folder_id' => $folderId], [
            'reference_id' => $physical['physical_reference_id'],
        ])->execute();
        $this->setIdentity($this->attached, '99999999-9999-4999-8999-999999991168');
        $this->attachPointer($physical, $this->attached);
        $this->seedStalePhysicalSnapshot($this->attached);

        $this->request($I, 'DELETE', 'folder/delete', [], ['id' => $folderId]);
        $I->seeResponseCodeIs(204);

        Assert::assertNull($this->snapshotFor($this->owner)['folder_id']);
        Assert::assertNull($this->snapshotFor($this->owner)['folder_name']);
        $physicalSnapshot = $this->snapshotFor($this->attached);
        Assert::assertSame((string)$folderId, (string)$physicalSnapshot['folder_id']);
        Assert::assertSame(
            'test-api116a-registry-live physical folder-delete-physical',
            $physicalSnapshot['display_name']
        );
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM folders WHERE folder_id = :id', [':id' => $folderId]
        )->queryScalar());
    }

    public function materialTypeDeleteRefreshesAttachmentAndUnusedDeletesStillSucceed(FunctionalTester $I)
    {
        $db = \Yii::$app->db;
        $db->createCommand()->insert('material_types', [
            'name' => 'test-api116a-registry-material-type',
            'description' => 'Synthetic material type for snapshot refresh',
        ])->execute();
        $materialTypeId = (int)$db->getLastInsertID();
        $pointer = $this->fixtures->createElectronicDestination($this->offering, 'material-type-delete');
        $db->createCommand()->update('resources', ['material_type_id' => $materialTypeId], [
            'resource_id' => $pointer['resource_id'],
        ])->execute();
        $this->attachPointer($pointer, $this->owner);

        $this->request($I, 'DELETE', 'material-type/delete', [], ['id' => $materialTypeId]);
        $I->seeResponseCodeIs(204);
        Assert::assertNull($this->snapshotFor($this->owner)['material_type_id']);
        Assert::assertNull($db->createCommand(
            'SELECT material_type_id FROM resources WHERE resource_id = :id',
            [':id' => $pointer['resource_id']]
        )->queryScalar());

        $unusedFolderId = $this->insertFolder('test-api116a-registry-unused-folder');
        $db->createCommand()->insert('material_types', [
            'name' => 'test-api116a-registry-unused-material-type',
        ])->execute();
        $unusedMaterialTypeId = (int)$db->getLastInsertID();
        $this->request($I, 'DELETE', 'folder/delete', [], ['id' => $unusedFolderId]);
        $I->seeResponseCodeIs(204);
        $this->request($I, 'DELETE', 'material-type/delete', [], ['id' => $unusedMaterialTypeId]);
        $I->seeResponseCodeIs(204);
    }

    private function attachedDestination($suffix, array $item)
    {
        $pointer = $this->fixtures->createElectronicDestination($this->offering, $suffix);
        $destinationId = $this->insertDestination($pointer);
        $this->success(Transactional::run(function () use ($item, $destinationId) {
            return $this->registry()->attach(Api116AFixture::itemKey($item), $destinationId);
        }));
        return ['id' => $destinationId, 'pointer' => $pointer];
    }

    private function sharedResource($suffix)
    {
        $pointer = $this->fixtures->createElectronicDestination($this->offering, $suffix);
        \Yii::$app->db->createCommand()->insert('course_resources', [
            'offering_id' => $this->otherOffering,
            'resource_id' => $pointer['resource_id'],
            'order' => 13,
        ])->execute();
        $otherCourseResourceId = (int)\Yii::$app->db->getLastInsertID();
        $this->extraCourseResourceIds[] = $otherCourseResourceId;
        $otherPointer = array_merge($pointer, [
            'offering_id' => (int)$this->otherOffering,
            'course_resource_id' => $otherCourseResourceId,
        ]);
        $items = [
            $this->attached,
            $this->fixtures->createItem($suffix . '-second-item', $this->otherOffering),
        ];
        foreach ([$pointer, $otherPointer] as $index => $entry) {
            $destinationId = $this->insertDestination($entry);
            $this->success(Transactional::run(function () use ($items, $destinationId, $index) {
                return $this->registry()->attach(Api116AFixture::itemKey($items[$index]), $destinationId);
            }));
        }
        return ['pointer' => $pointer, 'items' => $items];
    }

    private function snapshotFor(array $item)
    {
        $rows = array_values(array_filter($this->attachmentRows($item), function ($row) {
            return (int)$row['live'] === 1;
        }));
        Assert::assertCount(1, $rows);
        return json_decode($rows[0]['attached_snapshot_json'], true);
    }

    private function snapshotJsonFor(array $pointer)
    {
        $entry = (new \app\services\PublicationDestinationSnapshot())->electronic(
            $pointer['course_resource_id'], true
        );
        return json_encode($entry['snapshot'], JSON_UNESCAPED_SLASHES);
    }

    private function insertFolder($name)
    {
        \Yii::$app->db->createCommand()->insert('folders', ['name' => $name])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function attachPointer(array $pointer, array $item)
    {
        $destinationId = $this->insertDestination($pointer);
        $this->success(Transactional::run(function () use ($item, $destinationId) {
            return $this->registry()->attach(Api116AFixture::itemKey($item), $destinationId);
        }));
    }

    private function seedStalePhysicalSnapshot(array $item)
    {
        $attachment = $this->attachmentRows($item)[0];
        \Yii::$app->db->createCommand()->update('publication_attachments', [
            'attached_snapshot_json' => '{"destination_kind":"physical","folder_id":null,'
                . '"display_name":"Synthetic stale physical snapshot"}',
            'updated_at' => '2020-01-01 00:00:00',
        ], ['id' => $attachment['id']])->execute();
    }
}
