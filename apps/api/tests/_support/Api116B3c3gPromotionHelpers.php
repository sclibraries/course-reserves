<?php

class Api116B3c3gPromotionFolioService
{
    public function searchTerms()
    {
        return [[
            'id' => 'synthetic-api116b3c3g-term',
            'name' => 'Synthetic API-116B3c3g term',
            'startDate' => '2099-01-01',
            'endDate' => '2099-12-31',
        ]];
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
