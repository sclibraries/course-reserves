<?php

use PHPUnit\Framework\Assert;

require_once __DIR__ . '/../_support/Api116AFixture.php';

class Api117a1CourseEntrySourcesMigrationCest extends BaseFunctionalCest
{
    const VERSION = 'm261224_000001_create_course_resource_sources';

    private $fixtures;
    private $offering;
    private $otherOffering;

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->fixtures = new Api116AFixture('test-api117a1-migration-');
        $this->offering = $this->fixtures->createOffering('one');
        $this->otherOffering = $this->fixtures->createOffering('two');
    }

    public function _after(FunctionalTester $I)
    {
        $this->fixtures->cleanup();
        \Yii::$app->db->schema->refresh();
    }

    public function testMigrationIsGuardedAndHasExpectedIndexesAndCascades(FunctionalTester $I)
    {
        MigrationRollback::withTargetDown(self::VERSION, function () {
            $db = \Yii::$app->db;
            $entry = $this->fixtures->createElectronicDestination($this->offering, 'existing-entry');
            $source = $this->fixtures->createElectronicDestination($this->otherOffering, 'existing-source');

            $this->assertSchema(false);
            MigrationRollback::migrate('up');
            $this->assertSchema(true);
            Assert::assertSame(0, (int)$db->createCommand(
                'SELECT COUNT(*) FROM course_resource_sources'
            )->queryScalar());
            Assert::assertSame(1, (int)$db->createCommand(
                'SELECT COUNT(*) FROM course_resources WHERE course_resource_id = :id',
                [':id' => $entry['course_resource_id']]
            )->queryScalar());

            $createdAt = '2001-02-03 04:05:06';
            $db->createCommand()->insert('course_resource_sources', [
                'offering_id' => $this->offering,
                'source_resource_id' => $source['resource_id'],
                'course_resource_id' => $entry['course_resource_id'],
                'created_at' => $createdAt,
            ])->execute();
            $db->createCommand()->delete('migration', ['version' => self::VERSION])->execute();
            MigrationRollback::migrate('up');
            Assert::assertSame($createdAt, $db->createCommand(
                'SELECT created_at FROM course_resource_sources '
                . 'WHERE offering_id = :offering AND source_resource_id = :source',
                [':offering' => $this->offering, ':source' => $source['resource_id']]
            )->queryScalar());

            MigrationRollback::migrate('down');
            $this->assertSchema(false);
            MigrationRollback::migrate('up');
            $this->assertSchema(true);
            Assert::assertSame(0, (int)$db->createCommand(
                'SELECT COUNT(*) FROM course_resource_sources'
            )->queryScalar());
            Assert::assertSame(1, (int)$db->createCommand(
                'SELECT COUNT(*) FROM course_resources WHERE course_resource_id = :id',
                [':id' => $entry['course_resource_id']]
            )->queryScalar());
        });
    }

    private function assertSchema($present)
    {
        $db = \Yii::$app->db;
        $db->schema->refresh();
        $table = $db->schema->getTableSchema('course_resource_sources', true);
        Assert::assertSame($present, $table !== null);
        if (!$present) {
            return;
        }

        foreach (['offering_id', 'source_resource_id', 'course_resource_id'] as $column) {
            Assert::assertArrayHasKey($column, $table->columns);
            $row = $db->createCommand(
                'SELECT DATA_TYPE, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS '
                . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "course_resource_sources" '
                . 'AND COLUMN_NAME = :column',
                [':column' => $column]
            )->queryOne();
            Assert::assertSame('int', strtolower($row['DATA_TYPE']));
            Assert::assertStringNotContainsString('unsigned', strtolower($row['COLUMN_TYPE']));
            Assert::assertSame('NO', $row['IS_NULLABLE']);
        }
        $createdAt = $db->createCommand(
            'SELECT DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "course_resource_sources" '
            . 'AND COLUMN_NAME = "created_at"'
        )->queryOne();
        Assert::assertSame('timestamp', strtolower($createdAt['DATA_TYPE']));
        Assert::assertSame('NO', $createdAt['IS_NULLABLE']);
        Assert::assertStringContainsString('current_timestamp', strtolower($createdAt['COLUMN_DEFAULT']));
        Assert::assertSame('', $createdAt['EXTRA']);
        Assert::assertSame('InnoDB', $db->createCommand(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() '
            . 'AND TABLE_NAME = "course_resource_sources"'
        )->queryScalar());
        Assert::assertSame('utf8mb4_unicode_ci', $db->createCommand(
            'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() '
            . 'AND TABLE_NAME = "course_resource_sources"'
        )->queryScalar());

        $indexes = [];
        foreach ($db->createCommand(
            'SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME '
            . 'FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() '
            . 'AND TABLE_NAME = "course_resource_sources" ORDER BY INDEX_NAME, SEQ_IN_INDEX'
        )->queryAll() as $row) {
            $indexes[$row['INDEX_NAME']]['unique'] = (int)$row['NON_UNIQUE'] === 0;
            $indexes[$row['INDEX_NAME']]['columns'][] = $row['COLUMN_NAME'];
        }
        Assert::assertSame([
            'unique' => true,
            'columns' => ['offering_id', 'source_resource_id'],
        ], $indexes['uq_course_resource_sources_offering_source']);
        Assert::assertSame([
            'unique' => false,
            'columns' => ['source_resource_id'],
        ], $indexes['idx_course_resource_sources_source']);
        Assert::assertSame([
            'unique' => false,
            'columns' => ['course_resource_id'],
        ], $indexes['idx_course_resource_sources_entry']);

        $constraints = [];
        foreach ($db->createCommand(
            'SELECT kcu.CONSTRAINT_NAME, kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME, '
            . 'kcu.REFERENCED_COLUMN_NAME, rc.DELETE_RULE '
            . 'FROM information_schema.KEY_COLUMN_USAGE kcu '
            . 'JOIN information_schema.REFERENTIAL_CONSTRAINTS rc '
            . 'ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA '
            . 'AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME '
            . 'AND rc.TABLE_NAME = kcu.TABLE_NAME '
            . 'WHERE kcu.CONSTRAINT_SCHEMA = DATABASE() AND kcu.TABLE_NAME = "course_resource_sources" '
            . 'AND kcu.REFERENCED_TABLE_NAME IS NOT NULL'
        )->queryAll() as $row) {
            $constraints[$row['CONSTRAINT_NAME']] = [
                $row['COLUMN_NAME'], $row['REFERENCED_TABLE_NAME'], $row['REFERENCED_COLUMN_NAME'],
                $row['DELETE_RULE'],
            ];
        }
        ksort($constraints);
        $expectedConstraints = [
            'fk_course_resource_sources_source' => ['source_resource_id', 'resources', 'resource_id', 'CASCADE'],
            'fk_course_resource_sources_entry' => ['course_resource_id', 'course_resources', 'course_resource_id', 'CASCADE'],
        ];
        ksort($expectedConstraints);
        Assert::assertSame($expectedConstraints, $constraints);
    }
}
