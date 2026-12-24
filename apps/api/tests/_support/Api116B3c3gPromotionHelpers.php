<?php

require_once __DIR__ . '/Api116B1CommittedConnection.php';

class Api116B3c3gPromotionFolioService
{
    public static $termCallLevels = [];
    private static $deleteRosterOnCall = null;
    private static $rosterRowToDelete = null;

    public static function resetTermCalls()
    {
        self::$termCallLevels = [];
        self::$deleteRosterOnCall = null;
        self::$rosterRowToDelete = null;
    }

    public static function deleteRosterOnCall($callNumber, array $row)
    {
        self::$deleteRosterOnCall = (int)$callNumber;
        self::$rosterRowToDelete = $row;
    }

    public function searchTerms()
    {
        self::$termCallLevels[] = Api116B1CommittedConnection::level();
        if (self::$deleteRosterOnCall === count(self::$termCallLevels)) {
            \Yii::$app->db->createCommand()->delete('course_assignments', self::$rosterRowToDelete)->execute();
            self::$deleteRosterOnCall = null;
            self::$rosterRowToDelete = null;
        }

        return [[
            'id' => 'synthetic-api116b3c3g-term',
            'name' => 'Synthetic API-116B3c3g term',
            'startDate' => '2099-01-01',
            'endDate' => '2099-12-31',
        ]];
    }
}

trait Api116B3c3gPromotionTestSupport
{
    private function addRosterRow($period, $courseId, $smithId)
    {
        $row = [
            'academic_period' => $period,
            'course_id' => $courseId,
            'smith_id' => $smithId,
        ];
        \Yii::$app->db->createCommand()->insert('course_assignments', array_merge($row, [
            'course_title' => 'Synthetic API-116B3c3g promotion course',
            'role' => 'Instructor',
        ]))->execute();
        $this->rosterRows[] = $row;
        return $row;
    }

    private function draftFixture($suffix, $emailConfirmation)
    {
        $ownerId = 'test-api116b3c3g-' . $suffix . '-' . substr(md5(uniqid('', true)), 0, 8);
        $smithId = sprintf('999%06d', mt_rand(0, 999999));
        $courseId = 'TST-116B3G-01';
        $period = 'AP_209909';
        $this->addRosterRow($period, $courseId, $smithId);

        $uuid = $this->syntheticUuid();
        $payload = [
            'its_course_id' => $courseId,
            'academic_period' => $period,
            'courseInfo' => [
                'courseCode' => 'TST 116B3G',
                'courseTitle' => 'Synthetic API-116B3c3g promotion course',
                'term' => 'Synthetic API-116B3c3g term',
                'section' => '01',
                'instructors' => 'Synthetic API-116B3c3g Faculty',
            ],
            'resources' => [[
                'resource_data' => ['title' => 'Synthetic API-116B3c3g reading'],
                'display_order' => 0,
            ]],
            'folders' => [],
            'metadata' => [
                'emailConfirmation' => $emailConfirmation,
                'submittedBy' => ['fullName' => 'Synthetic API-116B3c3g Faculty'],
                'totalItems' => 1,
                'totalFolders' => 0,
                'ungroupedItems' => 1,
            ],
        ];
        $submissionId = TestSubmissionFixture::create($uuid, $ownerId, [
            'term_code' => $payload['courseInfo']['term'],
            'course_code' => $payload['courseInfo']['courseCode'],
            'section' => $payload['courseInfo']['section'],
            'course_title' => $payload['courseInfo']['courseTitle'],
            'its_course_id' => $courseId,
            'academic_period' => $period,
            'status' => 'draft',
            'draft_version' => 1,
        ]);
        $this->submissionUuids[] = $uuid;
        (new \app\services\SubmissionPayloadService())->replace($submissionId, $payload, ['user_id' => $ownerId]);
        \PHPUnit\Framework\Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM submission_publication_state WHERE submission_id = :id',
            [':id' => $submissionId]
        )->queryScalar(), 'The promotion fixture must start without publication state.');

        return [
            'uuid' => $uuid,
            'submission_id' => $submissionId,
            'owner_id' => $ownerId,
            'smith_id' => $smithId,
            'course_id' => $courseId,
            'period' => $period,
            'actor' => [
                'username' => $ownerId,
                'role' => 'faculty',
                'internal_id' => $smithId,
            ],
        ];
    }

    private function submit(FunctionalTester $I, array $fixture)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token($fixture['actor']));
        $I->sendJsonRequest('POST', 'faculty-submission/' . $fixture['uuid'] . '/submit', []);
    }

    private function updateDraftRoute(FunctionalTester $I, array $fixture, array $actor)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token($actor));
        $I->sendJsonRequest('PUT', 'faculty-submission/update', [
            'draft_version' => 1,
            'submission_notes' => 'Synthetic API-116B3c3c3 draft update',
        ], ['id' => $fixture['uuid']]);
    }

    private function token(array $actor)
    {
        $now = time();
        return \Firebase\JWT\JWT::encode([
            'iat' => $now - 1,
            'exp' => $now + 3600,
            'username' => $actor['username'],
            'role' => $actor['role'],
            'id' => $actor['username'],
            'full_name' => 'Synthetic API-116B3c3g Faculty',
            'email' => $actor['username'] . '@example.test',
            'institution' => 'SM',
            'internal_id' => $actor['internal_id'] ?? '',
        ], getenv('JWT_SECRET_KEY'), 'HS256');
    }

    private function promotionSnapshot($submissionId)
    {
        return [
            'submission' => \Yii::$app->db->createCommand(
                'SELECT status, draft_version, submitted_at, email_confirmation_status, '
                . 'email_confirmation_requested_at, email_confirmation_queued_at, email_confirmation_sent_at, '
                . 'email_confirmation_failed_at, email_confirmation_error_at, email_confirmation_error, '
                . 'email_confirmation_sent FROM faculty_submissions WHERE submission_id = :id',
                [':id' => $submissionId]
            )->queryOne(),
            'publication_state' => \Yii::$app->db->createCommand(
                'SELECT item_kind, item_id FROM submission_publication_state '
                . 'WHERE submission_id = :id ORDER BY item_kind, item_id',
                [':id' => $submissionId]
            )->queryAll(),
        ];
    }
}

class Api116B3c3gPromotionFaultingCommand extends \yii\db\Command
{
    public static $insertCalls = 0;
    public static $faultHits = 0;
    public static $parentUpdates = 0;
    private static $throwAttempts = 0;

    public static function arm($throwAttempts)
    {
        self::$insertCalls = 0;
        self::$faultHits = 0;
        self::$parentUpdates = 0;
        self::$throwAttempts = (int)$throwAttempts;
    }

    public function execute()
    {
        $sql = $this->getRawSql();
        if (preg_match('/^UPDATE `?faculty_submissions`?/i', $sql)) {
            self::$parentUpdates++;
        }

        $result = parent::execute();
        if (preg_match('/^INSERT IGNORE INTO `?submission_publication_state`?/i', $sql)) {
            self::$insertCalls++;
            if (self::$faultHits < self::$throwAttempts) {
                self::$faultHits++;
                throw self::deadlock();
            }
        }
        return $result;
    }

    private static function deadlock()
    {
        $pdo = new \PDOException(
            'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; '
            . 'try restarting transaction'
        );
        $pdo->errorInfo = [
            '40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction',
        ];
        return \Yii::$app->db->getSchema()->convertException(
            $pdo,
            'INSERT IGNORE INTO submission_publication_state (item_kind, item_id) VALUES ("new", 999000116)'
        );
    }
}
