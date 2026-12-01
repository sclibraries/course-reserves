<?php

namespace app\services;

use app\models\SubmissionFolder;

/** Applies folder operations used by a submitted faculty save. */
class FacultyFolderOperations
{
    private $placement;

    public function __construct($placement = null)
    {
        $this->placement = $placement ?: new FacultySavePlacement();
    }

    public function create($submissionId, array $operation, array $context)
    {
        $name = $operation['name'];
        $clash = FolderNames::clash([$name], $context['grouping']['orphan_names']);
        if ($clash !== null) {
            return ['clash' => $clash];
        }
        foreach ($context['folders'] as $folder) {
            $clash = FolderNames::clash([$folder['folder_name'], $name]);
            if ($clash !== null) {
                return ['clash' => $clash];
            }
        }

        $placement = $this->placement->forFolderCreate($context);
        $folder = new SubmissionFolder();
        $folder->submission_id = (int)$submissionId;
        $folder->folder_name = $name;
        $folder->display_order = $placement['display_order'];
        // Validation applies the model's 999 default, so preserve the computed order.
        if (!$folder->save(false)) {
            throw new \RuntimeException('Failed to create faculty folder: ' . json_encode($folder->errors));
        }

        return [
            'id' => (int)$folder->folder_id,
            'placement_changes' => $placement['changes'],
        ];
    }
}
