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

    protected function syntheticToken($role, $issuedAt, $expiresAt, $usernamePrefix, $id)
    {
        return \Firebase\JWT\JWT::encode([
            'iat' => $issuedAt,
            'exp' => $expiresAt,
            'username' => $usernamePrefix . $role,
            'role' => $role,
            'id' => $id,
        ], getenv('JWT_SECRET_KEY'), 'HS256');
    }

    protected function syntheticUuid()
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    protected function useProductionRouter()
    {
        $originalUrlManager = \Yii::$app->get('urlManager');
        $config = require codecept_root_dir('config/web.php');
        $urlManager = $config['components']['urlManager'];
        $urlManager['class'] = \yii\web\UrlManager::class;
        \Yii::$app->set('urlManager', $urlManager);
        \Yii::$app->urlManager->showScriptName = false;
        return $originalUrlManager;
    }

    protected function restoreProductionRouter($originalUrlManager)
    {
        if ($originalUrlManager !== null) {
            \Yii::$app->set('urlManager', $originalUrlManager);
        }
    }

    protected function publicationRegistryCounts()
    {
        $counts = [];
        foreach ([
            'publication_destinations', 'publication_attachments', 'submission_publication_state', 'workflow_events',
        ] as $table) {
            $counts[$table] = (int)\Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM `' . $table . '`'
            )->queryScalar();
        }
        return $counts;
    }
}
