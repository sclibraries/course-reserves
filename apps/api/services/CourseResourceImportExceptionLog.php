<?php

namespace app\services;

class CourseResourceImportExceptionLog
{
    public static function message(ItemContention $exception)
    {
        $cause = $exception->getPrevious() ?: $exception;
        $chain = [];
        for (; $cause !== null; $cause = $cause->getPrevious()) {
            $mysqlCode = 'none';
            if ($cause instanceof \yii\db\Exception || $cause instanceof \PDOException) {
                $mysqlCode = (string)(int)($cause->errorInfo[1] ?? 0);
            }
            $chain[] = get_class($cause) . ' mysql_code=' . $mysqlCode . ' message=' . $cause->getMessage();
        }
        return 'Resource import failed reference=' . $exception->reference . ' cause=' . implode(' <- ', $chain);
    }
}
