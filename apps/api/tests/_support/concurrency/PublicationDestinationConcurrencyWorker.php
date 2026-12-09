<?php

require_once __DIR__ . '/PublicationDestinationConcurrencyWire.php';

use app\services\PublicationDestinationRegistry;
use app\services\SnapshotFieldChangeService;
use app\services\FlowRunner;
use yii\helpers\ArrayHelper;

ini_set('display_errors', '0');
error_reporting(E_ALL);

$apiRoot = dirname(__DIR__, 3);
if (getenv('API_TEST_DEPRECATIONS') === '1') {
    putenv('API_TEST_DEPRECATIONS_CHILD=1');
    require_once $apiRoot . '/tests/_support/deprecation-handler.php';
}

define('YII_ENV', 'test');
require_once $apiRoot . '/config/environment.php';
require_once $apiRoot . '/vendor/autoload.php';
require_once $apiRoot . '/vendor/yiisoft/yii2/Yii.php';
\Yii::setAlias('@app', $apiRoot);
require_once __DIR__ . '/PublicationDestinationConcurrencyProbe.php';
require_once __DIR__ . '/PublicationDestinationConcurrencyCommand.php';
require_once __DIR__ . '/PublicationDestinationConcurrencyWorkerOps.php';

class Api119A2ChecklistConcurrencyCommand extends PublicationDestinationConcurrencyCommand
{
    private static $observer;

    public static function setObserver($observer)
    {
        self::$observer = $observer;
    }

    public function execute()
    {
        $result = parent::execute();
        if (self::$observer !== null) {
            call_user_func(self::$observer, $this->getRawSql());
        }
        return $result;
    }

    protected function queryInternal($method, $fetchMode = null)
    {
        $result = parent::queryInternal($method, $fetchMode);
        if (self::$observer !== null) {
            call_user_func(self::$observer, $this->getRawSql());
        }
        return $result;
    }
}

class Api119A4ItemLockConcurrencyCommand extends PublicationDestinationConcurrencyCommand
{
    private static $observer;

    public static function setObserver($observer)
    {
        self::$observer = $observer;
    }

    public function execute()
    {
        $result = parent::execute();
        if (self::$observer !== null) {
            call_user_func(self::$observer, $this->getRawSql());
        }
        return $result;
    }

    protected function queryInternal($method, $fetchMode = null)
    {
        $result = parent::queryInternal($method, $fetchMode);
        if (self::$observer !== null) {
            call_user_func(self::$observer, $this->getRawSql());
        }
        return $result;
    }
}

$request = PublicationDestinationConcurrencyWire::read(STDIN);
$operation = $request['op'] ?? '';
$testDbConfig = require $apiRoot . '/config/test_db.php';
$draftDeleteWorker = strpos($operation, 'draft_delete_') === 0;
$checklistWorker = strpos($operation, 'checklist_') === 0 || $operation === 'faculty_delete' || $draftDeleteWorker;
$sharedRowWorker = strpos($operation, 'shared_') === 0 || $operation === 'uuid_link';
$itemLockWorker = strpos($operation, 'item_lock_') === 0;
$postLockReadWorker = strpos($operation, 'item_lock_a5_') === 0;
if ($sharedRowWorker) {
    require_once __DIR__ . '/SharedRowConcurrencyWorkerOps.php';
}
if ($itemLockWorker) {
    require_once __DIR__ . '/ItemWriteConcurrencyWorkerOps.php';
}
if ($postLockReadWorker) {
    require_once __DIR__ . '/PostLockReadConcurrencyWorkerOps.php';
}
if ($draftDeleteWorker) {
    require_once __DIR__ . '/FacultyDraftDeletionConcurrencyWorkerOps.php';
}
$testDbConfig['commandClass'] = $checklistWorker
    ? ($draftDeleteWorker
        ? FacultyDraftDeletionConcurrencyCommand::class
        : Api119A2ChecklistConcurrencyCommand::class)
    : ($itemLockWorker
        ? Api119A4ItemLockConcurrencyCommand::class
        : ($sharedRowWorker ? SharedRowConcurrencyWorkerCommand::class : PublicationDestinationConcurrencyCommand::class));
if ($checklistWorker) {
    require_once __DIR__ . '/Api119A2ChecklistWorker.php';
    $config = ArrayHelper::merge(
        require $apiRoot . '/config/test.php',
        ['components' => ['db' => $testDbConfig]]
    );
    $application = new \yii\web\Application($config);
} else {
    $config = ArrayHelper::merge(
        require $apiRoot . '/config/console.php',
        ['components' => ['db' => $testDbConfig]]
    );
    $application = new \yii\console\Application($config);
}
$db = \Yii::$app->db;
\Yii::$app->set('workflowNotificationQueue', new \app\services\WorkflowNotificationQueue());
$db->open();
$db->createCommand('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ')->execute();
$db->createCommand('SET SESSION innodb_lock_wait_timeout = 10')->execute();

PublicationDestinationConcurrencyCommand::resetQueries();
$sessionTimestamp = $request['session_timestamp'] ?? null;
if ($sessionTimestamp !== null) {
    if (!is_numeric($sessionTimestamp) || (string)(int)$sessionTimestamp !== (string)$sessionTimestamp) {
        throw new \RuntimeException('session_timestamp must be an integer Unix timestamp.');
    }
    $db->createCommand('SET timestamp = ' . (int)$sessionTimestamp)->execute();
}
$identity = $db->createCommand(
    'SELECT CONNECTION_ID() AS connection_id, DATABASE() AS database_name, @@tx_isolation AS isolation_level, '
    . 'CURRENT_TIMESTAMP AS session_time'
)->queryOne();
$attempt = 0;

/** Reports the final frame; the exit code alone never counts as a result. */
function finishConcurrencyWorker($operation, $attempt, array $frame)
{
    if (strpos($operation, 'shared_') === 0 || $operation === 'uuid_link') {
        $frame['sql_failures'] = SharedRowConcurrencyWorkerOps::sqlFailures();
    }
    PublicationDestinationConcurrencyWire::write(STDOUT, array_merge([
        'op' => $operation,
        'attempt' => $attempt,
        'phase' => 'result',
        'queries' => PublicationDestinationConcurrencyCommand::queries(),
    ], $frame));
    exit(empty($frame['ok']) ? 1 : 0);
}

function failureFrame(\Throwable $exception)
{
    $frame = [
        'ok' => false,
        'error' => get_class($exception) . ': ' . $exception->getMessage(),
        'mysql_code' => PublicationDestinationConcurrencyWorkerOps::mysqlCode($exception),
    ];
    if ($exception instanceof \yii\web\HttpException) {
        $frame['status_code'] = $exception->statusCode;
    }
    return $frame;
}

try {
    if (!is_string($operation) || $operation === '') {
        throw new \RuntimeException('Worker request must include an operation.');
    }
    if ($operation === 'harness_malformed') {
        fwrite(STDOUT, "not-json\n");
        fflush(STDOUT);
        exit(0);
    }

    PublicationDestinationConcurrencyWire::write(STDOUT, [
        'op' => $operation,
        'attempt' => 0,
        'phase' => 'ready',
        'connection_id' => (int)$identity['connection_id'],
        'database' => $identity['database_name'],
        'isolation_level' => strtoupper($identity['isolation_level']),
        'lock_wait_timeout' => 10,
        'session_time' => $identity['session_time'],
    ]);
    $ready = PublicationDestinationConcurrencyWire::read(STDIN);
    if (($ready['command'] ?? null) !== 'go' || ($ready['phase'] ?? null) !== 'ready'
        || (int)($ready['attempt'] ?? -1) !== 0) {
        throw new \RuntimeException('Worker did not receive the ready acknowledgement.');
    }
    if ($operation === 'harness_eof') {
        exit(0);
    }
    if ($operation === 'harness_stall') {
        PublicationDestinationConcurrencyWire::read(STDIN);
        exit(0);
    }
} catch (\Throwable $exception) {
    finishConcurrencyWorker($operation, $attempt, failureFrame($exception));
}

function runConcurrencyOperation($operation, array $request, $db, &$attempt)
{
    if (strpos($operation, 'draft_delete_') === 0) {
        return FacultyDraftDeletionConcurrencyWorkerOps::run($operation, $request, $db);
    }
    if (strpos($operation, 'shared_') === 0 || $operation === 'uuid_link') {
        PublicationDestinationConcurrencyWorkerOps::assertFixtureManifest($request['manifest'] ?? [], $db);
        return SharedRowConcurrencyWorkerOps::run($operation, $request, $db);
    }
    if (strpos($operation, 'api116b3c3d1b2_') === 0) {
        require_once __DIR__ . '/Api116B3c3d1b2ConcurrencyWorkerOps.php';
        return Api116B3c3d1b2ConcurrencyWorkerOps::run($request, $db);
    }
    if (strpos($operation, 'checklist_') === 0 || $operation === 'faculty_delete') {
        return Api119A2ChecklistWorker::run($operation, $request, $db);
    }
    if (strpos($operation, 'item_lock_a5_') === 0) {
        return PostLockReadConcurrencyWorkerOps::run($request, $db);
    }
    if (strpos($operation, 'item_lock_batch_') === 0) {
        require_once __DIR__ . '/ItemClaimBatchConcurrencyWorkerOps.php';
        return ItemClaimBatchConcurrencyWorkerOps::run($request);
    }
    if (strpos($operation, 'item_lock_owner_') === 0) {
        require_once __DIR__ . '/ResourceOwnerConcurrencyWorkerOps.php';
        return ResourceOwnerConcurrencyWorkerOps::run($request);
    }
    if (strpos($operation, 'item_lock_history_') === 0) {
        require_once __DIR__ . '/HistoryReviewConcurrencyWorkerOps.php';
        return HistoryReviewConcurrencyWorkerOps::run($request);
    }
    if (strpos($operation, 'item_lock_') === 0) {
        return ItemWriteConcurrencyWorkerOps::run($request);
    }
    if ($operation === 'preflight') {
        return ['round_trip' => true];
    }
    if ($operation === 'lock_probe') {
        return PublicationDestinationConcurrencyWorkerOps::lockProbe($request['row'], $db);
    }
    if ($operation === 'insert_probe') {
        return PublicationDestinationConcurrencyWorkerOps::insertProbe($request['table'], $request['values'], $db);
    }

    PublicationDestinationConcurrencyWorkerOps::assertFixtureManifest($request['manifest'] ?? [], $db);
    $depth = (int)($request['nest'] ?? 0);
    $calls = 0;
    $lastAttempt = 0;
    $probe = new PublicationDestinationConcurrencyProbe($operation, function ($phase, $value) use (&$attempt, &$calls, &$lastAttempt, $depth) {
        $context = ['query_offset' => count(PublicationDestinationConcurrencyCommand::queries())];
        if ($phase === 'attempt_started') {
            if ((int)$value > $lastAttempt) {
                $attempt = (int)$value;
                $lastAttempt = (int)$value;
                $calls++;
            }
            $context += ['call_id' => $calls, 'depth' => $depth];
        }
        return $context;
    });
    $registry = new PublicationDestinationRegistry($db, null, null, $probe);
    $mutation = new \app\services\ResourceMutationService(null, null, $registry, null, $probe);
    $courseResourceOrder = new \app\services\CourseResourceOrderService(null, null, $registry, $probe, $db);
    $item = $request['item'] ?? [];
    $operations = [
        'step_result' => function () use ($request) {
            return (new FlowRunner())->stepResult(
                $request['kind'], $request['item_id'], $request['actor'], $request['body']
            );
        },
        'register_owned' => function () use ($registry, $item, $request) {
            return $registry->registerOwned($item, $request['pointer']);
        },
        'attach_by_id' => function () use ($registry, $item, $request) {
            return $registry->attach($item, (int)$request['destination_id']);
        },
        'attach_by_pointer' => function () use ($registry, $item, $request) {
            return $registry->attach($item, $request['pointer']);
        },
        'release' => function () use ($registry, $item) {
            return $registry->release($item);
        },
        'retire' => function () use ($registry, $request) {
            return $registry->retire((int)$request['destination_id']);
        },
        'remove_course_resource' => function () use ($registry, $probe, $request) {
            return (new \app\services\CourseResourceRemovalService($registry, null, null, $probe))
                ->unlink((int)$request['course_resource_id'], $request['actor']);
        },
        'delete_course' => function () use ($registry, $probe, $request) {
            return (new \app\services\CourseResourceRemovalService($registry, null, null, $probe))
                ->deleteCourse((int)$request['course_id']);
        },
        'physical_cleanup' => function () use ($registry, $probe, $request) {
            return (new \app\services\PhysicalReferenceCleanupService(null, $registry, null, $probe))
                ->cleanup($request['offering_id'], $request['folio_resource_ids'], $request['actor']);
        },
        'detach' => function () use ($registry, $item) {
            return $registry->detach($item);
        },
        'follow' => function () use ($registry, $request) {
            return $registry->follow((int)$request['destination_id'], $request['pointer']);
        },
        'refresh' => function () use ($mutation, $probe, $request, &$attempt) {
            $body = $mutation->update(
                (int)$request['resource_id'],
                $request['data'] ?? ['external_note' => $request['external_note']]
            );
            $probe->checkpoint('committed', $attempt);
            return ['status' => 200, 'body' => [
                'links' => ArrayHelper::toArray($body['links']),
                'metadata' => ArrayHelper::toArray($body['metadata']),
            ]];
        },
        'folder_rename' => function () use ($request, $registry, $probe, &$attempt) {
            $folder = (new SnapshotFieldChangeService(null, null, $registry, $probe))->updateFolder(
                $request['folder_id'],
                function () use ($request) {
                    return ['name' => $request['name']];
                }
            );
            $probe->checkpoint('committed', $attempt);
            return ['status' => 200, 'body' => [
                'folder_id' => $folder->folder_id,
                'name' => $folder->name,
            ]];
        },
        'course_resource_order' => function () use ($courseResourceOrder, $probe, $request, &$attempt) {
            $body = $courseResourceOrder->reorderCourseResources($request['resources']);
            $probe->checkpoint('committed', $attempt);
            return ['status' => 200, 'body' => $body];
        },
        'resource_reuse' => function () use ($probe, $request) {
            return (new \app\services\ResourceReuseService($probe))->create([
                'offering_id' => $request['offering_id'],
                'resource_id' => $request['resource_id'],
            ]);
        },
        'copy_forward' => function () use ($probe, $request, &$attempt) {
            $body = (new \app\services\CourseCopyForwardService($probe))->reactivate(
                $request['course_id'],
                $request['course'] ?? null,
                $request['folio_course_id'] ?? '',
                $request['term_id'],
                $request['term_name'],
                $request['section_name'],
                $request['start_date'] ?? null,
                $request['end_date'] ?? null
            );
            $probe->checkpoint('committed', $attempt);
            return ['status' => 200, 'body' => $body];
        },
        'physical_upsert' => function () use ($db, $probe, $request, &$attempt) {
            $lock = new \app\services\PublicationDestinationLock();
            $physicalRegistry = new PublicationDestinationRegistry($db, $lock, null, $probe);
            $result = (new \app\services\PhysicalResourceReferenceMutationService(
                $lock,
                null,
                $physicalRegistry,
                null,
                $db,
                $probe
            ))->mutate(
                $request['data']['offering_id'],
                [$request['data']],
                \app\services\PhysicalResourceReferenceMutationService::MODE_UPSERT
            )[0];
            $probe->checkpoint('committed', $attempt);
            if ($result['errors']) {
                return ['status' => 400, 'body' => ['errors' => $result['errors']]];
            }
            return ['status' => 200, 'body' => [
                'reference_id' => (int)$result['reference']->reference_id,
            ]];
        },
    ];
    if (!isset($operations[$operation])) {
        throw new \RuntimeException('Unknown concurrency worker operation: ' . $operation);
    }
    $result = $depth > 0
        ? PublicationDestinationConcurrencyWorkerOps::nested($operations[$operation], $request, $db)
        : call_user_func($operations[$operation]);
    return json_decode(json_encode($result, JSON_UNESCAPED_SLASHES), true);
}

try {
    $result = runConcurrencyOperation($operation, $request, $db, $attempt);
    finishConcurrencyWorker($operation, $attempt, ['ok' => true, 'result' => $result]);
} catch (\Throwable $exception) {
    finishConcurrencyWorker($operation, $attempt, failureFrame($exception));
}
