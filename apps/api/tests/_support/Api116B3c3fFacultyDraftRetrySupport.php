<?php

use app\models\FacultySubmission;
use app\services\SubmissionPayloadService;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/Api116B3c3fRetryHelpers.php';

trait Api116B3c3fRetryLifecycle
{
    private $restoreConnection;
    private $originalLogger;
    private $logger;
    private $originalCommandClass;
    private $originalUrlManager;
    private $fixture;
    private $ownerIds = [];
    private $submissionUuids = [];

    public function _before(FunctionalTester $I)
    {
        $this->restoreConnection = Api116B1CommittedConnection::swap();
        parent::_before($I);
        $this->originalUrlManager = $this->useProductionRouter();
        $this->originalLogger = \Yii::getLogger();
        $this->logger = new \yii\log\Logger();
        $this->logger->flushInterval = 0;
        \Yii::setLogger($this->logger);
        $this->fixture = new Api116AFixture('test-api116b3c3f-' . substr(md5(uniqid('', true)), 0, 8) . '-');
        $this->originalCommandClass = \Yii::$app->db->commandClass;
    }

    public function _after(FunctionalTester $I)
    {
        try {
            \Yii::$app->db->commandClass = $this->originalCommandClass;
            $this->restoreProductionRouter($this->originalUrlManager);
            Api116B3fRecordingCommand::setQueryObserver(null);
            foreach (array_unique($this->submissionUuids) as $uuid) {
                TestSubmissionFixture::delete($uuid);
            }
            foreach (array_unique($this->ownerIds) as $ownerId) {
                $this->deleteOwnerSubmissions($ownerId);
            }
        } finally {
            try {
                $this->fixture->cleanup();
            } finally {
                try {
                    \Yii::setLogger($this->originalLogger);
                } finally {
                    if ($this->restoreConnection) {
                        call_user_func($this->restoreConnection);
                    }
                }
            }
        }
    }
}

trait Api116B3c3fFacultyDraftRetrySupport
{
    private function _facultyWriteRoutes()
    {
        return [
            'draft create' => [['create']],
            'draft update' => [['update']],
            'submit complete' => [['submit']],
        ];
    }

    private function payload()
    {
        return [
            'courseInfo' => [
                'courseCode' => 'TST API116B3F',
                'courseTitle' => 'Synthetic API-116B3c3f retry course',
                'term' => 'Fall 2027',
                'section' => '01',
                'instructors' => 'Synthetic Faculty',
            ],
            'resources' => [[
                'resource_data' => ['title' => 'Synthetic retry item'],
                'display_order' => 0,
            ]],
            'folders' => [],
            'metadata' => ['totalItems' => 1, 'totalFolders' => 0, 'ungroupedItems' => 1],
        ];
    }

    private function createDraftFixture($ownerId, array $data, $offeringId = null)
    {
        $uuid = $this->syntheticUuid();
        $this->submissionUuids[] = $uuid;
        $submissionId = TestSubmissionFixture::create($uuid, $ownerId, [
            'term_code' => $data['courseInfo']['term'],
            'course_code' => $data['courseInfo']['courseCode'],
            'section' => $data['courseInfo']['section'],
            'course_title' => $data['courseInfo']['courseTitle'],
            'status' => FacultySubmission::STATUS_DRAFT,
            'draft_version' => 1,
            'link_state' => $offeringId === null ? 'needs_linking' : 'linked',
            'offering_id' => $offeringId,
        ]);
        (new SubmissionPayloadService())->replace($submissionId, $data, ['user_id' => $ownerId]);
        return $uuid;
    }

    private function submissionId($uuid)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT submission_id FROM faculty_submissions WHERE submission_uuid = :uuid',
            [':uuid' => $uuid]
        )->queryScalar();
    }

    private function submissionSnapshot($submissionId)
    {
        $db = \Yii::$app->db;
        return [
            'submission' => $db->createCommand(
                'SELECT submission_uuid, status, draft_version, course_title, '
                . 'submission_notes, submitted_at, updated_at '
                . 'FROM faculty_submissions WHERE submission_id = :id', [':id' => $submissionId]
            )->queryOne(),
            'metadata' => $db->createCommand(
                'SELECT * FROM submission_metadata WHERE submission_id = :id', [':id' => $submissionId]
            )->queryAll(),
            'folders' => $db->createCommand(
                'SELECT * FROM submission_folders WHERE submission_id = :id ORDER BY folder_id',
                [':id' => $submissionId]
            )->queryAll(),
            'new' => $db->createCommand(
                'SELECT * FROM submission_new_resources WHERE submission_id = :id ORDER BY id', [':id' => $submissionId]
            )->queryAll(),
            'reuse' => $db->createCommand(
                'SELECT * FROM submission_reuse_resources WHERE submission_id = :id ORDER BY id',
                [':id' => $submissionId]
            )->queryAll(),
        ];
    }

    private function submissionTableCounts()
    {
        $counts = [];
        foreach ([
            'faculty_submissions', 'submission_metadata', 'submission_folders', 'submission_new_resources',
            'submission_reuse_resources', 'submission_publication_state', 'workflow_events',
            'submission_communications', 'submission_workflow_assignments',
        ] as $table) {
            $counts[$table] = (int)\Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM `' . $table . '`'
            )->queryScalar();
        }
        return $counts;
    }

    private function ownerId($suffix)
    {
        $ownerId = 'test-api116b3c3f-' . $suffix . '-' . substr(md5(uniqid('', true)), 0, 8);
        $this->ownerIds[] = $ownerId;
        return $ownerId;
    }

    private function ownerRowCount($ownerId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM faculty_submissions WHERE shibboleth_user_id = :owner',
            [':owner' => $ownerId]
        )->queryScalar();
    }

    private function deleteOwnerSubmissions($ownerId)
    {
        $db = \Yii::$app->db;
        $permissionIds = $db->createCommand(
            'SELECT permission_id FROM faculty_proxy_permissions WHERE faculty_shibboleth_id = :owner',
            [':owner' => $ownerId]
        )->queryColumn();
        if ($permissionIds) {
            $db->createCommand()->delete('faculty_proxy_course_permissions', [
                'permission_id' => $permissionIds,
            ])->execute();
            $db->createCommand()->delete('faculty_proxy_permissions', [
                'permission_id' => $permissionIds,
            ])->execute();
        }
        $ids = $db->createCommand(
            'SELECT submission_id FROM faculty_submissions WHERE shibboleth_user_id = :owner',
            [':owner' => $ownerId]
        )->queryColumn();
        foreach ($ids as $id) {
            TestSubmissionFixture::deleteApi116ARowsForSubmission($id);
            foreach ([
                'workflow_events', 'submission_communications', 'submission_metadata', 'submission_new_resources',
                'submission_reuse_resources', 'submission_folders', 'submission_workflow_assignments',
                'submission_publication_state',
            ] as $table) {
                $db->createCommand()->delete($table, ['submission_id' => $id])->execute();
            }
            $db->createCommand()->delete('faculty_submissions', ['submission_id' => $id])->execute();
        }
        Assert::assertSame(0, $this->ownerRowCount($ownerId));
    }

    private function deadlock()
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
            'UPDATE submission_metadata SET raw_payload = raw_payload'
        );
    }

    private function queryIndex(array $queries, $pattern)
    {
        foreach ($queries as $index => $query) {
            if (preg_match($pattern, $query)) {
                return $index;
            }
        }
        return null;
    }

    private function queryIndexes(array $queries, $pattern)
    {
        $indexes = [];
        foreach ($queries as $index => $query) {
            if (preg_match($pattern, $query)) {
                $indexes[] = $index;
            }
        }
        return $indexes;
    }

    private function tokenFor($username, $role)
    {
        $now = time();
        return \Firebase\JWT\JWT::encode([
            'iat' => $now - 1,
            'exp' => $now + 3600,
            'username' => $username,
            'role' => $role,
            'id' => $username,
            'full_name' => 'Synthetic API-116B3c3f User',
            'email' => $username . '@example.test',
            'institution' => 'SM',
            'internal_id' => '999000116',
        ], getenv('JWT_SECRET_KEY'), 'HS256');
    }
}
