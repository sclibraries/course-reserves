<?php

/** Shared database assertions for copy-forward functional and concurrency tests. */
class Api116B3c1b3CopyForwardAssertions
{
    public static function pairCount($offeringId, $resourceId, $db = null)
    {
        $db = $db ?: \Yii::$app->db;
        return (int)$db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE offering_id = :offering_id AND resource_id = :resource_id',
            [':offering_id' => $offeringId, ':resource_id' => $resourceId]
        )->queryScalar();
    }

    public static function publicationCounts($db = null)
    {
        $db = $db ?: \Yii::$app->db;
        $counts = [];
        foreach ([
            'publication_destinations', 'publication_attachments', 'submission_publication_state', 'workflow_events',
        ] as $table) {
            $counts[$table] = (int)$db->createCommand('SELECT COUNT(*) FROM ' . $table)->queryScalar();
        }
        return $counts;
    }
}
