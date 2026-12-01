<?php

namespace app\services;

use Yii;
use app\models\SubmissionFolder;

/** Applies folder operations used by a submitted faculty save. */
class FacultyFolderOperations
{
    private const EXISTING_FOLDER_OPERATIONS = ['rename_folder', 'delete_folder'];

    private $placement;
    private $contexts;

    public function __construct($placement = null, $contexts = null)
    {
        $this->placement = $placement ?: new FacultySavePlacement();
        $this->contexts = $contexts ?: new FacultySaveContext();
    }

    public function validate(array $context, array $operations)
    {
        $foldersById = array_column($context['grouping']['folders'], null, 'folder_id');
        foreach ($operations as $operation) {
            if (in_array($operation['op'], self::EXISTING_FOLDER_OPERATIONS, true)
                && !isset($context['folders'][(int)$operation['id']])) {
                throw new \DomainException('unknown_folder');
            }
        }

        foreach ($operations as $operation) {
            if (!in_array($operation['op'], self::EXISTING_FOLDER_OPERATIONS, true)) {
                continue;
            }
            $id = (int)$operation['id'];
            if ($foldersById[$id]['ambiguous']) {
                throw new \DomainException('folder_ambiguous');
            }
        }

        foreach ($operations as $operation) {
            if (!in_array($operation['op'], self::EXISTING_FOLDER_OPERATIONS, true)) {
                continue;
            }
            $id = (int)$operation['id'];
            $folder = $context['folders'][$id];
            foreach ($context['folders'] as $otherId => $other) {
                if ((int)$otherId !== $id && $other['folder_name'] !== $folder['folder_name']
                    && FolderNames::clash([$other['folder_name'], $folder['folder_name']]) !== null) {
                    throw new \DomainException('folder_name_shared');
                }
            }
        }
    }

    public function apply($submissionId, array $operations, array $context, $now)
    {
        $created = [];
        $placementChanges = [];
        $changed = false;
        foreach (['delete_folder', 'rename_folder', 'create_folder'] as $phase) {
            foreach ($operations as $operation) {
                if ($operation['op'] !== $phase) {
                    continue;
                }
                if ($phase === 'delete_folder') {
                    $result = ['placement_changes' => $this->delete($operation['id'], $context), 'changed' => true];
                } elseif ($phase === 'rename_folder') {
                    $result = $this->rename($operation, $context);
                } else {
                    $result = $this->create($submissionId, $operation, $context);
                }
                if (isset($result['clash'])) {
                    return ['clash' => $result['clash']];
                }
                if ($phase === 'create_folder') {
                    $created[$operation['client_key']] = $result['id'];
                    $result['changed'] = true;
                }

                if (!$result['changed']) {
                    continue;
                }
                $changed = true;
                $placementChanges = array_merge($placementChanges, $result['placement_changes']);
                $context = $this->reload($submissionId, $now);
            }
        }

        return [
            'created' => $created,
            'placement_changes' => $placementChanges,
            'context' => $context,
            'changed' => $changed,
        ];
    }

    private function create($submissionId, array $operation, array $context)
    {
        $clash = $this->nameClash($operation['name'], $context);
        if ($clash !== null) {
            return ['clash' => $clash];
        }

        $placement = $this->placement->forFolderCreate($context);
        $folder = new SubmissionFolder();
        $folder->submission_id = (int)$submissionId;
        $folder->folder_name = $operation['name'];
        $folder->display_order = $placement['display_order'];
        // Validation applies the model's 999 default, so preserve the computed order.
        if (!$folder->save(false)) {
            throw new \RuntimeException('Failed to create faculty folder: ' . json_encode($folder->errors));
        }

        return ['id' => (int)$folder->folder_id, 'placement_changes' => $placement['changes']];
    }

    private function rename(array $operation, array $context)
    {
        $id = (int)$operation['id'];
        $folder = $context['folders'][$id];
        if ($folder['folder_name'] === $operation['name']) {
            return ['changed' => false, 'placement_changes' => []];
        }
        $clash = $this->nameClash($operation['name'], $context, $id);
        if ($clash !== null) {
            return ['clash' => $clash];
        }
        if (Yii::$app->db->createCommand()->update(
            'submission_folders', ['folder_name' => $operation['name']], ['folder_id' => $id]
        )->execute() !== 1) {
            throw new \RuntimeException('Failed to rename faculty folder.');
        }

        $changes = [];
        foreach ($this->folderItems($context, $id) as $member) {
            if ($member['kind'] !== 'new') {
                throw new \LogicException('A legacy reuse member cannot be renamed in a submitted folder.');
            }
            $item = $context['items']['new'][$member['id']];
            $item->folder_name = $operation['name'];
            if (!$item->save(false)) {
                throw new \RuntimeException('Failed to rename faculty folder item: ' . json_encode($item->errors));
            }
            $changes[] = $member;
        }
        return ['changed' => true, 'placement_changes' => $changes];
    }

    private function delete($folderId, array &$context)
    {
        $changes = [];
        foreach ($this->folderItems($context, $folderId) as $member) {
            if ($member['kind'] !== 'new') {
                throw new \LogicException('A legacy reuse member cannot be moved from a submitted folder.');
            }
            $placed = $this->placement->forMove($context['items']['new'][$member['id']], null, $context);
            $changes = array_merge($changes, $placed['changes']);
            $context = $this->reload($context['submission']->submission_id, $context['evaluated_at']);
        }
        if (Yii::$app->db->createCommand()->delete('submission_folders', ['folder_id' => (int)$folderId])->execute() !== 1) {
            throw new \RuntimeException('Failed to delete faculty folder.');
        }
        return $changes;
    }

    private function nameClash($name, array $context, $exceptFolderId = null)
    {
        $clash = FolderNames::clash([$name], $context['grouping']['orphan_names']);
        if ($clash !== null) {
            return $clash;
        }
        foreach ($context['folders'] as $id => $folder) {
            if ($exceptFolderId !== null && (int)$id === (int)$exceptFolderId) {
                continue;
            }
            $clash = FolderNames::clash([$folder['folder_name'], $name]);
            if ($clash !== null) {
                return $clash;
            }
        }
        return null;
    }

    private function folderItems(array $context, $folderId)
    {
        foreach ($context['grouping']['folders'] as $folder) {
            if ((int)$folder['folder_id'] === (int)$folderId) {
                return $folder['items'];
            }
        }
        throw new \DomainException('unknown_folder');
    }

    private function reload($submissionId, $now)
    {
        return $this->contexts->load($submissionId, $now);
    }
}
