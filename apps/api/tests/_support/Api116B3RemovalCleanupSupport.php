<?php

use PHPUnit\Framework\Assert;
use app\services\ItemContention;
use app\services\PhysicalReferenceCleanupService;
use app\services\PublicationDestinationRestartRequired;

trait Api116B3RemovalCleanupSupport
{
    protected function assertPhysicalCleanupErrorResponses(FunctionalTester $I)
    {
        $service = new class {
            public $exception;

            public function cleanup($offeringId, array $ids, array $actor)
            {
                throw $this->exception;
            }
        };
        $originalLogger = \Yii::getLogger();
        $logger = new \yii\log\Logger();
        $logger->flushInterval = 0;
        \Yii::setLogger($logger);
        \Yii::$container->set(PhysicalReferenceCleanupService::class, function () use ($service) {
            return $service;
        });
        try {
            $service->exception = new ItemContention('A2B3C4');
            $this->request($I, 'POST', 'physical-resource/cleanup-references', [
                'offering_id' => $this->offering, 'folio_resource_ids' => ['999116001'],
            ]);
            $I->seeResponseCodeIs(409);
            Assert::assertSame([
                'error_code' => 'item_contention', 'reference' => 'A2B3C4',
            ], $this->response($I));

            $service->exception = new PublicationDestinationRestartRequired(
                'Destination operation must restart.',
                0,
                new \yii\db\Exception('Synthetic lock wait timeout', [
                    'HY000', 1205, 'Synthetic lock wait timeout',
                ])
            );
            $this->request($I, 'POST', 'physical-resource/cleanup-references', [
                'offering_id' => $this->offering, 'folio_resource_ids' => ['999116001'],
            ]);
            $I->seeResponseCodeIs(500);
            $body = $this->response($I);
            $keys = ['name', 'message', 'code', 'status'];
            if (YII_DEBUG) {
                $keys = array_merge($keys, ['type', 'file', 'line', 'stack-trace']);
            }
            Assert::assertSame($keys, array_keys($body));
            Assert::assertSame('Internal Server Error', $body['name']);
            Assert::assertSame('Failed to cleanup physical resource references', $body['message']);
            Assert::assertSame(0, $body['code']);
            Assert::assertSame(500, $body['status']);

            $messages = array_map(function ($entry) {
                return $entry[0];
            }, $logger->messages);
            $log = implode("\n", $messages);
            Assert::assertTrue(strpos($log, PublicationDestinationRestartRequired::class) !== false);
            Assert::assertTrue(strpos($log, 'yii\\db\\Exception mysql_code=1205') !== false);
            Assert::assertTrue(strpos($log, 'Synthetic lock wait timeout') !== false);
        } finally {
            \Yii::$container->clear(PhysicalReferenceCleanupService::class);
            \Yii::setLogger($originalLogger);
        }
    }
}
