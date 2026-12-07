<?php

namespace app\services;

use app\models\Folder;
use app\models\MaterialTypes;
use yii\base\Model;
use yii\web\NotFoundHttpException;
use yii\web\ServerErrorHttpException;

/** Changes folder and material-type fields while keeping published attachment snapshots current. */
class SnapshotFieldChangeService
{
    private $destinationLocks;
    private $lookup;
    private $registry;

    public function __construct($destinationLocks = null, $lookup = null, $registry = null)
    {
        $this->destinationLocks = $destinationLocks ?: new PublicationDestinationLock();
        $this->lookup = $lookup ?: new PublicationDestinationLookup();
        $this->registry = $registry ?: new PublicationDestinationRegistry();
    }

    public function updateFolder($requestedId, array $data, $scenario = Model::SCENARIO_DEFAULT)
    {
        $folderId = PublicationDestinationLock::positiveId($requestedId);
        return $this->withFolder($folderId, $requestedId, function ($folder, array $destinationIds) use ($data, $scenario) {
            $folder->scenario = $scenario;
            $folder->load($data, '');
            $saved = $folder->save();
            if (!$saved && !$folder->hasErrors()) {
                throw new ServerErrorHttpException('Failed to update the object for unknown reason.');
            }
            if ($saved) {
                $this->registry->refresh($destinationIds);
            }
            return $folder;
        });
    }

    public function deleteFolder($requestedId)
    {
        $folderId = PublicationDestinationLock::positiveId($requestedId);
        return $this->withFolder($folderId, $requestedId, function ($folder, array $destinationIds) {
            if ($folder->delete() === false) {
                throw new ServerErrorHttpException('Failed to delete the object for unknown reason.');
            }
            $this->registry->refresh($destinationIds);
            return true;
        });
    }

    public function deleteMaterialType($requestedId)
    {
        $materialTypeId = PublicationDestinationLock::positiveId($requestedId);
        return $this->withMaterialType($materialTypeId, $requestedId, function ($materialType, array $destinationIds) {
            if ($materialType->delete() === false) {
                throw new ServerErrorHttpException('Failed to delete the object for unknown reason.');
            }
            $this->registry->refresh($destinationIds);
            return true;
        });
    }

    private function withFolder($folderId, $requestedId, callable $change)
    {
        return Transactional::retrying(function () use ($folderId, $requestedId, $change) {
            $discovered = $this->lookup->discoverFolder($folderId);
            $this->destinationLocks->lock(['offering_ids' => $discovered['offering_ids']]);
            $current = $this->lookup->forFolder($folderId);
            $this->assertOfferingSet($discovered, $current);

            $folder = $this->lockedFolder($folderId, $requestedId);
            $current = $this->lookup->forFolder($folderId);
            $this->assertOfferingSet($discovered, $current);
            return call_user_func($change, $folder, $current['destination_ids']);
        });
    }

    private function withMaterialType($materialTypeId, $requestedId, callable $change)
    {
        return Transactional::retrying(function () use ($materialTypeId, $requestedId, $change) {
            $discovered = $this->lookup->discoverMaterialType($materialTypeId);
            $this->destinationLocks->lock(['offering_ids' => $discovered['offering_ids']]);
            $current = $this->lookup->forMaterialType($materialTypeId);
            $this->assertOfferingSet($discovered, $current);

            $materialType = $this->lockedMaterialType($materialTypeId, $requestedId);
            $current = $this->lookup->forMaterialType($materialTypeId);
            $this->assertOfferingSet($discovered, $current);
            return call_user_func($change, $materialType, $current['destination_ids']);
        });
    }

    private function assertOfferingSet(array $discovered, array $current)
    {
        if (array_diff($current['offering_ids'], $discovered['offering_ids'])) {
            throw new ItemAssociationChanged('The affected offering set grew during snapshot refresh.');
        }
    }

    private function lockedFolder($folderId, $requestedId)
    {
        $folder = $folderId === null ? null : Folder::findBySql(
            'SELECT * FROM folders WHERE folder_id = :id FOR UPDATE', [':id' => $folderId]
        )->one();
        if ($folder === null) {
            throw new NotFoundHttpException('Object not found: ' . $requestedId);
        }
        return $folder;
    }

    private function lockedMaterialType($materialTypeId, $requestedId)
    {
        $materialType = $materialTypeId === null ? null : MaterialTypes::findBySql(
            'SELECT * FROM material_types WHERE material_type_id = :id FOR UPDATE', [':id' => $materialTypeId]
        )->one();
        if ($materialType === null) {
            throw new NotFoundHttpException('Object not found: ' . $requestedId);
        }
        return $materialType;
    }
}
