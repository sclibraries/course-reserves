<?php

namespace app\services;

use Yii;

/** Locks every run version range before a flow delete decides whether runs exist. */
class FlowRunEligibility
{
    public function hasRuns($flowId)
    {
        return (bool)Yii::$app->db->createCommand(
            'SELECT 1 FROM item_flow_runs WHERE flow_id = :flow_id LIMIT 1 LOCK IN SHARE MODE',
            [':flow_id' => (int)$flowId]
        )->queryScalar();
    }
}
