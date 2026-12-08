<?php

namespace app\services;

use app\models\FacultySubmission;
use app\models\Folder;
use app\models\SubmissionFolder;
use yii\web\BadRequestHttpException;
use yii\web\ServerErrorHttpException;

class SubmissionCourseScaffoldService
{
    public function ensureSubmissionCourseScaffold(FacultySubmission $submission, $currentReads = false)
    {
        if (empty($submission->offering_id) || empty($submission->folio_course_listing_id)) {
            throw new BadRequestHttpException('Submission must be linked to a course offering before scaffolding folders.');
        }

        $folders = $currentReads
            ? $this->submissionFoldersForUpdate($submission->submission_id)
            : SubmissionFolder::find()
                ->where(['submission_id' => $submission->submission_id])
                ->orderBy(['display_order' => SORT_ASC, 'folder_id' => SORT_ASC])
                ->all();

        $mappedFolders = [];
        foreach ($folders as $submissionFolder) {
            $courseFolder = $this->findOrCreateCourseFolder($submissionFolder->folder_name, $currentReads);
            if (!$courseFolder) {
                continue;
            }

            if ((int)$submissionFolder->course_folder_id !== (int)$courseFolder->folder_id) {
                $submissionFolder->course_folder_id = $courseFolder->folder_id;
                if (!$submissionFolder->save()) {
                    throw new ServerErrorHttpException('Failed to map submission folder: ' . json_encode($submissionFolder->getErrors()));
                }
            }

            $mappedFolders[] = [
                'submission_folder_id' => $submissionFolder->folder_id,
                'folder_name' => $submissionFolder->folder_name,
                'display_order' => (int)$submissionFolder->display_order,
                'course_folder_id' => (int)$courseFolder->folder_id,
            ];
        }

        return $mappedFolders;
    }

    private function submissionFoldersForUpdate($submissionId)
    {
        $rows = \Yii::$app->db->createCommand(
            'SELECT * FROM {{%submission_folders}} WHERE [[submission_id]] = :id '
            . 'ORDER BY [[display_order]], [[folder_id]] FOR UPDATE',
            [':id' => (int)$submissionId]
        )->queryAll();
        $folders = [];
        foreach ($rows as $row) {
            $folder = SubmissionFolder::instantiate($row);
            SubmissionFolder::populateRecord($folder, $row);
            $folder->afterFind();
            $folders[] = $folder;
        }
        return $folders;
    }

    public function findOrCreateCourseFolder($folderName, $currentRead = false)
    {
        $folderName = trim((string)$folderName);
        if ($folderName === '') {
            return null;
        }

        $folder = $currentRead
            ? $this->findCourseFolderForUpdate($folderName)
            : Folder::findOne(['name' => $folderName]);
        if ($folder) {
            return $folder;
        }

        $folder = new Folder();
        $folder->name = $folderName;

        if (!$folder->save()) {
            throw new ServerErrorHttpException('Failed to create course folder: ' . json_encode($folder->getErrors()));
        }

        return $folder;
    }

    private function findCourseFolderForUpdate($folderName)
    {
        $row = \Yii::$app->db->createCommand(
            'SELECT * FROM {{%folders}} WHERE [[name]] = :name LIMIT 1 FOR UPDATE',
            [':name' => $folderName]
        )->queryOne();
        if (!$row) return null;

        $folder = Folder::instantiate($row);
        Folder::populateRecord($folder, $row);
        $folder->afterFind();
        return $folder;
    }
}
