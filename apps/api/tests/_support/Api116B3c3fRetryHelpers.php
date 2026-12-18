<?php

use app\services\FacultySubmissionContext;
use app\services\SubmissionPayloadService;

require_once __DIR__ . '/../../services/SubmissionPayloadService.php';
require_once __DIR__ . '/../../services/FacultySubmissionContext.php';

class Api116B3c3fFaultingPayloadService extends SubmissionPayloadService
{
    public $calls = 0;
    private $failureFactory;
    private $throwAttempts;

    public function __construct(callable $failureFactory, $throwAttempts = 3)
    {
        $this->failureFactory = $failureFactory;
        $this->throwAttempts = $throwAttempts;
    }

    public function replace($submissionId, array $payload, array $actor, bool $currentReads = false)
    {
        parent::replace($submissionId, $payload, $actor, $currentReads);
        $this->calls++;
        if ($this->calls <= $this->throwAttempts) {
            throw call_user_func($this->failureFactory);
        }
    }
}

class Api116B3c3fFaultingCommand extends \yii\db\Command
{
    public static $calls = 0;
    private static $throwAttempts = 0;

    public static function arm($throwAttempts = 3)
    {
        self::$calls = 0;
        self::$throwAttempts = $throwAttempts;
    }

    public function execute()
    {
        $result = parent::execute();
        if (self::$calls < self::$throwAttempts
            && preg_match('/^INSERT INTO `?submission_new_resources`?/i', $this->getRawSql())
        ) {
            self::$calls++;
            throw self::deadlock();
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
            'INSERT INTO submission_new_resources (submission_id) VALUES (999000001)'
        );
    }
}

class Api116B3fRecordingCommand extends \yii\db\Command
{
    private static $queries = [];
    private static $queryObserver;

    public static function resetQueries()
    {
        self::$queries = [];
    }

    public static function queries()
    {
        return self::$queries;
    }

    public static function setQueryObserver(?callable $observer)
    {
        self::$queryObserver = $observer;
    }

    public function execute()
    {
        try {
            return parent::execute();
        } finally {
            self::$queries[] = $this->getRawSql();
        }
    }

    protected function queryInternal($method, $fetchMode = null)
    {
        try {
            return parent::queryInternal($method, $fetchMode);
        } finally {
            $sql = $this->getRawSql();
            self::$queries[] = $sql;
            if (self::$queryObserver !== null) {
                call_user_func(self::$queryObserver, $sql);
            }
        }
    }
}

class Api116B3c3fChangingFacultySubmissionContext extends FacultySubmissionContext
{
    public $mutated = false;
    public $transactionLevelAtMutation;
    public $observerConnectionId;
    private $submissionId;

    public function __construct($submissionId)
    {
        parent::__construct();
        $this->submissionId = (int)$submissionId;
    }

    public function findForCourse(array $context, bool $currentRead = false)
    {
        $submission = parent::findForCourse($context, $currentRead);
        if (!$currentRead && !$this->mutated && $submission
            && (int)$submission->submission_id === $this->submissionId
        ) {
            $this->mutated = true;
            $transaction = \Yii::$app->db->getTransaction();
            $this->transactionLevelAtMutation = $transaction !== null && $transaction->isActive
                ? $transaction->level : 0;
            $observer = Api116B1CommittedConnection::unforced(\Yii::$app->db);
            $observer->open();
            try {
                $this->observerConnectionId = (int)$observer->createCommand(
                    'SELECT CONNECTION_ID()'
                )->queryScalar();
                $observer->beginTransaction();
                $observer->createCommand()->update('faculty_submissions', [
                    'submission_notes' => 'Synthetic discovery race update',
                ], ['submission_id' => $this->submissionId])->execute();
                $observer->getTransaction()->commit();
            } finally {
                $observer->close();
            }
        }
        return $submission;
    }
}
