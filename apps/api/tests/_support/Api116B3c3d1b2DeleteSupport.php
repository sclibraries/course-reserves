<?php

/** Shared synthetic parents, mapping snapshots, and assertions for delete retry coverage. */
trait Api116B3c3d1b2DeleteSupport
{
    private function newFlow($suffix)
    {
        $id = $this->insertFlow(null, $suffix);
        $this->flowIds[] = $id;
        return $id;
    }

    private function newGroup($suffix)
    {
        $id = $this->insertGroup(\Yii::$app->db, null, $this->prefix . $suffix);
        $this->groupIds[] = $id;
        return $id;
    }

    private function mappingRows($table)
    {
        $order = $table === 'material_type_flows' ? 'material_type_id' : 'access_path';
        return \Yii::$app->db->createCommand('SELECT * FROM ' . $table . ' ORDER BY ' . $order)->queryAll();
    }

    private function restoreMappings($db)
    {
        foreach ([
            ['material_type_flows', $this->materialMappings], ['access_path_flows', $this->accessMappings],
        ] as list($table, $rows)) {
            if ($rows === null) {
                continue;
            }
            $db->createCommand()->delete($table)->execute();
            foreach ($rows as $row) {
                $db->createCommand()->insert($table, $row)->execute();
            }
        }
    }

    private function persistAccessGroup($groupId)
    {
        $db = \Yii::$app->db;
        $row = $db->createCommand(
            'SELECT flow_id FROM access_path_flows WHERE access_path = :path', [':path' => 'purchase']
        )->queryOne();
        $db->createCommand()->delete('access_path_flows', ['access_path' => 'purchase'])->execute();
        $db->createCommand()->insert('access_path_flows', [
            'access_path' => 'purchase', 'flow_id' => $row ? $row['flow_id'] : null, 'group_id' => $groupId,
        ])->execute();
    }

    private function mappedParent($material, $typeId)
    {
        $column = $material ? 'flow_id' : 'group_id';
        $table = $material ? 'material_type_flows' : 'access_path_flows';
        $where = $material ? 'material_type_id = :id' : 'access_path = "purchase"';
        $params = $material ? [':id' => $typeId] : [];
        $value = \Yii::$app->db->createCommand(
            'SELECT ' . $column . ' FROM ' . $table . ' WHERE ' . $where, $params
        )->queryScalar();
        return $value === false || $value === null ? null : (int)$value;
    }

    private function rowCount($kind, $id)
    {
        $table = $kind === 'flow' ? 'flows' : 'staff_groups';
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE id = :id', [':id' => $id]
        )->queryScalar();
    }

    private function deleteEventCount($kind)
    {
        $table = $kind === 'flow' ? 'workflow_events' : 'staff_group_events';
        $type = $kind === 'flow' ? 'flow_deleted' : 'group_deleted';
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE actor_username = :actor AND event_type = :type',
            [':actor' => $this->actor, ':type' => $type]
        )->queryScalar();
    }
}
