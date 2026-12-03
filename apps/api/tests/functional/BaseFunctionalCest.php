<?php

require_once __DIR__ . '/../_support/TestSubmissionFixture.php';

/**
 * BaseFunctionalCest.php
 *
 * Shared setup for all functional Cest classes.
 * The test DB connection is configured by config/test_db.php.
 *
 * Usage:
 *   class MyCest extends BaseFunctionalCest { ... }
 *   // Call parent::_before($I) first if you need to add more setup.
 */
class BaseFunctionalCest
{
    protected function savePayload(array $operations, ?array $submission = null)
    {
        $payload = ['format' => 'faculty-save-operations-v1', 'operations' => $operations];
        if ($submission !== null) {
            $payload['submission'] = $submission;
        }
        return $payload;
    }

    protected function assertPayloadFormatError(FunctionalTester $I, ?array $body = null)
    {
        $I->seeResponseCodeIs(422);
        $body = $body ?: $I->grabJsonResponse();
        \PHPUnit\Framework\Assert::assertSame([
            'error_code' => 'payload_format',
            'message' => 'The save request is invalid.',
            'reference' => $body['reference'],
        ], $body);
        \PHPUnit\Framework\Assert::assertSame(1, preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $body['reference']));
        return $body;
    }

    /**
     * Disable the index.php URL prefix for clean route assertions.
     */
    public function _before(FunctionalTester $I)
    {
        \Yii::$app->urlManager->showScriptName = false;
    }
}
