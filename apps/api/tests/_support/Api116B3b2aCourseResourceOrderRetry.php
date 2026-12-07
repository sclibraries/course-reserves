<?php

use PHPUnit\Framework\Assert;
use app\services\PublicationDestinationRegistry;

trait Api116B3b2aCourseResourceOrderRetry
{
    private function assertCourseResourceOrderRetry(FunctionalTester $I)
    {
        $this->destinationFixture = new Api116AFixture($this->prefix);
        $offeringId = $this->destinationFixture->createOffering('course-order-retry');
        $owner = $this->destinationFixture->createItem('course-order-owner', $offeringId);
        $attached = $this->destinationFixture->createItem('course-order-attached', $offeringId);
        $pointer = $this->destinationFixture->createElectronicDestination($offeringId, 'course-order-retry');
        $registry = new PublicationDestinationRegistry();
        $registered = $registry->registerOwned(Api116AFixture::itemKey($owner), $pointer);
        $destinationId = (int)$registered['body']['destination']['id'];
        $this->destinationFixture->trackDestination($destinationId);
        $registry->attach(Api116AFixture::itemKey($attached), $destinationId);

        $readOrder = function () use ($pointer) {
            return \Yii::$app->db->createCommand(
                'SELECT `order` FROM course_resources WHERE course_resource_id = :id',
                [':id' => $pointer['course_resource_id']]
            )->queryScalar();
        };
        $beforeOrder = (string)$readOrder();
        $rolledBackOrder = null;
        Api119A3MutationCommand::resetQueries();
        Api119A3MutationCommand::failNext(
            '/UPDATE `?publication_attachments`?/i',
            1,
            function () use (&$rolledBackOrder, $readOrder) {
                $rolledBackOrder = $readOrder();
            }
        );
        $this->request($I, 'POST', 'course/update-resource-order', [
            'courseId' => $offeringId,
            'resources' => [['course_resource_id' => $pointer['course_resource_id'], 'order' => 6]],
        ], 'staff');
        $I->seeResponseCodeIs(200);
        Assert::assertSame(['success' => true], $this->response($I));
        Assert::assertSame(1, Api119A3MutationCommand::matches());
        Assert::assertSame($beforeOrder, (string)$rolledBackOrder, 'Attempt one order update must roll back.');
        Assert::assertSame('6', (string)$readOrder());
        $queries = Api119A3MutationCommand::queries();
        foreach (['course_resources', 'publication_attachments'] as $table) {
            Assert::assertCount(2, array_filter($queries, function ($sql) use ($table) {
                return preg_match('/^UPDATE `?' . $table . '`?\s/i', $sql);
            }), $table . ' write should replay as attempt two.');
        }
        $snapshot = \Yii::$app->db->createCommand(
            'SELECT attached_snapshot_json FROM publication_attachments '
            . 'WHERE destination_id = :destination_id AND item_kind = :kind AND item_id = :item_id',
            [':destination_id' => $destinationId, ':kind' => $attached['kind'], ':item_id' => $attached['id']]
        )->queryScalar();
        Assert::assertSame('6', (string)json_decode($snapshot, true)['order']);
        Api119A3MutationCommand::clearConfiguration();
    }
}
