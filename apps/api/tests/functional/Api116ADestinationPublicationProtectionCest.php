<?php

use PHPUnit\Framework\Assert;
use app\services\Transactional;

class Api116ADestinationPublicationProtectionCest extends Api116ADestinationRegistryTestBase
{
    private $originalUrlManager;

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->originalUrlManager = \Yii::$app->get('urlManager');
        $webConfig = require codecept_root_dir('config/web.php');
        $urlManagerConfig = $webConfig['components']['urlManager'];
        $urlManagerConfig['class'] = \yii\web\UrlManager::class;
        \Yii::$app->set('urlManager', $urlManagerConfig);
        \Yii::$app->urlManager->showScriptName = false;
    }

    public function _after(FunctionalTester $I)
    {
        try {
            parent::_after($I);
        } finally {
            if ($this->originalUrlManager !== null) {
                \Yii::$app->set('urlManager', $this->originalUrlManager);
                $this->originalUrlManager = null;
            }
        }
    }

    public function testProtectionReadinessGateStillReportsPublicationUnavailable(FunctionalTester $I)
    {
        $itemId = (int)$this->owner['id'];
        $this->claim($I, 'new', $itemId);
        $this->request($I, 'POST', 'workflow-publication/ready', [
            'reason' => 'Synthetic API-116A publication remains disabled',
        ], ['kind' => 'new', 'id' => $itemId]);
        $I->seeResponseCodeIs(200);
        $publication = $this->response($I)['publication'];
        Assert::assertFalse($publication['actions']['can_publish']);
        Assert::assertContains('publication_not_available_yet', $publication['actions']['blockers']);
        $this->assertNoRegistryRowsForItem($this->owner);
    }

    public function testProtectionPublicationRemainsDisabledOnTheFrontendCalledUrl(FunctionalTester $I)
    {
        $itemId = (int)$this->owner['id'];
        $this->fixtures->setMarkers($this->owner, [
            'materialized_resource_id' => null,
            'materialized_course_resource_id' => null,
            'materialized_physical_reference_id' => null,
            'materialized_at' => null,
        ]);
        Assert::assertSame(200, $I->sendApiRequest(
            'POST',
            '/submission-workflow/item/' . $itemId . '/claim',
            $this->staffToken
        ));

        $status = $I->sendApiRequest(
            'POST',
            '/submission-workflow/item/' . $itemId . '/complete-processing',
            $this->staffToken
        );
        Assert::assertSame(409, $status);
        Assert::assertSame('publication_not_available_yet', $this->response($I)['error_code']);
        $this->assertNoRegistryRowsForItem($this->owner);
    }

    public function testLinkResourceFailureLeavesAnAttachedDestinationUntouched(FunctionalTester $I)
    {
        list($pointer, $destinationId) = $this->createAttachedDestination('link-resource');
        $this->insertPublicationState($this->owner);
        $this->insertPublicationState($this->attached);
        $entryBefore = $this->courseResourceRow($pointer['course_resource_id']);
        $destinationBefore = $this->destinationRow($destinationId);
        $attachmentsBefore = $this->attachmentsForDestination($destinationId);
        $ownerBefore = $this->fixtures->itemRow($this->owner);
        $attachedBefore = $this->fixtures->itemRow($this->attached);
        $ownerStateBefore = $this->stateRow($this->owner);
        $attachedStateBefore = $this->stateRow($this->attached);
        $countsBefore = $this->tableCounts([
            'course_resources', 'publication_destinations', 'publication_attachments',
        ]);
        $courseId = \Yii::$app->db->createCommand(
            'SELECT course_id FROM course_offerings WHERE offering_id = :id', [':id' => $this->offering]
        )->queryScalar();

        try {
            $this->request($I, 'POST', 'course/link-resource', [
                'courseId' => $courseId,
                'resourceId' => $pointer['resource_id'],
            ]);
            Assert::fail('The legacy link-resource route should fail before inserting.');
        } catch (\yii\db\Exception $exception) {
            Assert::assertStringContainsString("Unknown column 'course_id'", $exception->getMessage());
        }

        Assert::assertSame($countsBefore, $this->tableCounts([
            'course_resources', 'publication_destinations', 'publication_attachments',
        ]));
        Assert::assertSame($entryBefore, $this->courseResourceRow($pointer['course_resource_id']));
        Assert::assertSame($destinationBefore, $this->destinationRow($destinationId));
        Assert::assertSame($attachmentsBefore, $this->attachmentsForDestination($destinationId));
        Assert::assertSame($ownerBefore, $this->fixtures->itemRow($this->owner));
        Assert::assertSame($attachedBefore, $this->fixtures->itemRow($this->attached));
        Assert::assertSame($ownerStateBefore, $this->stateRow($this->owner));
        Assert::assertSame($attachedStateBefore, $this->stateRow($this->attached));
    }

    public function testOfferingLinkDeleteLeavesItsAttachedDestinationUntouched(FunctionalTester $I)
    {
        list($pointer, $destinationId) = $this->createAttachedDestination('offering-link-delete');
        $db = \Yii::$app->db;
        $db->createCommand()->insert('offering_links', [
            'offering_id' => $this->offering, 'linked_offering_id' => $this->otherOffering,
        ])->execute();
        $linkId = (int)$db->getLastInsertID();
        $db->createCommand()->insert('offering_links', [
            'offering_id' => $this->otherOffering, 'linked_offering_id' => $this->offering,
        ])->execute();
        $this->insertPublicationState($this->owner);
        $this->insertPublicationState($this->attached);
        $entryBefore = $this->courseResourceRow($pointer['course_resource_id']);
        $destinationBefore = $this->destinationRow($destinationId);
        $attachmentsBefore = $this->attachmentsForDestination($destinationId);
        $ownerBefore = $this->fixtures->itemRow($this->owner);
        $attachedBefore = $this->fixtures->itemRow($this->attached);
        $ownerStateBefore = $this->stateRow($this->owner);
        $attachedStateBefore = $this->stateRow($this->attached);

        $this->request($I, 'DELETE', 'offering-link/delete', [], ['id' => $linkId]);
        $I->seeResponseCodeIs(204);

        Assert::assertSame([], $db->createCommand(
            'SELECT * FROM offering_links WHERE (offering_id = :one AND linked_offering_id = :two) '
            . 'OR (offering_id = :two AND linked_offering_id = :one)',
            [':one' => $this->offering, ':two' => $this->otherOffering]
        )->queryAll());
        Assert::assertSame($entryBefore, $this->courseResourceRow($pointer['course_resource_id']));
        Assert::assertSame($destinationBefore, $this->destinationRow($destinationId));
        Assert::assertSame($attachmentsBefore, $this->attachmentsForDestination($destinationId));
        Assert::assertSame($ownerBefore, $this->fixtures->itemRow($this->owner));
        Assert::assertSame($attachedBefore, $this->fixtures->itemRow($this->attached));
        Assert::assertSame($ownerStateBefore, $this->stateRow($this->owner));
        Assert::assertSame($attachedStateBefore, $this->stateRow($this->attached));
    }

    public function testReleasingClaimOnOwnerLeavesOwnershipAndAttachmentsUntouched(FunctionalTester $I)
    {
        list(, $destinationId) = $this->createAttachedDestination('claim-release');
        $this->insertPublicationState($this->owner);
        $this->insertPublicationState($this->attached);
        $this->request($I, 'POST', 'workflow/item/new/' . $this->owner['id'] . '/claim', []);
        $I->seeResponseCodeIs(200);
        $destinationBefore = $this->destinationRow($destinationId);
        $attachmentsBefore = $this->attachmentsForDestination($destinationId);
        $ownerStateBefore = $this->stateRow($this->owner);
        $attachedStateBefore = $this->stateRow($this->attached);
        $ownerStatusBefore = $this->fixtures->itemRow($this->owner)['item_status'];
        $attachedStatusBefore = $this->fixtures->itemRow($this->attached)['item_status'];

        $this->request($I, 'POST', 'workflow/item/new/' . $this->owner['id'] . '/release', [
            'reason' => 'Synthetic destination owner claim release',
        ], ['kind' => 'new', 'id' => $this->owner['id']]);
        $I->seeResponseCodeIs(200);

        Assert::assertSame($destinationBefore, $this->destinationRow($destinationId));
        Assert::assertSame($attachmentsBefore, $this->attachmentsForDestination($destinationId));
        Assert::assertSame($ownerStateBefore, $this->stateRow($this->owner));
        Assert::assertSame($attachedStateBefore, $this->stateRow($this->attached));
        Assert::assertSame($ownerStatusBefore, $this->fixtures->itemRow($this->owner)['item_status']);
        Assert::assertSame($attachedStatusBefore, $this->fixtures->itemRow($this->attached)['item_status']);
    }

    private function createAttachedDestination($suffix)
    {
        $pointer = $this->registerOwner($suffix);
        $destinationId = $this->destinationIdForCourseResource($pointer['course_resource_id']);
        $this->success(Transactional::run(function () use ($destinationId) {
            return $this->registry()->attach(Api116AFixture::itemKey($this->attached), $destinationId);
        }));
        return [$pointer, $destinationId];
    }

    private function courseResourceRow($id)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM course_resources WHERE course_resource_id = :id', [':id' => $id]
        )->queryOne();
    }

    private function attachmentsForDestination($id)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM publication_attachments WHERE destination_id = :id ORDER BY id', [':id' => $id]
        )->queryAll();
    }

    private function tableCounts(array $tables)
    {
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = (int)\Yii::$app->db->createCommand('SELECT COUNT(*) FROM ' . $table)->queryScalar();
        }
        return $counts;
    }
}
