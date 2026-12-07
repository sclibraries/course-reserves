<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api116ADestinationRefreshCases.php';

use PHPUnit\Framework\Assert;
use app\services\Transactional;

class Api116ADestinationRefreshCest extends Api116ADestinationRegistryTestBase
{
    use Api116ADestinationRefreshCases;

    private $extraCourseResourceIds = [];
    private $createdFolderIds = [];
    private $createdMaterialTypeIds = [];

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
        foreach ($this->createdFolderIds as $id) {
            $db->createCommand()->delete('folders', ['folder_id' => $id])->execute();
        }
        foreach ($this->createdMaterialTypeIds as $id) {
            $db->createCommand()->delete('material_types', ['material_type_id' => $id])->execute();
        }
        $this->createdFolderIds = [];
        $this->createdMaterialTypeIds = [];
        parent::_after($I);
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
        \Yii::$app->db->createCommand()->update('resources', ['folder_id' => $folderId], [
            'resource_id' => $explicit['resource_id'],
        ])->execute();
        $this->attachPointer($fallback, $this->owner);
        $this->attachPointer($explicit, $this->attached);

        $zeroFallback = $this->fixtures->createElectronicDestination($this->offering, 'folder-rename-zero-fallback');
        \Yii::$app->db->createCommand()->update('resources', ['folder_id' => $folderId], [
            'resource_id' => $zeroFallback['resource_id'],
        ])->execute();
        \Yii::$app->db->createCommand()->update('course_resources', ['folder_id' => 0], [
            'course_resource_id' => $zeroFallback['course_resource_id'],
        ])->execute();
        $this->attachPointer($zeroFallback, $this->otherItem);

        \Yii::$app->db->createCommand()->insert('course_resources', [
            'offering_id' => $this->otherOffering,
            'resource_id' => $explicit['resource_id'],
            'folder_id' => $folderId,
            'order' => 13,
        ])->execute();
        $otherCourseResourceId = (int)\Yii::$app->db->getLastInsertID();
        $this->extraCourseResourceIds[] = $otherCourseResourceId;
        $otherOfferingPointer = array_merge($explicit, [
            'offering_id' => (int)$this->otherOffering,
            'course_resource_id' => $otherCourseResourceId,
        ]);
        $otherOfferingItem = $this->fixtures->createItem('folder-rename-other-item', $this->otherOffering);
        $this->attachPointer($otherOfferingPointer, $otherOfferingItem);

        $otherFolderId = $this->insertFolder('test-api116a-registry-own-folder');
        $otherFolderName = 'test-api116a-registry-own-folder';
        $otherFolderPointer = $this->fixtures->createElectronicDestination($this->offering, 'folder-rename-own-folder');
        \Yii::$app->db->createCommand()->update('resources', ['folder_id' => $folderId], [
            'resource_id' => $otherFolderPointer['resource_id'],
        ])->execute();
        \Yii::$app->db->createCommand()->update('course_resources', ['folder_id' => $otherFolderId], [
            'course_resource_id' => $otherFolderPointer['course_resource_id'],
        ])->execute();
        $otherFolderItem = $this->fixtures->createItem('folder-rename-own-item', $this->offering);
        $this->attachPointer($otherFolderPointer, $otherFolderItem);

        $physical = $this->fixtures->createPhysicalDestination(
            $this->offering,
            'folder-rename-physical',
            '99999999-9999-4999-8999-999999991167'
        );
        \Yii::$app->db->createCommand()->update('physical_resource_references', ['folder_id' => $folderId], [
            'reference_id' => $physical['physical_reference_id'],
        ])->execute();
        $physicalItem = $this->fixtures->createItem('folder-rename-physical-item', $this->offering);
        $this->setIdentity($physicalItem, '99999999-9999-4999-8999-999999991167');
        $this->attachPointer($physical, $physicalItem);
        $this->seedStalePhysicalSnapshot($physicalItem);

        $this->request($I, 'PUT', 'folder/update', [
            'name' => 'test-api116a-registry-renamed-folder',
        ], ['id' => $folderId]);
        $I->seeResponseCodeIs(200);
        $response = $this->response($I);
        Assert::assertSame((string)$folderId, (string)$response['folder_id']);
        Assert::assertSame('test-api116a-registry-renamed-folder', $response['name']);

        Assert::assertSame('test-api116a-registry-renamed-folder', $this->snapshotFor($this->owner)['folder_name']);
        Assert::assertSame('test-api116a-registry-renamed-folder', $this->snapshotFor($this->attached)['folder_name']);
        Assert::assertSame('test-api116a-registry-renamed-folder', $this->snapshotFor($this->otherItem)['folder_name']);
        Assert::assertSame(
            'test-api116a-registry-renamed-folder',
            $this->snapshotFor($otherOfferingItem)['folder_name']
        );
        $ownFolderSnapshot = $this->snapshotFor($otherFolderItem);
        Assert::assertSame((string)$otherFolderId, (string)$ownFolderSnapshot['folder_id']);
        Assert::assertSame($otherFolderName, $ownFolderSnapshot['folder_name']);
        $physicalSnapshot = $this->snapshotFor($physicalItem);
        Assert::assertSame((string)$folderId, (string)$physicalSnapshot['folder_id']);
        Assert::assertSame(
            'test-api116a-registry-live physical folder-rename-physical',
            $physicalSnapshot['display_name']
        );
        Assert::assertNotSame('2020-01-01 00:00:00', $this->attachmentRows($physicalItem)[0]['updated_at']);
    }

    public function folderUpdateKeepsDefaultBodyAndNotFoundHandling(FunctionalTester $I)
    {
        $folderId = $this->insertFolder('test-api116a-registry-scalar-body-folder');
        $this->sendRawFolderUpdate($I, $folderId, 'true');
        $I->seeResponseCodeIs(200);
        Assert::assertSame('test-api116a-registry-scalar-body-folder', $this->response($I)['name']);

        $this->sendRawFolderUpdate($I, $folderId + 1000000, '{');
        $I->seeResponseCodeIs(404);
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
        $materialTypeId = $this->insertMaterialType(
            'test-api116a-registry-material-type',
            'Synthetic material type for snapshot refresh'
        );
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
        $unusedMaterialTypeId = $this->insertMaterialType('test-api116a-registry-unused-material-type');
        $this->request($I, 'DELETE', 'folder/delete', [], ['id' => $unusedFolderId]);
        $I->seeResponseCodeIs(204);
        Assert::assertSame(0, (int)$db->createCommand(
            'SELECT COUNT(*) FROM folders WHERE folder_id = :id', [':id' => $unusedFolderId]
        )->queryScalar());
        $this->request($I, 'DELETE', 'material-type/delete', [], ['id' => $unusedMaterialTypeId]);
        $I->seeResponseCodeIs(204);
        Assert::assertSame(0, (int)$db->createCommand(
            'SELECT COUNT(*) FROM material_types WHERE material_type_id = :id', [':id' => $unusedMaterialTypeId]
        )->queryScalar());
    }

    public function reorderRoutesRefreshAttachedSnapshotsAndKeepUnpublishedRowsWorking(FunctionalTester $I)
    {
        $electronic = $this->attachedDestination('route-course-order', $this->owner);
        $unpublished = $this->fixtures->createElectronicDestination($this->otherOffering, 'unpublished-order');
        $this->request($I, 'POST', 'course/update-resource-order', [
            'courseId' => $this->offering,
            'resources' => [
                ['course_resource_id' => $electronic['pointer']['course_resource_id'], 'order' => 21],
                ['course_resource_id' => $unpublished['course_resource_id'], 'order' => 22],
                ['course_resource_id' => '', 'order' => 23],
                ['course_resource_id' => 'not-an-id', 'order' => 24],
            ],
        ]);
        $I->seeResponseCodeIs(200);
        Assert::assertSame(['success' => true], $this->response($I));
        Assert::assertSame(21, (int)$this->snapshotFor($this->owner)['order']);
        Assert::assertSame('22', (string)\Yii::$app->db->createCommand(
            'SELECT `order` FROM course_resources WHERE course_resource_id = :id',
            [':id' => $unpublished['course_resource_id']]
        )->queryScalar());

        $this->request($I, 'POST', 'offering-link/update-resource-order', [
            'offering_id' => $this->offering,
            'resources' => [[
                'resource_id' => $electronic['pointer']['resource_id'],
                'order' => 25,
            ]],
        ]);
        $I->seeResponseCodeIs(200);
        Assert::assertSame(['success' => true], $this->response($I));
        Assert::assertSame(25, (int)$this->snapshotFor($this->owner)['order']);

        $instance = '99999999-9999-4999-8999-999999991166';
        $physicalItem = $this->fixtures->createItem('physical-order-item', $this->offering);
        $this->setIdentity($physicalItem, $instance);
        $physical = $this->fixtures->createPhysicalDestination($this->offering, 'route-order', $instance);
        $physicalId = $this->insertDestination($physical);
        $this->success(Transactional::run(function () use ($physicalItem, $physicalId) {
            return $this->registry()->attach(Api116AFixture::itemKey($physicalItem), $physicalId);
        }));
        $externalId = \Yii::$app->db->createCommand(
            'SELECT external_resource_id FROM physical_resource_references WHERE reference_id = :id',
            [':id' => $physical['physical_reference_id']]
        )->queryScalar();
        \Yii::$app->db->createCommand()->update('physical_resource_references', [
            'updated_at' => '2020-01-01 00:00:00',
        ], ['reference_id' => $physical['physical_reference_id']])->execute();
        $this->request($I, 'POST', 'physical-resource/update-resource-order', [
            'offering_id' => $this->offering,
            'resources' => [['external_resource_id' => $externalId, 'order' => 3]],
        ]);
        $I->seeResponseCodeIs(200);
        $snapshot = $this->snapshotFor($physicalItem);
        Assert::assertSame(3, (int)$snapshot['order']);
        Assert::assertNotSame('2020-01-01 00:00:00', $snapshot['updated_at']);
        \Yii::$app->db->createCommand()->update('physical_resource_references', [
            'updated_at' => '2020-01-01 00:00:00',
        ], ['reference_id' => $physical['physical_reference_id']])->execute();
        $this->request($I, 'POST', 'physical-resource/create-or-update-reference', [
            'external_resource_id' => $externalId,
            'offering_id' => $this->offering,
            'display_name' => 'Synthetic refreshed physical title',
        ]);
        $I->seeResponseCodeIs(200);
        $snapshot = $this->snapshotFor($physicalItem);
        Assert::assertSame('Synthetic refreshed physical title', $this->response($I)['display_name']);
        Assert::assertSame('Synthetic refreshed physical title', $snapshot['display_name']);
        Assert::assertNotSame('2020-01-01 00:00:00', $snapshot['updated_at']);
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
        $id = (int)\Yii::$app->db->getLastInsertID();
        $this->createdFolderIds[] = $id;
        return $id;
    }

    private function insertMaterialType($name, $description = null)
    {
        $values = ['name' => $name];
        if ($description !== null) {
            $values['description'] = $description;
        }
        \Yii::$app->db->createCommand()->insert('material_types', $values)->execute();
        $id = (int)\Yii::$app->db->getLastInsertID();
        $this->createdMaterialTypeIds[] = $id;
        return $id;
    }

    private function sendRawFolderUpdate(FunctionalTester $I, $id, $body)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->staffToken);
        $I->sendRawJsonRequest('PUT', 'folder/update', $body, ['id' => $id]);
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
