<?php

/** Records SQL and injects deterministic failures around API-119A3 mutation statements. */
class Api119A3MutationCommand extends \yii\db\Command
{
    private static $pattern;
    private static $remaining = 0;
    private static $matches = 0;
    private static $queries = [];
    private static $afterFailure;
    private static $failureCode = 1213;
    private static $afterExecution = false;
    private static $beforePattern;
    private static $beforeCallback;
    private const FAILURE_MESSAGES = [
        1062 => [
            'Duplicate entry for key uniq_course_term_section',
            'Synthetic database error after an earlier write.',
        ],
        1213 => [
            'Synthetic deadlock after an earlier write.', 'Synthetic deadlock after an earlier write.',
        ],
        1205 => [
            'Synthetic deadlock after an earlier write.', 'Synthetic database error after an earlier write.',
        ],
        'after_execution' => [
            'Synthetic database error after an earlier write.', 'Synthetic database error after an earlier write.',
        ],
        'default' => [
            'Synthetic deadlock after an earlier write.', 'Synthetic database error after an earlier write.',
        ],
    ];

    public static function clearConfiguration()
    {
        self::$pattern = null;
        self::$remaining = self::$matches = 0;
        self::$queries = [];
        self::$afterFailure = null;
        self::$failureCode = 1213;
        self::$afterExecution = false;
        self::$beforePattern = null;
        self::$beforeCallback = null;
    }

    public static function resetQueries()
    {
        self::$queries = [];
    }

    public static function queries()
    {
        return self::$queries;
    }

    public static function failNext($pattern, $count = 1, $afterFailure = null)
    {
        self::configureFailure($pattern, 1213, $count, false, $afterFailure);
    }

    public static function failWithCode($pattern, $mysqlCode, $count = 1)
    {
        self::configureFailure($pattern, $mysqlCode, $count, false, null);
    }

    public static function failAfterNext($pattern, $count = 1, $mysqlCode = 1213)
    {
        self::configureFailure($pattern, $mysqlCode, $count, true, null);
    }

    public static function beforeNextQuery($pattern, callable $callback)
    {
        self::$beforePattern = $pattern;
        self::$beforeCallback = $callback;
    }

    private static function configureFailure($pattern, $mysqlCode, $count, $afterExecution, $afterFailure)
    {
        self::$pattern = $pattern;
        self::$remaining = $count;
        self::$matches = 0;
        self::$afterFailure = $afterFailure;
        self::$failureCode = (int)$mysqlCode;
        self::$afterExecution = (bool)$afterExecution;
    }

    public static function matches()
    {
        return self::$matches;
    }

    public function execute()
    {
        $sql = $this->getRawSql();
        self::beforeExecute($sql);
        $result = parent::execute();
        self::afterExecute($sql);
        return $result;
    }

    protected function queryInternal($method, $fetchMode = null)
    {
        $sql = $this->getRawSql();
        self::beforeExecute($sql);
        $result = parent::queryInternal($method, $fetchMode);
        self::afterExecute($sql);
        return $result;
    }

    private static function beforeExecute($sql)
    {
        self::$queries[] = $sql;
        if (self::$beforePattern !== null && preg_match(self::$beforePattern, $sql)) {
            $callback = self::$beforeCallback;
            self::$beforePattern = self::$beforeCallback = null;
            call_user_func($callback, $sql);
        }
        if (!self::$afterExecution) {
            self::maybeFail($sql);
        }
    }

    private static function afterExecute($sql)
    {
        if (self::$afterExecution) {
            self::maybeFail($sql);
        }
    }

    private static function maybeFail($sql)
    {
        if (self::$remaining === 0 || self::$pattern === null || !preg_match(self::$pattern, $sql)) {
            return;
        }
        self::$remaining--;
        self::$matches++;
        if (self::$failureCode === 1213) {
            \Yii::$app->db->createCommand('ROLLBACK')->execute();
        }
        if (self::$afterFailure) {
            call_user_func(self::$afterFailure, self::$matches);
        }
        $sqlState = self::$failureCode === 1062 ? '23000' : '40001';
        $messageCode = self::$failureCode;
        if (self::$afterExecution && self::$failureCode !== 1062) {
            $messageCode = 'after_execution';
        }
        if (!array_key_exists($messageCode, self::FAILURE_MESSAGES)) {
            $messageCode = 'default';
        }
        list($message, $previousMessage) = self::FAILURE_MESSAGES[$messageCode];
        $previous = new \PDOException($previousMessage);
        $previous->errorInfo = [$sqlState, self::$failureCode, $message];
        throw \Yii::$app->db->getSchema()->convertException(
            $previous,
            self::$failureCode === 1062
                ? 'INSERT INTO course_offerings (course_id) VALUES (1)'
                : 'UPDATE workflow_events SET event_type = event_type'
        );
    }
}

require_once __DIR__ . '/Api119A3MutationRequestSupport.php';
