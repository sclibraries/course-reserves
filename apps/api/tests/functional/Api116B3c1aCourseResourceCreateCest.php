<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api119A3MutationCommand.php';

use PHPUnit\Framework\Assert;

/** Course-resource creation link locking and response-order checks. */
class Api116B3c1aCourseResourceCreateCest extends Api116ADestinationRegistryTestBase
{
    private $restore;
    private $originalUrlManager;
    private $commandClass;
    private $createdResourceName;
    private $casePrefix;
    private $folderId;
    private $materialTypeId;

    public function _before(FunctionalTester $I)
    {
        $this->restore = Api116B1CommittedConnection::swap();
        parent::_before($I);
        $this->originalUrlManager = $this->useProductionRouter();
        $this->commandClass = \Yii::$app->db->commandClass;
        \Yii::$app->db->commandClass = Api119A3MutationCommand::class;
        Api119A3MutationCommand::clearConfiguration();
    }

    public function _after(FunctionalTester $I)
    {
        Api119A3MutationCommand::clearConfiguration();
        \Yii::$app->db->commandClass = $this->commandClass;
        try {
            if ($this->createdResourceName !== null) {
                $resourceId = \Yii::$app->db->createCommand(
                    'SELECT resource_id FROM resources WHERE name = :name', [':name' => $this->createdResourceName]
                )->queryScalar();
                if ($resourceId !== false) {
                    foreach (['resource_links', 'resource_metadata', 'course_resources'] as $table) {
                        \Yii::$app->db->createCommand()->delete($table, ['resource_id' => $resourceId])->execute();
                    }
                    \Yii::$app->db->createCommand()->delete('resources', ['resource_id' => $resourceId])->execute();
                }
            }
            if ($this->folderId) {
                \Yii::$app->db->createCommand()->delete('folders', ['folder_id' => $this->folderId])->execute();
            }
            if ($this->materialTypeId) {
                \Yii::$app->db->createCommand()->delete('material_types', [
                    'material_type_id' => $this->materialTypeId,
                ])->execute();
            }
            parent::_after($I);
        } finally {
            $this->restoreProductionRouter($this->originalUrlManager);
            call_user_func($this->restore);
        }
    }

    public function courseResourceLinksUseLockedValidationAndDisplayOrder(FunctionalTester $I)
    {
        $offering = \Yii::$app->db->createCommand(
            'SELECT course_id, folio_course_id FROM course_offerings WHERE offering_id = :id',
            [':id' => $this->offering]
        )->queryOne();
        $db = \Yii::$app->db;
        $this->casePrefix = 'test-api116b3c1a-' . substr(md5(uniqid('', true)), 0, 8) . '-';
        $db->createCommand()->insert('folders', ['name' => $this->casePrefix . 'folder'])->execute();
        $this->folderId = (int)$db->getLastInsertID();
        $db->createCommand()->insert('material_types', ['name' => $this->casePrefix . 'material'])->execute();
        $this->materialTypeId = (int)$db->getLastInsertID();
        $this->createdResourceName = $this->casePrefix . 'create-links';
        $links = [
            1 => ['url' => 'https://example.test/' . $this->casePrefix . 'link-second', 'title' => 'Second display'],
            0 => ['url' => 'https://example.test/' . $this->casePrefix . 'link-first', 'title' => 'First display'],
        ];
        Api119A3MutationCommand::resetQueries();
        Api119A3MutationCommand::failNext(
            '/SELECT "new" AS kind, item\.id, item\.submission_id '
            . 'FROM submission_new_resources item WHERE item\.source_resource_id =/i',
            2
        );

        $this->request($I, 'POST', 'course/create-resource', [
            'courseId' => (int)$offering['course_id'],
            'offering_id' => $this->offering,
            'title' => $this->createdResourceName,
            'link' => 'https://example.test/' . $this->casePrefix . 'primary',
            'folder' => $this->folderId,
            'material_type_id' => $this->materialTypeId,
            'folioData' => ['courseListingId' => $offering['folio_course_id']],
            'links' => $links,
        ]);

        $I->seeResponseCodeIs(200);
        Assert::assertSame(2, Api119A3MutationCommand::matches());
        $this->assertLinkValidationOrderPerAttempt(Api119A3MutationCommand::queries());
        $body = $this->response($I);
        Assert::assertSame(['First display', 'Second display'], array_column($body['resource']['links'], 'title'));
        Assert::assertSame(['Second display', 'First display'], array_column($body['links'], 'title'));
    }

    private function assertLinkValidationOrderPerAttempt(array $queries)
    {
        $starts = [];
        foreach ($queries as $index => $sql) {
            if (preg_match(
                '/FROM `?course_offerings`? WHERE `?offering_id`? IN \([^)]*\) '
                . 'ORDER BY `?offering_id`? FOR UPDATE/i',
                $sql
            )) {
                $starts[] = $index;
            }
        }
        Assert::assertCount(2, $starts, 'Both create attempts must lock their offering.');
        $starts[] = count($queries);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $trace = array_slice($queries, $starts[$attempt], $starts[$attempt + 1] - $starts[$attempt]);
            $checks = [];
            $inserts = [];
            $referenceChecks = [];
            foreach ($trace as $index => $sql) {
                if (preg_match('/SELECT `?resource_id`? FROM `?resources`?.*FOR UPDATE/i', $sql)) {
                    $checks[] = $index;
                }
                if (preg_match('/FROM `?folders`?.*FOR UPDATE/i', $sql)
                    || preg_match('/FROM `?material_types`?.*FOR UPDATE/i', $sql)) {
                    $referenceChecks[] = $index;
                }
                if (preg_match('/^\s*INSERT\s+INTO\s+`?resource_links`?/i', $sql)) {
                    $inserts[] = $index;
                }
            }
            Assert::assertCount(2, $checks, 'Each link needs a locking resource existence check.');
            Assert::assertCount(2, $referenceChecks, 'Folder and material type checks must use locking reads.');
            Assert::assertCount(2, $inserts, 'Each attempt should insert both links.');
            foreach ($referenceChecks as $check) {
                Assert::assertGreaterThan(0, $check, 'Reference validation must follow the offering lock.');
            }
            foreach ($inserts as $index => $insert) {
                Assert::assertLessThan($insert, $checks[$index], 'Link validation must precede its insert.');
            }
        }
    }
}
