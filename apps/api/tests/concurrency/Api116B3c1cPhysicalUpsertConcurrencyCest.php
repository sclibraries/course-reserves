<?php

require_once __DIR__ . '/../_support/concurrency/Api116B1ConcurrencyCase.php';

use PHPUnit\Framework\Assert;

/** Proves physical staff upserts serialize on their offering with B1 attachment writers. */
class Api116B3c1cPhysicalUpsertConcurrencyCest extends Api116B1ConcurrencyCase
{
    public function testSameKeyPhysicalUpsertsReturnTheSingleWinner(ConcurrencyTester $I)
    {
        $externalId = 'test-api116b3c1c-create-' . substr(md5(uniqid('', true)), 0, 10);
        $payload = ['data' => [
            'external_resource_id' => $externalId,
            'offering_id' => $this->offering,
            'resource_type' => 'physical',
            'display_name' => 'Synthetic concurrent physical upsert',
        ]];

        $this->pauseUpsertAt('physical-create-a', $payload, 'locked');
        $this->pauseUpsertAt('physical-create-b', $payload, 'discovered');
        $this->releaseIntoBlock('physical-create-b', 'offering', $this->offering);

        $this->supervisor->release('physical-create-a', 'locked', 1);
        $a = $this->supervisor->complete('physical-create-a');
        $b = $this->supervisor->complete('physical-create-b');

        $this->assertStatus($a, 200);
        $this->assertStatus($b, 200);
        Assert::assertSame(
            $a['result']['body']['reference_id'],
            $b['result']['body']['reference_id'],
            'Both upserts must return the row created by the winner.'
        );
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM physical_resource_references '
            . 'WHERE external_resource_id = :external AND offering_id = :offering',
            [':external' => $externalId, ':offering' => $this->offering]
        )->queryScalar());
        $this->assertCourseLockFirst('physical-create-a', $a, [$this->offering]);
        $this->assertCourseLockFirst('physical-create-b', $b, [$this->offering]);
        $this->assertHistory('physical-create-a', [
            'attempt_started:1', 'discovered:1', 'locked:1', 'committed:1',
        ]);
        $this->assertHistory('physical-create-b', [
            'attempt_started:1', 'discovered:1', 'locked:1', 'committed:1',
        ]);
    }

    public function testPhysicalUpsertWaitsForPointerAttachmentOnTheOffering(ConcurrencyTester $I)
    {
        $pointer = $this->electronic('physical-upsert-attach-target', $this->offering);
        $item = $this->item('physical-upsert-attach-item', $this->offering);
        $externalId = 'test-api116b3c1c-attach-' . substr(md5(uniqid('', true)), 0, 10);

        $this->pauseAt('physical-attach-holder', 'attach_by_pointer', [
            'item' => $item,
            'pointer' => $pointer,
        ], 'locked');
        $this->pauseUpsertAt('physical-upsert-writer', ['data' => [
            'external_resource_id' => $externalId,
            'offering_id' => $this->offering,
            'resource_type' => 'physical',
            'display_name' => 'Synthetic physical row after attachment',
        ]], 'discovered');
        $this->releaseIntoBlock('physical-upsert-writer', 'offering', $this->offering);

        $this->supervisor->release('physical-attach-holder', 'locked', 1);
        $attached = $this->supervisor->complete('physical-attach-holder');
        $upserted = $this->supervisor->complete('physical-upsert-writer');

        $this->assertStatus($attached, 200);
        $this->assertStatus($upserted, 200);
        Assert::assertCount(1, $this->attachmentRows($item));
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM physical_resource_references '
            . 'WHERE external_resource_id = :external AND offering_id = :offering',
            [':external' => $externalId, ':offering' => $this->offering]
        )->queryScalar());
        $this->assertCourseLockFirst('physical-upsert-writer', $upserted, [$this->offering]);
        $this->assertHistory('physical-attach-holder', $this->attempt(1, ['dest', 'attach']));
        $this->assertHistory('physical-upsert-writer', [
            'attempt_started:1', 'discovered:1', 'locked:1', 'committed:1',
        ]);
    }

    private function pauseUpsertAt($label, array $payload, $phase)
    {
        try {
            return $this->pauseAt($label, 'physical_upsert', $payload, $phase);
        } catch (\RuntimeException $exception) {
            $history = $this->supervisor->history($label);
            $result = end($history);
            $details = $result && isset($result['error']) ? $result['error'] : 'no worker error frame';
            throw new \RuntimeException($exception->getMessage() . ' (' . $details . ')', 0, $exception);
        }
    }
}
