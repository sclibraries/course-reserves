<?php

/** Adds deterministic post-query hooks for current-read concurrency cases. */
class Api116B3c3c1InterleavingCommand extends \yii\db\Command
{
    private static $observer;

    public static function setObserver($observer)
    {
        self::$observer = $observer;
    }

    public function execute()
    {
        $sql = $this->getRawSql();
        $result = parent::execute();
        if (self::$observer !== null) call_user_func(self::$observer, $sql);
        return $result;
    }

    protected function queryInternal($method, $fetchMode = null)
    {
        $sql = $this->getRawSql();
        $result = parent::queryInternal($method, $fetchMode);
        if (self::$observer !== null) call_user_func(self::$observer, $sql);
        return $result;
    }
}
