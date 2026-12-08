<?php

/** Shared synthetic state and SQL helpers for the API-116B3c3d1 concurrency cases. */
trait Api116B3c3d1InvalidatorSupport
{
    private function ready(array $item)
    {
        $this->tracker->insertPublicationState($item);
        \Yii::$app->db->createCommand()->update('submission_publication_state', [
            'state' => 'ready', 'readiness_source' => 'flow', 'readiness_reason' => 'Synthetic prior readiness',
            'readiness_revision' => 17, 'readiness_context_json' => '{"synthetic":true}',
        ], ['item_kind' => $item['kind'], 'item_id' => $item['id']])->execute();
    }

    private function stateRow(array $item)
    {
        return \Yii::$app->db->createCommand(
            'SELECT * FROM submission_publication_state WHERE item_kind = :kind AND item_id = :id',
            [':kind' => $item['kind'], ':id' => $item['id']]
        )->queryOne();
    }

    private function stateWriteCount(array $queries, array $item)
    {
        $pattern = '/^UPDATE `?submission_publication_state`?.*item_kind`?\s*=\s*[\'"]?'
            . preg_quote($item['kind'], '/') . '[\'"]?\s+AND\s+`?item_id`?\s*=\s*[\'"]?'
            . (int)$item['id'] . '[\'"]?/i';
        return count(array_filter($queries, function ($sql) use ($pattern) {
            return preg_match($pattern, $sql);
        }));
    }

    private function queriesContain(array $queries, $pattern)
    {
        foreach ($queries as $query) {
            if (preg_match($pattern, $query)) {
                return true;
            }
        }
        return false;
    }

    private function materialTypeIds()
    {
        $rows = \Yii::$app->db->createCommand(
            'SELECT material_type_id, name FROM material_types WHERE name IN ("ebook", "book")'
        )->queryAll();
        $ids = [];
        foreach ($rows as $row) {
            $ids[$row['name']] = (int)$row['material_type_id'];
        }
        \PHPUnit\Framework\Assert::assertArrayHasKey('ebook', $ids);
        \PHPUnit\Framework\Assert::assertArrayHasKey('book', $ids);
        return ['target' => $ids['ebook'], 'other' => $ids['book']];
    }

    private function materialMapping($flowId)
    {
        $rows = \Yii::$app->db->createCommand(
            'SELECT mt.name AS material_type, m.flow_id FROM material_types mt '
            . 'LEFT JOIN material_type_flows m ON m.material_type_id = mt.material_type_id ORDER BY mt.name'
        )->queryAll();
        foreach ($rows as &$row) {
            if ($row['material_type'] === 'ebook') {
                $row['flow_id'] = $flowId;
            } elseif ($row['flow_id'] !== null) {
                $row['flow_id'] = (int)$row['flow_id'];
            }
        }
        unset($row);
        return $rows;
    }

    private function accessMapping($groupId)
    {
        $existing = [];
        foreach (\Yii::$app->db->createCommand(
            'SELECT access_path, flow_id, group_id FROM access_path_flows'
        )->queryAll() as $row) {
            $existing[$row['access_path']] = $row;
        }
        $mapping = [];
        foreach (\app\services\AccessPathPolicy::PATHS as $path) {
            $row = $existing[$path] ?? ['access_path' => $path, 'flow_id' => null, 'group_id' => null];
            if ($row['flow_id'] !== null) {
                $row['flow_id'] = (int)$row['flow_id'];
            }
            $row['group_id'] = $path === 'purchase' ? $groupId
                : ($row['group_id'] === null ? null : (int)$row['group_id']);
            $mapping[] = $row;
        }
        return $mapping;
    }

    private function setMaterialFlow($typeId, $flowId)
    {
        $db = \Yii::$app->db;
        $db->createCommand()->delete('material_type_flows', ['material_type_id' => $typeId])->execute();
        $db->createCommand()->insert('material_type_flows', [
            'material_type_id' => $typeId, 'flow_id' => $flowId,
        ])->execute();
    }

    private function insertLegacyItem($writer, array $host, array $markers)
    {
        $writer->createCommand()->insert('submission_reuse_resources', array_merge([
            'submission_id' => $host['submission_id'],
            'faculty_notes' => 'Synthetic late legacy reuse row',
            'source_snapshot_json' => '{"title":"Synthetic late legacy reuse"}',
            'item_status' => 'pending',
        ], $markers))->execute();
        return ['id' => (int)$writer->getLastInsertID()];
    }

    private function insertFlow($id, $suffix)
    {
        $db = \Yii::$app->db;
        $db->createCommand()->insert('flows', [
            'id' => $id, 'name' => $this->prefix . $suffix,
            'description' => 'Synthetic invalidation test flow', 'created_by' => $this->actor,
        ])->execute();
        $db->createCommand()->insert('flow_versions', [
            'flow_id' => $id, 'version' => 1,
            'steps_json' => json_encode([['key' => 'done', 'kind' => 'finish', 'label' => 'Done',
                'finish_state' => 'prepared', 'outcomes' => []]]),
            'created_by' => $this->actor,
        ])->execute();
    }

    private function insertGroup($writer, $id, $name)
    {
        $writer->createCommand()->insert('staff_groups', [
            'id' => $id, 'name' => $name, 'description' => 'Synthetic current group', 'created_by' => $this->actor,
        ])->execute();
    }

    private function pinFormerWithOtherFlow($writer, array $item, $flowId)
    {
        $writer->createCommand()->insert('item_flow_runs', [
            'item_kind' => $item['kind'], 'item_id' => $item['id'], 'flow_id' => $flowId,
            'version' => 1, 'current_step_key' => null,
        ])->execute();
    }

    private function openWriter($db)
    {
        $writer = \Api116B1CommittedConnection::unforced($db);
        $writer->open();
        return $writer;
    }
}
