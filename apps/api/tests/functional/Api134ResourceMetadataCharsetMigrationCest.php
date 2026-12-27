<?php

use PHPUnit\Framework\Assert;

require_once __DIR__ . '/../_support/Api116AFixture.php';

class Api134ResourceMetadataCharsetMigrationCest extends BaseFunctionalCest
{
    const VERSION = 'm261227_000001_widen_resource_metadata_charset';

    private $fixtures;
    private $offering;

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
    }

    public function _after(FunctionalTester $I)
    {
        if ($this->fixtures !== null) {
            $this->fixtures->cleanup();
        }
        \Yii::$app->db->schema->refresh();
    }

    public function testLatin1AndUtf8ValuesSurviveRoundTrips(FunctionalTester $I)
    {
        MigrationRollback::withTargetDown(self::VERSION, function () {
            $resourceId = null;
            try {
                $this->assertColumnDefinitions('latin1', 'latin1_swedish_ci');
                $resourceId = $this->createResource('roundtrip');
                $createdAt = '2001-02-03 04:05:06';
                $latinText = 'café € ’ ?';
                $latinId = $this->insertMetadata($resourceId, $latinText, $latinText, $createdAt);

                MigrationRollback::migrate('up');
                $this->assertColumnDefinitions('utf8mb4', 'utf8mb4_unicode_ci');
                $this->assertMetadata($latinId, $latinText, $latinText, $createdAt);

                $polishText = 'zażółć gęślą jaźń';
                $polishId = $this->insertMetadata($resourceId, $polishText, $polishText, $createdAt);
                $cjkName = '漢字';
                $cjkValue = '漢字の資料';
                $cjkId = $this->insertMetadata($resourceId, $cjkName, $cjkValue, $createdAt);
                $this->assertMetadata($polishId, $polishText, $polishText, $createdAt);
                $this->assertMetadata($cjkId, $cjkName, $cjkValue, $createdAt);
                \Yii::$app->db->createCommand()->delete('migration', [
                    'version' => self::VERSION,
                ])->execute();
                MigrationRollback::migrate('up');
                $this->assertMigrationHistory(true);
                $this->assertColumnDefinitions('utf8mb4', 'utf8mb4_unicode_ci');
                $this->assertMetadata($latinId, $latinText, $latinText, $createdAt);
                $this->assertMetadata($polishId, $polishText, $polishText, $createdAt);
                $this->assertMetadata($cjkId, $cjkName, $cjkValue, $createdAt);
                \Yii::$app->db->createCommand()->delete('resource_metadata', [
                    'metadata_id' => [$polishId, $cjkId],
                ])->execute();

                MigrationRollback::migrate('down');
                $this->assertColumnDefinitions('latin1', 'latin1_swedish_ci');
                $this->assertMetadata($latinId, $latinText, $latinText, $createdAt);
                MigrationRollback::migrate('up');
                $this->assertColumnDefinitions('utf8mb4', 'utf8mb4_unicode_ci');
                $this->assertMetadata($latinId, $latinText, $latinText, $createdAt);
            } finally {
                if ($resourceId !== null) {
                    \Yii::$app->db->createCommand()->delete('resource_metadata', [
                        'resource_id' => $resourceId,
                    ])->execute();
                }
            }
        });
    }

    public function testUpRefusesValuesThatExceedTextByteLimit(FunctionalTester $I)
    {
        MigrationRollback::withTargetDown(self::VERSION, function () {
            $resourceId = null;
            try {
                $this->assertColumnDefinitions('latin1', 'latin1_swedish_ci');
                $resourceId = $this->createResource('up-refusal');
                $createdAt = '2001-02-03 04:05:06';
                $tooLong = str_repeat('é', 32768);
                $metadataId = $this->insertMetadata($resourceId, 'oversized-value', $tooLong, $createdAt);
                $this->assertMigrationHistory(false);

                list($exitCode, $output) = MigrationRollback::runMigration('up');
                Assert::assertNotSame(0, $exitCode, $output);
                Assert::assertStringContainsString(
                    'Cannot widen resource_metadata: metadata_id ' . $metadataId,
                    $output
                );
                $this->assertMigrationHistory(false);
                $this->assertColumnDefinitions('latin1', 'latin1_swedish_ci');
                $this->assertMetadata($metadataId, 'oversized-value', $tooLong, $createdAt);

                \Yii::$app->db->createCommand()->update('resource_metadata', [
                    'field_value' => 'fixed value',
                ], ['metadata_id' => $metadataId])->execute();
                list($exitCode, $output) = MigrationRollback::runMigration('up');
                Assert::assertSame(0, $exitCode, $output);
                $this->assertMigrationHistory(true);
                $this->assertColumnDefinitions('utf8mb4', 'utf8mb4_unicode_ci');
            } finally {
                if ($resourceId !== null) {
                    \Yii::$app->db->createCommand()->delete('resource_metadata', [
                        'resource_id' => $resourceId,
                    ])->execute();
                }
            }
        });
    }

    public function testDownRefusesUnrepresentableFieldName(FunctionalTester $I)
    {
        MigrationRollback::withTargetDown(self::VERSION, function () {
            $resourceId = null;
            try {
                $this->assertColumnDefinitions('latin1', 'latin1_swedish_ci');
                $resourceId = $this->createResource('field-name-refusal');
                MigrationRollback::migrate('up');
                $createdAt = '2001-02-03 04:05:06';
                $fieldName = 'tytuł';
                $metadataId = $this->insertMetadata($resourceId, $fieldName, 'plain value', $createdAt);
                $this->assertMigrationHistory(true);

                list($exitCode, $output) = MigrationRollback::runMigration('down');
                Assert::assertNotSame(0, $exitCode, $output);
                Assert::assertStringContainsString(
                    'Cannot restore resource_metadata to latin1: metadata_id ' . $metadataId,
                    $output
                );
                $this->assertMigrationHistory(true);
                $this->assertColumnDefinitions('utf8mb4', 'utf8mb4_unicode_ci');
                $this->assertMetadata($metadataId, $fieldName, 'plain value', $createdAt);

                \Yii::$app->db->createCommand()->update('resource_metadata', [
                    'field_name' => 'title',
                ], ['metadata_id' => $metadataId])->execute();
                list($exitCode, $output) = MigrationRollback::runMigration('down');
                Assert::assertSame(0, $exitCode, $output);
                $this->assertMigrationHistory(false);
                $this->assertColumnDefinitions('latin1', 'latin1_swedish_ci');
                $this->assertMetadata($metadataId, 'title', 'plain value', $createdAt);
            } finally {
                if ($resourceId !== null) {
                    \Yii::$app->db->createCommand()->delete('resource_metadata', [
                        'resource_id' => $resourceId,
                    ])->execute();
                }
            }
        });
    }

    public function testDownRefusesUnrepresentableFieldValue(FunctionalTester $I)
    {
        MigrationRollback::withTargetDown(self::VERSION, function () {
            $resourceId = null;
            try {
                $this->assertColumnDefinitions('latin1', 'latin1_swedish_ci');
                $resourceId = $this->createResource('field-value-refusal');
                MigrationRollback::migrate('up');
                $createdAt = '2001-02-03 04:05:06';
                $fieldValue = '漢字';
                $metadataId = $this->insertMetadata($resourceId, 'citation', $fieldValue, $createdAt);
                $this->assertMigrationHistory(true);

                list($exitCode, $output) = MigrationRollback::runMigration('down');
                Assert::assertNotSame(0, $exitCode, $output);
                Assert::assertStringContainsString(
                    'Cannot restore resource_metadata to latin1: metadata_id ' . $metadataId,
                    $output
                );
                $this->assertMigrationHistory(true);
                $this->assertColumnDefinitions('utf8mb4', 'utf8mb4_unicode_ci');
                $this->assertMetadata($metadataId, 'citation', $fieldValue, $createdAt);

                \Yii::$app->db->createCommand()->update('resource_metadata', [
                    'field_value' => 'fixed value',
                ], ['metadata_id' => $metadataId])->execute();
                list($exitCode, $output) = MigrationRollback::runMigration('down');
                Assert::assertSame(0, $exitCode, $output);
                $this->assertMigrationHistory(false);
                $this->assertColumnDefinitions('latin1', 'latin1_swedish_ci');
                $this->assertMetadata($metadataId, 'citation', 'fixed value', $createdAt);
            } finally {
                if ($resourceId !== null) {
                    \Yii::$app->db->createCommand()->delete('resource_metadata', [
                        'resource_id' => $resourceId,
                    ])->execute();
                }
            }
        });
    }

    private function createResource($suffix)
    {
        if ($this->fixtures === null) {
            $this->fixtures = new Api116AFixture('test-api134-migration-');
            $this->offering = $this->fixtures->createOffering('one');
        }
        $destination = $this->fixtures->createElectronicDestination(
            $this->offering['offering_id'],
            $suffix
        );
        \Yii::$app->db->createCommand()->delete('resource_metadata', [
            'resource_id' => $destination['resource_id'],
        ])->execute();
        return $destination['resource_id'];
    }

    private function insertMetadata($resourceId, $fieldName, $fieldValue, $createdAt)
    {
        \Yii::$app->db->createCommand()->insert('resource_metadata', [
            'resource_id' => $resourceId,
            'field_name' => $fieldName,
            'field_value' => $fieldValue,
            'created_at' => $createdAt,
        ])->execute();
        return (int)\Yii::$app->db->getLastInsertID();
    }

    private function assertMetadata($metadataId, $fieldName, $fieldValue, $createdAt)
    {
        $row = \Yii::$app->db->createCommand(
            'SELECT metadata_id, field_name, field_value, created_at '
            . 'FROM resource_metadata WHERE metadata_id = :metadata_id',
            [':metadata_id' => $metadataId]
        )->queryOne();
        Assert::assertSame($metadataId, (int)$row['metadata_id']);
        Assert::assertSame($fieldName, $row['field_name']);
        Assert::assertSame($fieldValue, $row['field_value']);
        Assert::assertSame($createdAt, $row['created_at']);
    }

    private function assertColumnDefinitions($charset, $collation)
    {
        $columns = [
            'field_name' => 'varchar(255)',
            'field_value' => 'text',
        ];
        foreach ($columns as $column => $type) {
            $row = \Yii::$app->db->createCommand(
                'SELECT COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME '
                . 'FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() '
                . 'AND TABLE_NAME = "resource_metadata" AND COLUMN_NAME = :column',
                [':column' => $column]
            )->queryOne();
            Assert::assertSame($type, strtolower($row['COLUMN_TYPE']));
            Assert::assertSame('NO', $row['IS_NULLABLE']);
            Assert::assertSame($charset, $row['CHARACTER_SET_NAME']);
            Assert::assertSame($collation, $row['COLLATION_NAME']);
        }
        Assert::assertSame('latin1_swedish_ci', \Yii::$app->db->createCommand(
            'SELECT TABLE_COLLATION FROM information_schema.TABLES '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "resource_metadata"'
        )->queryScalar());
    }

    private function assertMigrationHistory($applied)
    {
        Assert::assertSame($applied ? 1 : 0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM {{%migration}} WHERE [[version]] = :version',
            [':version' => self::VERSION]
        )->queryScalar());
    }
}
