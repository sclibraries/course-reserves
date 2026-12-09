<?php

use app\services\FacultyDraftService;
use app\services\ItemWriteLock;
use app\services\PublicationDestinationLock;
use app\services\ResourceMutationService;
use app\services\Transactional;

/** Drives outermost draft deletion and controlled lock contenders for API-116B3c3d1b1. */
class FacultyDraftDeletionConcurrencyCommand extends PublicationDestinationConcurrencyCommand
{
    private static $observer;

    public static function setObserver($observer)
    {
        self::$observer = $observer;
    }

    public function execute()
    {
        self::observe($this->getRawSql(), 'before');
        try {
            return parent::execute();
        } finally {
            self::observe($this->getRawSql(), 'after');
        }
    }

    protected function queryInternal($method, $fetchMode = null)
    {
        self::observe($this->getRawSql(), 'before');
        try {
            return parent::queryInternal($method, $fetchMode);
        } finally {
            self::observe($this->getRawSql(), 'after');
        }
    }

    private static function observe($sql, $when)
    {
        if (self::$observer !== null) {
            call_user_func(self::$observer, $sql, $when);
        }
    }
}

class FacultyDraftDeletionConcurrencyWorkerOps
{
    private static $request;
    private static $discoveryPauses = 0;
    private static $offeringPauses = 0;
    private static $submissionPauses = 0;
    private static $parentDeletePauses = 0;
    private static $sweepPaused = false;

    public static function run($operation, array $request, $db)
    {
        self::$request = $request;
        self::$discoveryPauses = self::$offeringPauses = self::$submissionPauses = self::$parentDeletePauses = 0;
        self::$sweepPaused = false;
        PublicationDestinationConcurrencyWorkerOps::assertFixtureManifest($request['manifest'] ?? [], $db);
        FacultyDraftDeletionConcurrencyCommand::setObserver(function ($sql, $when) {
            self::observe($sql, $when);
        });

        try {
            if ($operation === 'draft_delete_run') {
                return self::deleteDraft($request, $db);
            }
            if ($operation === 'draft_delete_sweep') {
                return self::sweep($request, $db);
            }
            if ($operation === 'draft_delete_move') {
                return self::moveOffering($request, $db);
            }
            if ($operation === 'draft_delete_authorization') {
                return self::changeAuthorization($request, $db);
            }
            throw new \RuntimeException('Unknown draft deletion operation: ' . $operation);
        } finally {
            FacultyDraftDeletionConcurrencyCommand::setObserver(null);
        }
    }

    private static function deleteDraft(array $request, $db)
    {
        $levelBefore = self::level($db);
        try {
            $body = (new FacultyDraftService())->deleteDraft($request['uuid'], $request['actor']);
            $status = Yii::$app->response->statusCode;
        } catch (\yii\web\HttpException $exception) {
            $body = ['message' => $exception->getMessage()];
            $status = (int)$exception->statusCode;
        }
        return [
            'status' => $status,
            'body' => $body,
            'level_before' => $levelBefore,
            'level_after' => self::level($db),
        ];
    }

    private static function sweep(array $request, $db)
    {
        $levelBefore = self::level($db);
        $updated = (new ResourceMutationService())->update(
            (int)$request['resource_id'], ['external_note' => $request['external_note']]
        );
        return [
            'external_note' => $updated['resource']->external_note,
            'level_before' => $levelBefore,
            'level_after' => self::level($db),
        ];
    }

    private static function moveOffering(array $request, $db)
    {
        $levelBefore = self::level($db);
        Transactional::retrying(function () use ($request) {
            (new PublicationDestinationLock())->lock([
                'offering_ids' => [$request['old_offering_id'], $request['new_offering_id']],
            ]);
            $submission = (new ItemWriteLock())->lockSubmission($request['submission_id']);
            if (!$submission) {
                throw new \RuntimeException('Draft disappeared before the controlled offering move.');
            }
            $submission->offering_id = $request['new_offering_id'];
            if (!$submission->save(false)) {
                throw new \RuntimeException('Could not apply the controlled offering move.');
            }
            self::checkpoint('locked', 1, 'offering_changed', [
                'detail' => 'submission offering updated before commit',
            ]);
        });
        return [
            'level_before' => $levelBefore,
            'level_after' => self::level($db),
            'offering_id' => (int)$request['new_offering_id'],
        ];
    }

    private static function changeAuthorization(array $request, $db)
    {
        $levelBefore = self::level($db);
        Transactional::retrying(function () use ($request, $db) {
            $submission = (new ItemWriteLock())->lockSubmission($request['submission_id']);
            if (!$submission) {
                throw new \RuntimeException('Draft disappeared before the authorization change.');
            }
            if ($request['change'] === 'promote') {
                $db->createCommand()->update('faculty_proxy_permissions', [
                    'permission_type' => 'full_access',
                ], ['permission_id' => $request['permission_id']])->execute();
            } elseif ($request['change'] === 'revoke') {
                $db->createCommand()->update('faculty_proxy_permissions', [
                    'status' => 'revoked',
                ], ['permission_id' => $request['permission_id']])->execute();
            } else {
                $db->createCommand()->delete('faculty_proxy_course_permissions', [
                    'id' => $request['course_permission_id'],
                ])->execute();
            }
            self::checkpoint('locked', 1, 'authorization_changed', ['change' => $request['change']]);
        });
        return ['level_before' => $levelBefore, 'level_after' => self::level($db)];
    }

    private static function observe($sql, $when)
    {
        if (self::$request['op'] === 'draft_delete_sweep' && $when === 'after' && !self::$sweepPaused
            && preg_match('/FROM faculty_submissions s STRAIGHT_JOIN submission_reuse_resources item '
                . '.*ORDER BY s\.submission_id, item\.id FOR UPDATE/i', $sql)) {
            self::$sweepPaused = true;
            self::checkpoint('locked', 1, 'source_sweep', ['sql' => $sql]);
            return;
        }

        if (self::$request['op'] !== 'draft_delete_run') {
            return;
        }
        if ($when === 'after' && !empty(self::$request['pause_discovery'])
            && self::$discoveryPauses === 0
            && preg_match('/FROM\s+`?faculty_submissions`?\s+WHERE\s+`?submission_uuid`?\s*=/i', $sql)) {
            self::$discoveryPauses++;
            self::checkpoint('discovered', 1, 'submission_discovery', ['sql' => $sql]);
        } elseif ($when === 'before' && !empty(self::$request['pause_offering'])
            && self::$offeringPauses === 0
            && preg_match('/FROM\s+`?course_offerings`?\s+WHERE\s+`?offering_id`?\s+IN\s*\(.*FOR UPDATE/i', $sql)) {
            self::$offeringPauses++;
            self::checkpoint('locked', 1, 'offering_lock', ['sql' => $sql]);
        } elseif ($when === 'before' && !empty(self::$request['pause_submission'])
            && self::$submissionPauses === 0
            && preg_match('/SELECT\s+\*\s+FROM\s+`?faculty_submissions`?\s+WHERE\s+`?submission_id`?\s*=.*FOR UPDATE/i', $sql)) {
            self::$submissionPauses++;
            self::checkpoint('locked', 1, 'submission_lock', ['sql' => $sql]);
        } elseif ($when === 'before' && !empty(self::$request['pause_parent_delete'])
            && self::$parentDeletePauses === 0
            && preg_match('/DELETE\s+FROM\s+`?faculty_submissions`?\s+WHERE\s+`?submission_id`?\s*=/i', $sql)) {
            self::$parentDeletePauses++;
            self::checkpoint('locked', 1, 'parent_delete', ['sql' => $sql]);
        }
    }

    private static function checkpoint($phase, $attempt, $pausePoint, array $context)
    {
        PublicationDestinationConcurrencyWire::write(STDOUT, [
            'op' => self::$request['op'],
            'attempt' => $attempt,
            'phase' => $phase,
            'context' => array_merge(['pause_point' => $pausePoint], $context),
        ]);
        $answer = PublicationDestinationConcurrencyWire::read(STDIN);
        if (($answer['command'] ?? null) !== 'go' || ($answer['phase'] ?? null) !== $phase
            || (int)($answer['attempt'] ?? -1) !== $attempt) {
            throw new \RuntimeException('Draft deletion worker received an invalid barrier acknowledgement.');
        }
    }

    private static function level($db)
    {
        $transaction = $db->getTransaction();
        return $transaction !== null && $transaction->isActive ? (int)$transaction->level : 0;
    }
}
