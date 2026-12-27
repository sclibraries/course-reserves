<?php

use PHPUnit\Framework\Assert;

/** Runs a migration test with its target and newer applied migrations rolled back. */
class MigrationRollback
{
    public static function withTargetDown($targetVersion, callable $test)
    {
        $versions = self::appliedVersionsFrom($targetVersion);
        $rolledBack = [];
        try {
            foreach ($versions as $version) {
                $rolledBack[] = $version;
                self::migrate('down');
                Assert::assertFalse(self::isApplied($version), 'Migration was not rolled back: ' . $version);
            }
            return call_user_func($test);
        } finally {
            try {
                foreach (array_reverse($rolledBack) as $version) {
                    if (!self::isApplied($version)) {
                        self::migrate('up');
                        Assert::assertTrue(self::isApplied($version), 'Migration was not restored: ' . $version);
                    }
                }
            } finally {
                \Yii::$app->db->schema->refresh();
            }
        }
    }

    public static function migrate($direction)
    {
        list($exitCode, $output) = self::runMigration($direction);
        Assert::assertSame(0, $exitCode, $output);
        return $output;
    }

    public static function runMigration($direction)
    {
        $db = \Yii::$app->db;
        if ($db->isActive) {
            $transaction = $db->getTransaction();
            if ($transaction !== null && $transaction->isActive) {
                $transaction->commit();
            }
            $db->close();
        }

        $output = [];
        $exitCode = 0;
        $phpCommand = self::phpCommand();
        exec('cd /app && ' . $phpCommand . ' yii migrate/' . $direction . ' 1 --interactive=0 2>&1', $output, $exitCode);
        return [$exitCode, implode("\n", $output)];
    }

    public static function addColumn($tableName, $columnName, $type)
    {
        $db = \Yii::$app->db;
        if ($db->isActive) {
            $transaction = $db->getTransaction();
            if ($transaction !== null && $transaction->isActive) {
                $transaction->commit();
            }
            $db->close();
        }

        $code = 'define("YII_ENV", "test");'
            . 'require "config/environment.php";'
            . 'require "vendor/autoload.php";'
            . 'require "vendor/yiisoft/yii2/Yii.php";'
            . '$config = yii\\helpers\\ArrayHelper::merge('
            . 'require "config/console.php", '
            . '["components" => ["db" => require "config/test_db.php"]]);'
            . '$application = new yii\\console\\Application($config);'
            . '$application->db->createCommand()->addColumn('
            . var_export($tableName, true) . ', '
            . var_export($columnName, true) . ', '
            . var_export($type, true) . ')->execute();';

        if (Cx037DeprecationGuard::enabled()) {
            $code = 'require ' . var_export(__DIR__ . '/deprecation-handler.php', true) . ';' . $code;
        }

        $output = [];
        $exitCode = 0;
        exec('cd /app && ' . self::phpCommand() . ' -r ' . escapeshellarg($code) . ' 2>&1', $output, $exitCode);
        Assert::assertSame(0, $exitCode, implode("\n", $output));
        return implode("\n", $output);
    }

    private static function phpCommand()
    {
        $command = 'php';
        if (Cx037DeprecationGuard::enabled()) {
            $command = 'API_TEST_DEPRECATIONS_CHILD=1 ' . $command
                . ' -d auto_prepend_file=' . escapeshellarg(__DIR__ . '/deprecation-handler.php');
        }

        return $command;
    }

    private static function appliedVersionsFrom($targetVersion)
    {
        $versions = \Yii::$app->db->createCommand(
            'SELECT [[version]] FROM {{%migration}} ORDER BY [[version]] DESC'
        )->queryColumn();
        $versions = array_values(array_filter($versions, function ($version) use ($targetVersion) {
            return strcmp($version, $targetVersion) >= 0;
        }));
        Assert::assertContains($targetVersion, $versions, 'Target migration must be applied by test-stack setup.');
        return $versions;
    }

    private static function isApplied($version)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM {{%migration}} WHERE [[version]] = :version',
            [':version' => $version]
        )->queryScalar() === 1;
    }
}
