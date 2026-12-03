<?php

require_once __DIR__ . '/../_support/Api116AFixture.php';

use PHPUnit\Framework\Assert;

/** Published submissions cannot accept faculty edits to assigned pages. */
class Api105FacultyPublishedEditCest extends BaseFunctionalCest
{
    private $destinationFixtures;
    private $uuid;
    private $submissionId;
    private $itemId;
    private $destinationId;
    private $token;

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $db = \Yii::$app->db;
        $this->destinationFixtures = new Api116AFixture('test-api105-faculty-edit-');
        $offeringId = $this->destinationFixtures->createOffering('published-edit');
        $item = $this->destinationFixtures->createItem('published-edit', $offeringId);
        $this->uuid = $item['uuid'];
        $this->submissionId = $item['submission_id'];
        $this->itemId = $item['id'];
        $materialTypeId = (int)$db->createCommand(
            'SELECT material_type_id FROM material_types WHERE name = "article" LIMIT 1'
        )->queryScalar();
        $db->createCommand()->update('submission_new_resources', [
            'material_type_id' => $materialTypeId,
        ], ['id' => $this->itemId])->execute();
        $destination = $this->destinationFixtures->createElectronicDestination($offeringId, 'published-edit');
        $this->destinationFixtures->setMarkers($item, [
            'materialized_resource_id' => $destination['resource_id'],
            'materialized_course_resource_id' => $destination['course_resource_id'],
            'materialized_by_staff_id' => 'test-api105-staff',
            'materialized_at' => '2026-10-01 12:00:00',
        ]);

        $db->createCommand()->insert('publication_destinations', [
            'destination_kind' => 'electronic',
            'course_resource_id' => $destination['course_resource_id'],
            'offering_id' => $offeringId,
            'origin_offering_id' => $offeringId,
            'ownership_source' => 'none',
        ])->execute();
        $this->destinationId = (int)$db->getLastInsertID();
        $db->createCommand()->insert('publication_attachments', [
            'destination_id' => $this->destinationId,
            'item_kind' => 'new',
            'item_id' => $this->itemId,
            'attached_snapshot_json' => '{"destination_kind":"electronic","name":"Synthetic published destination"}',
            'live' => 1,
        ])->execute();

        $staffActor = ['username' => 'test-api105-ready-staff', 'role' => 'staff'];
        $claim = (new \app\services\ItemClaimService())->claim('new', $this->itemId, $staffActor);
        Assert::assertSame(200, $claim['status']);
        $ready = (new \app\services\SubmissionPublicationStateService())->markReady(
            'new', $this->itemId, $staffActor, 'Synthetic API-105 ready item'
        );
        Assert::assertSame(200, $ready['status']);
        $db->createCommand()->update('submission_publication_state', [
            'state' => 'published',
            'published_revision' => 1,
        ], ['item_kind' => 'new', 'item_id' => $this->itemId])->execute();

        $state = $this->publicationState();
        Assert::assertSame('published', $state['state']);
        Assert::assertSame('1', $state['published_revision']);
        $lockedAt = $db->createCommand(
            'SELECT locked_for_faculty_at FROM submission_new_resources WHERE id = :id',
            [':id' => $this->itemId]
        )->queryScalar();
        Assert::assertNotEmpty($lockedAt);
        Assert::assertSame(1, (int)$db->createCommand(
            'SELECT COUNT(*) FROM publication_attachments WHERE destination_id = :id AND live = 1',
            [':id' => $this->destinationId]
        )->queryScalar());

        $owner = 'test-api105-faculty-edit-faculty';
        $this->token = \Firebase\JWT\JWT::encode([
            'iat' => time() - 1,
            'exp' => time() + 3600,
            'username' => $owner,
            'role' => 'faculty',
            'id' => 0,
            'full_name' => 'Synthetic Faculty',
            'email' => $owner . '@example.test',
            'institution' => 'SM',
            'internal_id' => '999105001',
        ], getenv('JWT_SECRET_KEY'), 'HS256');
    }

    public function assignedPagesEditIsRefusedForThePublishedItem(FunctionalTester $I)
    {
        $before = [
            'item' => $this->destinationFixtures->itemRow(['kind' => 'new', 'id' => $this->itemId]),
            'state' => $this->publicationState(),
            'destination' => \Yii::$app->db->createCommand(
                'SELECT * FROM publication_destinations WHERE id = :id', [':id' => $this->destinationId]
            )->queryOne(),
            'attachment' => \Yii::$app->db->createCommand(
                'SELECT * FROM publication_attachments WHERE destination_id = :id',
                [':id' => $this->destinationId]
            )->queryOne(),
        ];
        $title = json_decode($before['item']['resource_data'], true)['title'];
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendJsonRequest('PUT', 'faculty-submission/update', [
            'format' => 'faculty-save-operations-v1',
            'operations' => [[
                'op' => 'change_item',
                'kind' => 'new',
                'id' => $this->itemId,
                'changes' => ['assignedPages' => '44-46'],
            ]],
        ], ['id' => $this->uuid]);
        $I->seeResponseCodeIs(409);
        $body = $I->grabJsonResponse();
        Assert::assertSame([
            'error_code' => 'item_locked',
            'message' => 'Some items can no longer be changed.',
            'reference' => $body['reference'],
            'conflicts' => [[
                'kind' => 'new', 'id' => $this->itemId, 'title' => $title,
                'reason' => 'edit', 'lock' => 'published',
            ]],
            'folder_conflicts' => [],
        ], $body);
        Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $body['reference']));
        Assert::assertSame($before['item'], $this->destinationFixtures->itemRow([
            'kind' => 'new', 'id' => $this->itemId,
        ]));
        Assert::assertSame($before['state'], $this->publicationState());
        Assert::assertSame($before['destination'], \Yii::$app->db->createCommand(
            'SELECT * FROM publication_destinations WHERE id = :id', [':id' => $this->destinationId]
        )->queryOne());
        Assert::assertSame($before['attachment'], \Yii::$app->db->createCommand(
            'SELECT * FROM publication_attachments WHERE destination_id = :id',
            [':id' => $this->destinationId]
        )->queryOne());

        $I->sendJsonRequest('GET', 'workflow-publication/state', [], [
            'kind' => 'new', 'id' => $this->itemId,
        ]);
        $I->seeResponseCodeIs(403);
    }

    public function _after(FunctionalTester $I)
    {
        if ($this->destinationFixtures) {
            $this->destinationFixtures->cleanup();
        }
    }

    private function publicationState()
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM submission_publication_state WHERE item_kind = "new" AND item_id = :id',
            [':id' => $this->itemId]
        )->queryOne();
    }
}
