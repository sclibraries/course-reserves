<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';
require_once __DIR__ . '/../_support/Api119A3MutationCommand.php';

use PHPUnit\Framework\Assert;
use app\services\Transactional;

class Api116B3b2aPhysicalMutationCest extends Api116ADestinationRegistryTestBase
{
    private $restore;
    private $originalCommandClass;

    public function _before(FunctionalTester $I)
    {
        $this->restore = Api116B1CommittedConnection::swap();
        Api119A3MutationCommand::clearConfiguration();
        parent::_before($I);
    }

    public function _after(FunctionalTester $I)
    {
        Api119A3MutationCommand::clearConfiguration();
        if ($this->originalCommandClass !== null) {
            \Yii::$app->db->commandClass = $this->originalCommandClass;
        }
        try {
            parent::_after($I);
        } finally {
            call_user_func($this->restore);
        }
    }

    public function electronicOrderRoutesKeepInvalidAndEmptyCollectionResponses(FunctionalTester $I)
    {
        foreach ([
            ['course/update-resource-order', ['courseId' => $this->offering], 500, 'PHP Warning', 2],
            ['offering-link/update-resource-order', ['offering_id' => $this->offering], 400, 'Bad Request', 0],
        ] as $case) {
            list($route, $payload, $status, $name, $code) = $case;
            $payload['resources'] = 'invalid';
            $this->request($I, 'POST', $route, $payload);
            $I->seeResponseCodeIs($status);
            Assert::assertSame([
                'name' => $name,
                'message' => 'Invalid argument supplied for foreach()',
                'code' => $code,
                'status' => $status,
            ], array_intersect_key($this->response($I), array_flip(['name', 'message', 'code', 'status'])));

            $payload['resources'] = [];
            $this->request($I, 'POST', $route, $payload);
            $I->seeResponseCodeIs(200);
            Assert::assertSame(['success' => true], $this->response($I));
        }

        $pointer = $this->fixtures->createElectronicDestination($this->otherOffering, 'reorder-contention');
        $db = \Yii::$app->db;
        $beforeOrder = (string)$db->createCommand(
            'SELECT `order` FROM course_resources WHERE course_resource_id = :id',
            [':id' => $pointer['course_resource_id']]
        )->queryScalar();
        $this->originalCommandClass = $db->commandClass;
        $db->commandClass = Api119A3MutationCommand::class;
        Api119A3MutationCommand::clearConfiguration();
        Api119A3MutationCommand::failNext('/UPDATE `?course_resources`?/i', 3);
        try {
            $this->request($I, 'POST', 'offering-link/update-resource-order', [
                'offering_id' => $this->otherOffering,
                'resources' => [['resource_id' => $pointer['resource_id'], 'order' => 24]],
            ]);
            $I->seeResponseCodeIs(409);
            $contention = $this->response($I);
            Assert::assertSame(['error_code', 'reference'], array_keys($contention));
            Assert::assertSame('item_contention', $contention['error_code']);
            Assert::assertRegExp('/^[A-HJ-NP-Z2-9]{6}$/', $contention['reference']);
            Assert::assertSame(3, Api119A3MutationCommand::matches());
            Assert::assertSame($beforeOrder, (string)$db->createCommand(
                'SELECT `order` FROM course_resources WHERE course_resource_id = :id',
                [':id' => $pointer['course_resource_id']]
            )->queryScalar());
        } finally {
            Api119A3MutationCommand::clearConfiguration();
            $db->commandClass = $this->originalCommandClass;
        }
    }

    public function physicalReorderUsesDatabaseEqualityInRequestOrder(FunctionalTester $I)
    {
        $entry = $this->attachedPhysical('case-order', 'test-ABC');
        $this->request($I, 'POST', 'physical-resource/update-resource-order', [
            'offering_id' => $this->offering,
            'resources' => [
                ['external_resource_id' => 'test-abc', 'order' => 1],
                ['external_resource_id' => 'test-ABC', 'order' => 2],
            ],
        ]);
        $I->seeResponseCodeIs(200);
        Assert::assertSame(['success' => true], $this->response($I));
        Assert::assertSame('2', (string)$this->physicalRow($entry['reference_id'])['order']);
        Assert::assertSame('2', (string)$this->snapshot($entry['item'])['order']);
    }

    public function physicalReorderRollsBackEarlierWritesWhenAnInsertFails(FunctionalTester $I)
    {
        $entry = $this->attachedPhysical('rollback', null);
        $sourceBefore = $this->physicalRow($entry['reference_id']);
        $attachmentBefore = $this->attachmentRows($entry['item'])[0];
        $missingId = 'test-missing-invalid-order';
        $this->request($I, 'POST', 'physical-resource/update-resource-order', [
            'offering_id' => $this->offering,
            'resources' => [
                ['external_resource_id' => $entry['external_id'], 'order' => 1],
                ['external_resource_id' => $missingId, 'order' => 4, 'display_name' => str_repeat('test-', 52)],
            ],
        ]);
        $I->seeResponseCodeIs(500);
        Assert::assertSame($sourceBefore, $this->physicalRow($entry['reference_id']));
        Assert::assertSame($attachmentBefore, $this->attachmentRows($entry['item'])[0]);
        Assert::assertSame(0, $this->physicalCount($missingId));
    }

    public function physicalReorderRefreshesTheStaleSnapshotFromItsSourceRow(FunctionalTester $I)
    {
        $entry = $this->attachedPhysical('snapshot', null);
        $this->seedSnapshot($entry['item'], [
            'order' => '0',
            'display_name' => 'test-stale-physical-title',
            'updated_at' => '2020-01-01 00:00:00',
        ]);
        $this->request($I, 'POST', 'physical-resource/update-resource-order', [
            'offering_id' => $this->offering,
            'resources' => [['external_resource_id' => $entry['external_id'], 'order' => 3]],
        ]);
        $I->seeResponseCodeIs(200);
        $source = $this->physicalRow($entry['reference_id']);
        $snapshot = $this->snapshot($entry['item']);
        $expected = [
            'order' => $source['order'],
            'display_name' => $source['display_name'],
            'updated_at' => $source['updated_at'],
        ];
        $actual = array_intersect_key($snapshot, array_flip(array_keys($expected)));
        ksort($expected);
        ksort($actual);
        Assert::assertSame($expected, $actual);
    }

    public function physicalCreateOrUpdateRefreshesSnapshotAndReturnsTheCurrentRow(FunctionalTester $I)
    {
        $entry = $this->attachedPhysical('upsert', null);
        $this->seedSnapshot($entry['item'], [
            'display_name' => 'test-stale-physical-title',
            'updated_at' => '2020-01-01 00:00:00',
        ]);
        $title = 'test-updated-physical-title';
        $this->request($I, 'POST', 'physical-resource/create-or-update-reference', [
            'external_resource_id' => $entry['external_id'],
            'offering_id' => $this->offering,
            'display_name' => $title,
        ]);
        $I->seeResponseCodeIs(200);
        $source = $this->physicalRow($entry['reference_id']);
        $snapshot = $this->snapshot($entry['item']);
        Assert::assertSame($title, $this->response($I)['display_name']);
        Assert::assertSame($source['updated_at'], $this->response($I)['updated_at']);
        Assert::assertSame([
            'display_name' => $source['display_name'],
            'updated_at' => $source['updated_at'],
        ], array_intersect_key($snapshot, array_flip(['display_name', 'updated_at'])));
    }

    public function physicalReorderReplaysTheWholeWriteAfterAttachmentDeadlock(FunctionalTester $I)
    {
        $entry = $this->attachedPhysical('retry', null);
        $beforeOrder = (string)$this->physicalRow($entry['reference_id'])['order'];
        $rolledBackOrder = null;
        $db = \Yii::$app->db;
        $this->originalCommandClass = $db->commandClass;
        $db->commandClass = Api119A3MutationCommand::class;
        Api119A3MutationCommand::resetQueries();
        Api119A3MutationCommand::failNext('/UPDATE `?publication_attachments`?/i', 1, function () use (
            &$rolledBackOrder,
            $entry
        ) {
            $rolledBackOrder = $this->physicalRow($entry['reference_id'])['order'];
        });

        $this->request($I, 'POST', 'physical-resource/update-resource-order', [
            'offering_id' => $this->offering,
            'resources' => [['external_resource_id' => $entry['external_id'], 'order' => 5]],
        ]);
        $I->seeResponseCodeIs(200);
        Assert::assertSame(['success' => true], $this->response($I));
        Assert::assertSame($beforeOrder, (string)$rolledBackOrder);
        Assert::assertSame(1, Api119A3MutationCommand::matches());
        $queries = Api119A3MutationCommand::queries();
        foreach (['physical_resource_references', 'publication_attachments'] as $table) {
            $updates = array_filter($queries, function ($sql) use ($table) {
                return preg_match('/^UPDATE `?' . $table . '`?\s/i', $sql);
            });
            Assert::assertCount(2, $updates, $table . ' write should replay after rollback.');
        }
        Assert::assertSame('5', (string)$this->physicalRow($entry['reference_id'])['order']);
        Assert::assertSame('5', (string)$this->snapshot($entry['item'])['order']);
    }

    private function attachedPhysical($suffix, $externalId)
    {
        $instanceId = '99999999-9999-4999-8999-99999999116a';
        $item = $this->fixtures->createItem('physical-' . $suffix, $this->offering);
        $this->setIdentity($item, $instanceId);
        $pointer = $this->fixtures->createPhysicalDestination($this->offering, $suffix, $instanceId);
        if ($externalId !== null) {
            \Yii::$app->db->createCommand()->update('physical_resource_references', [
                'external_resource_id' => $externalId,
            ], ['reference_id' => $pointer['physical_reference_id']])->execute();
        }
        $destinationId = $this->insertDestination($pointer);
        $this->success(Transactional::run(function () use ($item, $destinationId) {
            return $this->registry()->attach(Api116AFixture::itemKey($item), $destinationId);
        }));
        $source = $this->physicalRow($pointer['physical_reference_id']);
        return [
            'item' => $item,
            'reference_id' => (int)$pointer['physical_reference_id'],
            'external_id' => $source['external_resource_id'],
        ];
    }

    private function physicalRow($referenceId)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM physical_resource_references WHERE reference_id = :id', [':id' => $referenceId]
        )->queryOne();
    }

    private function physicalCount($externalId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM physical_resource_references '
            . 'WHERE external_resource_id = :id AND offering_id = :offering',
            [':id' => $externalId, ':offering' => $this->offering]
        )->queryScalar();
    }

    private function snapshot(array $item)
    {
        $rows = $this->attachmentRows($item);
        Assert::assertCount(1, $rows);
        return json_decode($rows[0]['attached_snapshot_json'], true);
    }

    private function seedSnapshot(array $item, array $values)
    {
        $attachment = $this->attachmentRows($item)[0];
        $snapshot = array_merge(json_decode($attachment['attached_snapshot_json'], true), $values);
        \Yii::$app->db->createCommand()->update('publication_attachments', [
            'attached_snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_SLASHES),
        ], ['id' => $attachment['id']])->execute();
    }
}
