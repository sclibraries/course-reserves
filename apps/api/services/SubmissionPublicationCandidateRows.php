<?php

namespace app\services;

use Yii;

/** Selects complete publication invalidation sets with current reads. */
class SubmissionPublicationCandidateRows
{
    public function materialTypes(array $ids)
    {
        $params = [];
        $holders = SqlInList::placeholders($ids, 'type_', $params);
        $newType = $this->effectiveType('new');
        $reuseType = $this->effectiveType('reuse');
        return $this->rows(
            'SELECT item.id, item.submission_id FROM faculty_submissions s STRAIGHT_JOIN '
            . 'submission_new_resources item ON item.submission_id = s.submission_id '
            . 'WHERE ' . $newType . ' IN (' . $holders . ') ORDER BY s.submission_id, item.id FOR UPDATE',
            $params,
            'SELECT item.id, item.submission_id FROM faculty_submissions s STRAIGHT_JOIN '
            . 'submission_reuse_resources item ON item.submission_id = s.submission_id '
            . 'WHERE ' . $reuseType . ' IN (' . $holders . ') ORDER BY s.submission_id, item.id FOR UPDATE',
            $params
        );
    }

    public function accessPaths(array $paths)
    {
        $params = [];
        $holders = SqlInList::placeholders($paths, 'path_', $params);
        return $this->rows(
            'SELECT item.id, item.submission_id FROM faculty_submissions s STRAIGHT_JOIN '
            . 'submission_new_resources item ON item.submission_id = s.submission_id '
            . 'WHERE item.access_path IN (' . $holders . ') ORDER BY s.submission_id, item.id FOR UPDATE',
            $params,
            'SELECT item.id, item.submission_id FROM faculty_submissions s STRAIGHT_JOIN '
            . 'submission_reuse_resources item ON item.submission_id = s.submission_id '
            . 'WHERE item.access_path IN (' . $holders . ') ORDER BY s.submission_id, item.id FOR UPDATE',
            $params
        );
    }

    public function unpinnedFlowItems($flowId)
    {
        $newType = $this->effectiveType('new');
        $reuseType = $this->effectiveType('reuse');
        $params = [':flow_id' => (int)$flowId];
        return $this->rows(
            'SELECT item.id, item.submission_id FROM faculty_submissions s STRAIGHT_JOIN '
            . 'submission_new_resources item ON item.submission_id = s.submission_id '
            . 'WHERE EXISTS (SELECT 1 FROM material_type_flows mapping WHERE mapping.material_type_id = '
            . $newType . ' AND mapping.flow_id = :flow_id LOCK IN SHARE MODE) '
            . 'AND NOT EXISTS (SELECT 1 FROM item_flow_runs run '
            . 'WHERE run.item_kind = "new" AND run.item_id = item.id LOCK IN SHARE MODE) '
            . 'ORDER BY s.submission_id, item.id FOR UPDATE',
            $params,
            'SELECT item.id, item.submission_id FROM faculty_submissions s STRAIGHT_JOIN '
            . 'submission_reuse_resources item ON item.submission_id = s.submission_id '
            . 'WHERE EXISTS (SELECT 1 FROM material_type_flows mapping WHERE mapping.material_type_id = '
            . $reuseType . ' AND mapping.flow_id = :flow_id LOCK IN SHARE MODE) '
            . 'AND NOT EXISTS (SELECT 1 FROM item_flow_runs run '
            . 'WHERE run.item_kind = "reuse" AND run.item_id = item.id LOCK IN SHARE MODE) '
            . 'ORDER BY s.submission_id, item.id FOR UPDATE',
            $params
        );
    }

    private function effectiveType($kind)
    {
        $sourceId = $kind === 'new'
            ? SourceResourceId::sqlValue('item.source_resource_id')
            : 'item.source_resource_id';
        $sourceType = '(SELECT source.material_type_id FROM resources source WHERE source.resource_id = '
            . $sourceId . ' LOCK IN SHARE MODE)';
        return 'COALESCE(' . EffectiveMaterialType::sql('item') . ', ' . $sourceType . ')';
    }

    private function rows($newSql, array $newParams, $reuseSql, array $reuseParams)
    {
        $rows = [];
        foreach ([
            'new' => [$newSql, $newParams],
            'reuse' => [$reuseSql, $reuseParams],
        ] as $kind => $query) {
            foreach (Yii::$app->db->createCommand($query[0], $query[1])->queryAll() as $row) {
                $rows[] = [
                    'kind' => $kind,
                    'id' => (int)$row['id'],
                    'submission_id' => (int)$row['submission_id'],
                ];
            }
        }
        return $rows;
    }
}
