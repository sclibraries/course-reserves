<?php

use PHPUnit\Framework\Assert;
use app\services\CourseFolderOrder;
use app\services\PublicationDestinationLock;
use app\services\Transactional;

require_once __DIR__ . '/../_support/Api116AFixture.php';

class Api115BFolderOrderCest extends BaseFunctionalCest
{
    const VERSION = 'm261204_000001_create_course_folder_order';

    private $fixtures;
    private $offering;
    private $otherOffering;
    private $folderIds = [];

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->fixtures = new Api116AFixture('test-api115b-');
        $this->offering = $this->fixtures->createOffering('one');
        $this->otherOffering = $this->fixtures->createOffering('two');
    }

    public function _after(FunctionalTester $I)
    {
        $this->fixtures->cleanup();
        if ($this->folderIds) {
            \Yii::$app->db->createCommand()->delete('folders', ['folder_id' => $this->folderIds])->execute();
        }
        \Yii::$app->db->schema->refresh();
    }

    public function testMigrationIsGuardedAndCascadesFromBothParents(FunctionalTester $I)
    {
        MigrationRollback::withTargetDown(self::VERSION, function () {
            $db = \Yii::$app->db;
            $courseCount = (int)$db->createCommand('SELECT COUNT(*) FROM courses')->queryScalar();
            $offeringCount = (int)$db->createCommand('SELECT COUNT(*) FROM course_offerings')->queryScalar();
            $folderId = $this->createFolder('Migration folder');

            $this->assertSchema(false);
            MigrationRollback::migrate('up');
            $this->assertSchema(true);
            Assert::assertSame(0, (int)$db->createCommand('SELECT COUNT(*) FROM course_folder_order')->queryScalar());
            Assert::assertSame($courseCount, (int)$db->createCommand('SELECT COUNT(*) FROM courses')->queryScalar());
            Assert::assertSame($offeringCount, (int)$db->createCommand('SELECT COUNT(*) FROM course_offerings')->queryScalar());

            $db->createCommand()->insert('course_folder_order', [
                'offering_id' => $this->offering, 'folder_id' => $folderId, 'position' => 17,
            ])->execute();
            $db->createCommand()->delete('migration', ['version' => self::VERSION])->execute();
            MigrationRollback::migrate('up');
            Assert::assertSame(17, (int)$db->createCommand(
                'SELECT `position` FROM course_folder_order WHERE offering_id = :offering AND folder_id = :folder',
                [':offering' => $this->offering, ':folder' => $folderId]
            )->queryScalar());

            MigrationRollback::migrate('down');
            $this->assertSchema(false);
            MigrationRollback::migrate('up');
            $this->assertSchema(true);
            Assert::assertSame(0, (int)$db->createCommand('SELECT COUNT(*) FROM course_folder_order')->queryScalar());

            $db->createCommand()->insert('course_folder_order', [
                'offering_id' => $this->offering, 'folder_id' => $folderId, 'position' => 1,
            ])->execute();
            $db->createCommand()->delete('course_offerings', ['offering_id' => $this->offering])->execute();
            Assert::assertSame(0, (int)$db->createCommand(
                'SELECT COUNT(*) FROM course_folder_order WHERE offering_id = :offering',
                [':offering' => $this->offering]
            )->queryScalar());

            $db->createCommand()->insert('course_folder_order', [
                'offering_id' => $this->otherOffering, 'folder_id' => $folderId, 'position' => 2,
            ])->execute();
            $db->createCommand()->delete('folders', ['folder_id' => $folderId])->execute();
            Assert::assertSame(0, (int)$db->createCommand(
                'SELECT COUNT(*) FROM course_folder_order WHERE folder_id = :folder', [':folder' => $folderId]
            )->queryScalar());
        });
    }

    public function testPlaceIsIdempotentTransactionalAndOfferingScoped(FunctionalTester $I)
    {
        $folderId = $this->createFolder('Shared folder');
        Assert::assertSame(7, $this->place($this->offering, $folderId, 7));
        Assert::assertSame(12, $this->place($this->otherOffering, $folderId, 12));
        Assert::assertSame(7, $this->place($this->offering, $folderId, 99));
        Assert::assertSame([$folderId => 7], (new CourseFolderOrder())->forOffering($this->offering));
        Assert::assertSame([$folderId => 12], (new CourseFolderOrder())->forOffering($this->otherOffering));

        $rollbackFolderId = $this->createFolder('Rollback folder');
        try {
            Transactional::run(function () use ($rollbackFolderId) {
                (new PublicationDestinationLock())->lock(['offering_ids' => [$this->offering]]);
                (new CourseFolderOrder())->place($this->offering, $rollbackFolderId, 18);
                throw new \RuntimeException('Synthetic rollback');
            });
            Assert::fail('The transaction should roll back after the synthetic failure.');
        } catch (\RuntimeException $exception) {
            Assert::assertSame('Synthetic rollback', $exception->getMessage());
        }
        Assert::assertArrayNotHasKey($rollbackFolderId, (new CourseFolderOrder())->forOffering($this->offering));

        $outer = \Yii::$app->db->getTransaction();
        if ($outer !== null && $outer->isActive) {
            $outer->commit();
        }

        try {
            (new CourseFolderOrder())->place($this->offering, $rollbackFolderId, 18);
            Assert::fail('place must require its caller transaction.');
        } catch (\LogicException $exception) {
            Assert::assertStringContainsString('inside the caller transaction', $exception->getMessage());
        }
    }

    public function testFirstPlaceSeedsLegacyFoldersFromLowestLiveItemOrder(FunctionalTester $I)
    {
        $alphaId = $this->createFolder('Alpha');
        $betaId = $this->createFolder('Beta');
        $gammaId = $this->createFolder('Gamma');
        $deltaId = $this->createFolder('Delta');
        $resourceFolderId = $this->createFolder('Resource association');
        $otherOfferingFolderId = $this->createFolder('Other offering only');
        $this->electronicItem($this->offering, $alphaId, 'alpha-later', 4);
        $this->electronicItem($this->offering, $alphaId, 'alpha-first', 2);
        $this->electronicItem($this->offering, $betaId, 'beta-electronic', 9);
        $this->electronicItem($this->offering, $deltaId, 'delta-null', null);
        $this->electronicResourceFolderItem($this->offering, $resourceFolderId, 'resource-folder', 3);
        $this->electronicItem($this->otherOffering, $otherOfferingFolderId, 'other-offering', 1);
        $physical = $this->fixtures->createPhysicalDestination(
            $this->offering,
            'beta-physical',
            '00000000-0000-4000-8000-000000001115'
        );
        \Yii::$app->db->createCommand()->update('physical_resource_references', [
            'folder_id' => $betaId, 'order' => 7,
        ], ['reference_id' => $physical['physical_reference_id']])->execute();

        Assert::assertSame([], (new CourseFolderOrder())->forOffering($this->offering));
        Assert::assertSame(6, $this->place($this->offering, $gammaId, 6));
        $positions = (new CourseFolderOrder())->forOffering($this->offering);
        Assert::assertArrayNotHasKey($otherOfferingFolderId, $positions);
        ksort($positions);
        Assert::assertSame([
            $alphaId => 2, $betaId => 7, $gammaId => 6, $deltaId => 999,
            $resourceFolderId => 3,
        ], $positions);

        $newLegacyFolderId = $this->createFolder('Added after seed');
        $secondPlacedFolderId = $this->createFolder('Second placed');
        $this->electronicItem($this->offering, $newLegacyFolderId, 'added-after-seed', 1);
        Assert::assertSame(8, $this->place($this->offering, $secondPlacedFolderId, 8));
        $positions = (new CourseFolderOrder())->forOffering($this->offering);
        Assert::assertArrayNotHasKey($newLegacyFolderId, $positions);
        Assert::assertSame(8, $positions[$secondPlacedFolderId]);
    }

    private function place($offeringId, $folderId, $position)
    {
        return Transactional::run(function () use ($offeringId, $folderId, $position) {
            (new PublicationDestinationLock())->lock(['offering_ids' => [$offeringId]]);
            return (new CourseFolderOrder())->place($offeringId, $folderId, $position);
        });
    }

    private function electronicItem($offeringId, $folderId, $suffix, $order)
    {
        $pointer = $this->fixtures->createElectronicDestination($offeringId, $suffix);
        \Yii::$app->db->createCommand()->update('course_resources', [
            'folder_id' => $folderId, 'order' => $order,
        ], ['course_resource_id' => $pointer['course_resource_id']])->execute();
    }

    private function electronicResourceFolderItem($offeringId, $folderId, $suffix, $order)
    {
        $pointer = $this->fixtures->createElectronicDestination($offeringId, $suffix);
        \Yii::$app->db->createCommand()->update('resources', [
            'folder_id' => $folderId,
        ], ['resource_id' => $pointer['resource_id']])->execute();
        \Yii::$app->db->createCommand()->update('course_resources', [
            'folder_id' => null, 'order' => $order,
        ], ['course_resource_id' => $pointer['course_resource_id']])->execute();
    }

    private function createFolder($name)
    {
        \Yii::$app->db->createCommand()->insert('folders', ['name' => 'test-api115b-' . $name])->execute();
        $folderId = (int)\Yii::$app->db->getLastInsertID();
        $this->folderIds[] = $folderId;
        return $folderId;
    }

    private function assertSchema($present)
    {
        $db = \Yii::$app->db;
        $db->schema->refresh();
        $table = $db->schema->getTableSchema('course_folder_order', true);
        Assert::assertSame($present, $table !== null);
        if (!$present) {
            return;
        }

        foreach (['offering_id', 'folder_id', 'position', 'created_at', 'updated_at'] as $column) {
            Assert::assertArrayHasKey($column, $table->columns);
        }
        Assert::assertSame('InnoDB', $db->createCommand(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() '
            . 'AND TABLE_NAME = "course_folder_order"'
        )->queryScalar());
        Assert::assertSame('utf8mb4_unicode_ci', $db->createCommand(
            'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() '
            . 'AND TABLE_NAME = "course_folder_order"'
        )->queryScalar());
        $this->assertIndex(['offering_id', 'folder_id'], false);
        $this->assertIndex(['offering_id', 'position'], true);
        Assert::assertSame('CASCADE', $this->deleteRule('fk_course_folder_order_offering'));
        Assert::assertSame('CASCADE', $this->deleteRule('fk_course_folder_order_folder'));
    }

    private function assertIndex(array $columns, $nonUnique)
    {
        $indexes = [];
        foreach (\Yii::$app->db->createCommand('SHOW INDEX FROM course_folder_order')->queryAll() as $index) {
            $indexes[$index['Key_name']][(int)$index['Seq_in_index']] = [
                $index['Column_name'], (int)$index['Non_unique'],
            ];
        }
        foreach ($indexes as &$indexColumns) {
            ksort($indexColumns);
            $indexColumns = array_values($indexColumns);
        }
        unset($indexColumns);
        $expected = array_map(function ($column) use ($nonUnique) {
            return [$column, (int)$nonUnique];
        }, $columns);
        Assert::assertContains($expected, array_values($indexes));
    }

    private function deleteRule($constraint)
    {
        return \Yii::$app->db->createCommand(
            'SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS '
            . 'WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = "course_folder_order" '
            . 'AND CONSTRAINT_NAME = :constraint',
            [':constraint' => $constraint]
        )->queryScalar();
    }
}
