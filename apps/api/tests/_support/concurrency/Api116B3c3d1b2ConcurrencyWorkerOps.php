<?php

/** Runs flow/group delete contenders without an enclosing worker transaction. */
class Api116B3c3d1b2ConcurrencyWorkerCommand extends PublicationDestinationConcurrencyCommand
{
    private static $observer;

    public static function setObserver($observer)
    {
        self::$observer = $observer;
    }

    public function execute()
    {
        $result = parent::execute();
        self::observe($this->getRawSql());
        return $result;
    }

    protected function queryInternal($method, $fetchMode = null)
    {
        try {
            return parent::queryInternal($method, $fetchMode);
        } finally {
            self::observe($this->getRawSql());
        }
    }

    private static function observe($sql)
    {
        if (self::$observer !== null) {
            call_user_func(self::$observer, $sql);
        }
    }
}

class Api116B3c3d1b2ConcurrencyWorkerOps
{
    private static $request;
    private static $paused = false;
    private static $levelBefore;

    public static function run(array $request, $db)
    {
        self::$request = $request;
        self::$paused = false;
        self::$levelBefore = self::level($db);
        if (self::$levelBefore !== 0) {
            throw new \RuntimeException('API-116B3c3d1b2 workers must start at transaction level zero.');
        }

        $db->commandClass = Api116B3c3d1b2ConcurrencyWorkerCommand::class;
        Api116B3c3d1b2ConcurrencyWorkerCommand::setObserver(function ($sql) {
            self::pauseAfterFirstLock($sql);
        });
        try {
            $result = self::invoke($request);
            return [
                'status' => $result['status'],
                'body' => $result['body'] ?? [],
                'transaction_level_before' => self::$levelBefore,
                'transaction_level_after' => self::level($db),
            ];
        } finally {
            Api116B3c3d1b2ConcurrencyWorkerCommand::setObserver(null);
        }
    }

    private static function invoke(array $request)
    {
        $actor = ['username' => $request['actor'], 'role' => 'admin'];
        if ($request['op'] === 'api116b3c3d1b2_delete') {
            return $request['kind'] === 'flow'
                ? (new \app\services\FlowAdminService())->deleteFlow($request['id'], $actor)
                : (new \app\services\StaffGroupService())->deleteGroup($request['id'], $actor);
        }
        if ($request['op'] === 'api116b3c3d1b2_mapping_put') {
            return $request['kind'] === 'material'
                ? (new \app\services\FlowAdminService())->putMapping(['mapping' => $request['mapping']], $actor)
                : (new \app\services\AccessPathMappingService())->putMapping(
                    ['mapping' => $request['mapping']], $actor
                );
        }
        throw new \RuntimeException('Unknown API-116B3c3d1b2 worker operation.');
    }

    private static function pauseAfterFirstLock($sql)
    {
        if (self::$paused || !preg_match(self::firstLockPattern(), $sql)) {
            return;
        }
        self::$paused = true;
        PublicationDestinationConcurrencyWire::write(STDOUT, [
            'op' => self::$request['op'],
            'attempt' => 1,
            'phase' => 'first_lock',
            'context' => ['sql' => $sql, 'transaction_level_before' => self::$levelBefore],
        ]);
        $answer = PublicationDestinationConcurrencyWire::read(STDIN);
        if (($answer['command'] ?? null) !== 'go' || ($answer['phase'] ?? null) !== 'first_lock'
            || (int)($answer['attempt'] ?? -1) !== 1) {
            throw new \RuntimeException('Worker received an invalid first-lock acknowledgement.');
        }
    }

    private static function firstLockPattern()
    {
        $op = self::$request['op'];
        $kind = self::$request['kind'];
        if ($op === 'api116b3c3d1b2_delete') {
            return $kind === 'flow'
                ? '/SELECT \* FROM `?flows`? WHERE id = .* LIMIT 1 FOR UPDATE/i'
                : '/SELECT \* FROM `?staff_groups`? WHERE id = .* LIMIT 1 FOR UPDATE/i';
        }
        return $kind === 'material'
            ? '/FROM material_types mt LEFT JOIN material_type_flows .*ORDER BY mt\.name ASC FOR UPDATE/i'
            : '/FROM access_path_flows ORDER BY access_path FOR UPDATE/i';
    }

    private static function level($db)
    {
        $transaction = $db->getTransaction();
        return $transaction !== null && $transaction->isActive ? $transaction->level : 0;
    }
}
