<?php

use app\services\FacultyDraftService;
use app\services\ResourceMutationService;

require_once __DIR__ . '/../Api116B3c3gPromotionHelpers.php';

/** Runs faculty insert writers and a real source-resource edit in isolated workers. */
class FacultySubmissionConcurrencyCommand extends PublicationDestinationConcurrencyCommand
{
    private static $observer;

    public static function setObserver($observer)
    {
        self::$observer = $observer;
    }

    protected function queryInternal($method, $fetchMode = null)
    {
        $sql = $this->getRawSql();
        if (self::$observer !== null) {
            call_user_func(self::$observer, $sql, 'before');
        }
        $result = parent::queryInternal($method, $fetchMode);
        if (self::$observer !== null) {
            call_user_func(self::$observer, $sql, 'after');
        }
        return $result;
    }
}

class FacultySubmissionConcurrencyWorkerOps
{
    private static $request;
    private static $probe;
    private static $sourceShareLockPaused = false;
    private static $courseDiscoveryPaused = false;
    private static $submissionLockPaused = false;

    public static function commandClass($operation)
    {
        $classes = [
            'draft_delete_' => 'FacultyDraftDeletionConcurrencyCommand',
            'faculty_submission_' => FacultySubmissionConcurrencyCommand::class,
            'checklist_' => 'Api119A2ChecklistConcurrencyCommand',
            'faculty_delete' => 'Api119A2ChecklistConcurrencyCommand',
            'item_lock_' => 'Api119A4ItemLockConcurrencyCommand',
            'shared_' => 'SharedRowConcurrencyWorkerCommand',
            'uuid_link' => 'SharedRowConcurrencyWorkerCommand',
        ];
        foreach ($classes as $prefix => $class) {
            if (strpos($operation, $prefix) === 0) {
                return $class;
            }
        }
        return PublicationDestinationConcurrencyCommand::class;
    }

    public static function run($operation, array $request, $db)
    {
        PublicationDestinationConcurrencyWorkerOps::assertFixtureManifest($request['manifest'] ?? [], $db);
        self::$request = $request;
        self::$sourceShareLockPaused = false;
        self::$courseDiscoveryPaused = false;
        self::$submissionLockPaused = false;
        self::$probe = new PublicationDestinationConcurrencyProbe($operation);
        FacultySubmissionConcurrencyCommand::setObserver(function ($sql, $phase) {
            self::observe($sql, $phase);
        });
        $levelBefore = self::level($db);
        try {
            if ($operation === 'faculty_submission_resource_edit') {
                $probe = new PublicationDestinationConcurrencyProbe($operation);
                $result = (new ResourceMutationService(null, null, null, null, $probe))->update(
                    (int)$request['resource_id'], ['external_note' => $request['external_note']]
                );
                $attempts = count(array_filter(PublicationDestinationConcurrencyCommand::queries(), function ($sql) {
                    return preg_match('/SELECT \* FROM resources WHERE resource_id = .*FOR UPDATE/i', $sql);
                }));
                return [
                    'status' => 200,
                    'resource_name' => $result['resource']->name,
                    'resource_attempts' => $attempts,
                    'level_before' => $levelBefore,
                    'level_after' => self::level($db),
                ];
            }

            return self::write($operation, $request, $db, $levelBefore);
        } finally {
            FacultySubmissionConcurrencyCommand::setObserver(null);
        }
    }

    private static function write($operation, array $request, $db, $levelBefore)
    {
        $service = new FacultyDraftService();
        \Yii::$app->response->statusCode = 200;
        try {
            if ($operation === 'faculty_submission_create') {
                $response = $service->create($request['actor'], $request['data']);
                $status = (int)$response['status_code'];
                $body = $response['body'];
            } elseif ($operation === 'faculty_submission_update') {
                $submission = \app\models\FacultySubmission::findOne($request['submission_id']);
                $body = $service->updateDraft($submission, $request['actor'], $request['data']);
                $status = (int)\Yii::$app->response->statusCode;
            } elseif ($operation === 'faculty_submission_promote') {
                \Yii::$container->set(
                    \app\services\FolioService::class,
                    new Api116B3c3gPromotionFolioService()
                );
                $submission = \app\models\FacultySubmission::findOne($request['submission_id']);
                $body = $service->submitDraft($submission, $request['actor']);
                $status = (int)\Yii::$app->response->statusCode;
            } else {
                $body = $service->submitComplete($request['actor'], $request['data']);
                $status = (int)\Yii::$app->response->statusCode;
            }
            $error = null;
            $mysqlCode = null;
            $submissionId = in_array($operation, ['faculty_submission_update', 'faculty_submission_promote'], true)
                ? (int)$request['submission_id'] : self::submissionId($request);
        } catch (\Throwable $exception) {
            $status = $exception instanceof \yii\web\HttpException ? (int)$exception->statusCode : 500;
            $body = null;
            $error = $exception->getMessage();
            $mysqlCode = PublicationDestinationConcurrencyWorkerOps::mysqlCode($exception);
            $submissionId = null;
        }

        return [
            'status' => $status,
            'submission_id' => $submissionId,
            'body' => $body,
            'error' => $error,
            'mysql_code' => $mysqlCode,
            'level_before' => $levelBefore,
            'level_after' => self::level(\Yii::$app->db),
        ];
    }

    private static function submissionId(array $request)
    {
        return \Yii::$app->db->createCommand(
            'SELECT submission_id FROM faculty_submissions WHERE shibboleth_user_id = :owner '
            . 'AND course_code = :course AND term_code = :term AND section = :section '
            . 'ORDER BY submission_id DESC LIMIT 1',
            [
                ':owner' => $request['actor']['user_id'],
                ':course' => $request['data']['courseInfo']['courseCode'],
                ':term' => $request['data']['courseInfo']['term'],
                ':section' => $request['data']['courseInfo']['section'],
            ]
        )->queryScalar();
    }

    private static function observe($sql, $phase)
    {
        if ($phase === 'after' && !self::$submissionLockPaused
            && !empty(self::$request['pause_submission_lock'])
            && preg_match('/^SELECT \* FROM `?faculty_submissions`?.*submission_id.*FOR UPDATE/i', $sql)) {
            self::$submissionLockPaused = true;
            self::$probe->checkpoint('locked', 1, [
                'pause_point' => 'faculty_submission_row',
                'sql' => $sql,
            ]);
        }
        if ($phase === 'after' && !self::$courseDiscoveryPaused
            && !empty(self::$request['pause_course_discovery'])
            && preg_match('/^SELECT \* FROM `?faculty_submissions`?/i', $sql)
            && stripos($sql, 'shibboleth_user_id') !== false
            && stripos($sql, 'FOR UPDATE') === false
        ) {
            self::$courseDiscoveryPaused = true;
            self::$probe->checkpoint('discovered', 1, [
                'pause_point' => 'course_submission_discovery',
                'sql' => $sql,
            ]);
        }
        if ($phase === 'before' && self::$request['op'] !== 'faculty_submission_resource_edit'
            && (self::$request['pause_source_share_lock'] ?? true) && !self::$sourceShareLockPaused
            && preg_match('/FROM `?resources`? WHERE `?resource_id`? = .*LOCK IN SHARE MODE/i', $sql)) {
            self::$sourceShareLockPaused = true;
            self::$probe->checkpoint('locked', 1, [
                'pause_point' => 'source_resource_share_lock',
                'sql' => $sql,
            ]);
        }
    }

    private static function level($db)
    {
        $transaction = $db->getTransaction();
        return $transaction !== null && $transaction->isActive ? $transaction->level : 0;
    }
}
