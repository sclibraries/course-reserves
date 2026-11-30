<?php

namespace app\services;

use app\models\SubmissionNewResource;
use Yii;

/** Appends new or moved items using the membership and order shown by FacultyFolderGrouping. */
class FacultySavePlacement
{
    public function forCreate(SubmissionNewResource $item, $folderId, array $context)
    {
        $grouped = $this->group($context);
        $target = $this->target($folderId, $context, $grouped);
        return $this->place($item, $folderId, $target, $grouped, $context);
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
        $old = [$item->folder_name, $item->position_in_folder, $item->display_order];
        $references = $target === null
            ? $grouped['root']
            : $this->folderGroup($grouped, (int)$folderId)['items'];
        $references = array_values(array_filter($references, function ($reference) use ($item) {
            return $reference['kind'] !== 'new' || (int)$reference['id'] !== (int)$item->id;
        }));

        if ($target === null) {
            list($displayOrder, $changed, $updates) = $this->rootOrder($references, $context);
            $item->folder_name = null;
            $item->position_in_folder = null;
            $item->display_order = $displayOrder;
        } else {
            list($position, $changed, $updates) = $this->folderPosition($references, $context);
            $item->folder_name = $target['folder_name'];
            $item->position_in_folder = $position;
            $item->display_order = $target['display_order'];
        }

        if ($old !== [$item->folder_name, $item->position_in_folder, $item->display_order]) {
            if (!$item->getIsNewRecord()) {
                // Context rows are locked; validation defaults must not rewrite NULL placement or old content.
                if (!$item->save(false)) {
                    throw new \RuntimeException('Failed to save faculty item placement: ' . json_encode($item->errors));
                }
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
            $changed = [];
            $updates = [];
            foreach ($references as $index => $reference) {
                $position = $index + 1;
                $row = $this->row($reference, $context);
                if ($row['position_in_folder'] === null || (int)$row['position_in_folder'] !== $position) {
                    $updates[] = $this->update($reference, 'position_in_folder', $position, $context);
                    $changed[] = $reference;
                }
            }
            return [count($references) + 1, $changed, $updates];
        }
        return [(empty($positions) ? 0 : max(array_map('intval', $positions))) + 1, [], []];
    }

    private function rootOrder(array $references, array $context)
    {
        $orders = array_map(function ($reference) use ($context) {
            return $this->row($reference, $context)['display_order'];
        }, $references);
        $changed = [];
        $updates = [];
        if (in_array(null, $orders, true)) {
            foreach ($references as $index => $reference) {
                $order = $index + 1;
                $row = $this->row($reference, $context);
                if ($row['display_order'] === null || (int)$row['display_order'] !== $order) {
                    $updates[] = $this->update($reference, 'display_order', $order, $context);
                    $changed[] = $reference;
                }
            }
            $orders = range(1, count($references));
        }

        $folderOrders = array_column($context['folders'], 'display_order');
        if (in_array(null, $folderOrders, true)) {
            return [null, $changed, $updates];
        }
        $orders = array_merge($orders, array_filter($folderOrders, function ($value) {
            return $value !== null;
        }));
        return [(empty($orders) ? 0 : max(array_map('intval', $orders))) + 1, $changed, $updates];
    }

    private function update(array $reference, $column, $value, array $context)
    {
        if ($reference['kind'] === 'new') {
            $item = $context['items']['new'][$reference['id']];
            $item->$column = $value;
            // This is a placement-only update on a locked row; leave its old content untouched.
            if (!$item->save(false)) {
                throw new \RuntimeException('Failed to save faculty item placement: ' . json_encode($item->errors));
            }
            return ['kind' => 'new', 'id' => (int)$reference['id'], 'column' => $column, 'value' => $value];
        }
        $updated = Yii::$app->db->createCommand()->update(
            'submission_reuse_resources', [$column => $value], ['id' => (int)$reference['id']]
        )->execute();
        if ($updated !== 1) {
            throw new \RuntimeException('Failed to save faculty item placement.');
        }
        return ['kind' => 'reuse', 'id' => (int)$reference['id'], 'column' => $column, 'value' => $value];
    }

    private function row(array $reference, array $context)
    {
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
