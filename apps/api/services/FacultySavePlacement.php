<?php

namespace app\services;

use app\models\SubmissionNewResource;
use Yii;

/** Computes append placement and writes changed placement columns. */
class FacultySavePlacement
{
    public function forCreate(SubmissionNewResource $item, $folderId, array $context)
    {
        $grouped = $this->group($context);
        $target = $this->target($folderId, $context, $grouped);
        return $this->place($item, $folderId, $target, $grouped, $context);
    }

    public function forFolderCreate(array $context)
    {
        $grouped = $this->group($context);
        list($displayOrder, $changes) = $this->rootOrder($grouped['root'], $grouped, $context);
        return ['display_order' => $displayOrder, 'changes' => $changes];
    }

    public function forMove(SubmissionNewResource $item, $folderId, array $context)
    {
        $grouped = $this->group($context);
        $sourceId = $grouped['containers']['new'][(int)$item->id] ?? null;
        if ($sourceId !== null) {
            $this->ensure(!$this->folderGroup($grouped, $sourceId)['ambiguous'], 'folder_ambiguous');
        }
        $target = $this->target($folderId, $context, $grouped);
        return $this->place($item, $folderId, $target, $grouped, $context);
    }

    private function target($folderId, array $context, array $grouped)
    {
        if ($folderId === null) {
            return null;
        }
        $folderId = (int)$folderId;
        $this->ensure(isset($context['folders'][$folderId]), 'unknown_folder');
        $group = $this->folderGroup($grouped, $folderId);
        $this->ensure(!$group['ambiguous'], 'folder_ambiguous');
        return $context['folders'][$folderId];
    }

    private function place(SubmissionNewResource $item, $folderId, $target, array $grouped, array $context)
    {
        $references = $target === null
            ? $grouped['root']
            : $this->folderGroup($grouped, (int)$folderId)['items'];
        $references = array_values(array_filter($references, function ($reference) use ($item) {
            return $reference['kind'] !== 'new' || (int)$reference['id'] !== (int)$item->id;
        }));

        if ($target === null) {
            list($displayOrder, $changed, $updates) = $this->rootOrder($references, $grouped, $context);
            $placement = ['folder_name' => null, 'position_in_folder' => null, 'display_order' => $displayOrder];
        } else {
            list($position, $changed, $updates) = $this->folderPosition($references, $context);
            $placement = [
                'folder_name' => $target['folder_name'], 'position_in_folder' => $position,
                'display_order' => $target['display_order'],
            ];
        }

        if ($item->getIsNewRecord()) {
            foreach ($placement as $column => $value) {
                $item->$column = $value;
            }
        } else {
            $moved = false;
            foreach ($placement as $column => $value) {
                $moved = $this->writePlacement(
                    ['kind' => 'new', 'id' => (int)$item->id], $column, $value, $context
                ) !== null || $moved;
            }
            if ($moved) {
                $changed[] = ['kind' => 'new', 'id' => (int)$item->id];
            }
        }
        return ['changes' => $changed, 'updates' => $updates];
    }

    private function folderPosition(array $references, array $context)
    {
        $positions = array_map(function ($reference) use ($context) {
            return $this->row($reference, $context)['position_in_folder'];
        }, $references);
        if (in_array(null, $positions, true)) {
            list($changed, $updates) = $this->numberMembers($references, 'position_in_folder', $context);
            return [count($references) + 1, $changed, $updates];
        }
        return [(empty($positions) ? 0 : max(array_map('intval', $positions))) + 1, [], []];
    }

    private function rootOrder(array $references, array $grouped, array $context)
    {
        $members = $this->rootMembers($references, $grouped, $context);
        $orders = array_map(function ($reference) use ($context) {
            return $this->row($reference, $context)['display_order'];
        }, $members);
        if (in_array(null, $orders, true)) {
            list($changed, $updates) = $this->numberMembers($members, 'display_order', $context);
            return [count($members) + 1, $changed, $updates];
        }

        return [(empty($orders) ? 0 : max(array_map('intval', $orders))) + 1, [], []];
    }

    public function rootMembers(array $references, array $grouped, array $context)
    {
        $members = [];
        foreach ($grouped['folders'] as $folder) {
            $members[] = ['kind' => 'folder', 'id' => (int)$folder['folder_id']];
        }
        foreach ($references as $reference) {
            $members[] = $reference;
        }
        foreach ($members as $index => $member) {
            $members[$index]['stable_order'] = $index;
        }
        usort($members, function ($left, $right) use ($context) {
            $leftOrder = $this->row($left, $context)['display_order'];
            $rightOrder = $this->row($right, $context)['display_order'];
            if ($leftOrder === null || $rightOrder === null) {
                if ($leftOrder !== $rightOrder) {
                    return $leftOrder === null ? 1 : -1;
                }
            } elseif ((int)$leftOrder !== (int)$rightOrder) {
                return (int)$leftOrder <=> (int)$rightOrder;
            }
            if ($left['kind'] === 'folder' && $right['kind'] !== 'folder') {
                return -1;
            }
            if ($left['kind'] !== 'folder' && $right['kind'] === 'folder') {
                return 1;
            }
            return $left['stable_order'] <=> $right['stable_order'];
        });
        return array_map(function ($member) {
            unset($member['stable_order']);
            return $member;
        }, $members);
    }

    private function numberMembers(array $references, $column, array $context)
    {
        $changed = [];
        $updates = [];
        foreach ($references as $index => $reference) {
            $value = $index + 1;
            $update = $this->writePlacement($reference, $column, $value, $context);
            if ($update !== null) {
                $updates[] = $update;
                if ($reference['kind'] !== 'folder') {
                    $changed[] = $reference;
                }
            }
        }
        return [$changed, $updates];
    }

    public function writePlacement(array $reference, $column, $value, array &$context)
    {
        $id = (int)$reference['id'];
        $row = $this->row($reference, $context);
        $same = $column === 'folder_name' ? $row[$column] === $value
            : ($row[$column] !== null && (int)$row[$column] === (int)$value);
        if ($same) {
            return null;
        }

        $table = $reference['kind'] === 'folder' ? 'submission_folders'
            : ($reference['kind'] === 'new' ? 'submission_new_resources' : 'submission_reuse_resources');
        $key = $reference['kind'] === 'folder' ? 'folder_id' : 'id';
        $values = [$column => $value];
        if ($reference['kind'] === 'new') {
            $values['updated_at'] = date('Y-m-d H:i:s');
        }
        $updated = Yii::$app->db->createCommand()->update($table, $values, [$key => $id])->execute();
        if ($updated !== 1) {
            $target = $reference['kind'] === 'folder' ? 'folder' : 'item';
            throw new \RuntimeException('Failed to save faculty ' . $target . ' placement.');
        }
        if ($reference['kind'] === 'folder') {
            $context['folders'][$id][$column] = $value;
        } elseif ($reference['kind'] === 'new') {
            $context['items']['new'][$id]->$column = $value;
            $context['items']['new'][$id]->updated_at = $values['updated_at'];
        } else {
            $context['items']['reuse'][$id][$column] = $value;
        }
        return ['kind' => $reference['kind'], 'id' => $id, 'column' => $column, 'value' => $value];
    }

    private function row(array $reference, array $context)
    {
        if ($reference['kind'] === 'folder') {
            return $context['folders'][$reference['id']];
        }
        $item = $context['items'][$reference['kind']][$reference['id']];
        return $reference['kind'] === 'new' ? $item->getAttributes() : $item;
    }

    private function group(array $context)
    {
        $items = [
            'new' => array_map(function ($item) {
                return $item->getAttributes();
            }, $context['items']['new']),
            'reuse' => $context['items']['reuse'],
        ];
        return (new FacultyFolderGrouping())->group(array_values($context['folders']), $items);
    }

    private function folderGroup(array $grouped, $folderId)
    {
        foreach ($grouped['folders'] as $folder) {
            if ((int)$folder['folder_id'] === (int)$folderId) {
                return $folder;
            }
        }
        throw new \DomainException('unknown_folder');
    }

    private function ensure($condition, $code)
    {
        if (!$condition) {
            throw new \DomainException($code);
        }
    }
}
