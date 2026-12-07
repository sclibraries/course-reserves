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
    private $probe;

    public function __construct($destinationLocks = null, $lookup = null, $registry = null, $probe = null)
    {
        $this->destinationLocks = $destinationLocks ?: new PublicationDestinationLock();
        $this->lookup = $lookup ?: new PublicationDestinationLookup();
        $this->registry = $registry ?: new PublicationDestinationRegistry();
        $this->probe = $probe ?: new NullPublicationDestinationProbe();
    }

    public function updateFolder($requestedId, callable $readBody, $scenario = Model::SCENARIO_DEFAULT)
    {
        $folderId = PublicationDestinationLock::positiveId($requestedId);
        return $this->withTarget(
            $folderId,
            $requestedId,
            'folder',
            function ($folder, array $destinationIds) use ($readBody, $scenario) {
                $folder->scenario = $scenario;
                $data = call_user_func($readBody);
                $folder->load($data, '');
                $saved = $folder->save();
                if (!$saved && !$folder->hasErrors()) {
                    throw new ServerErrorHttpException('Failed to update the object for unknown reason.');
                }
                if ($saved) {
                    $this->registry->refresh($destinationIds);
                }
                return $folder;
            }
        );
    }

    public function deleteFolder($requestedId)
    {
        return $this->deleteTarget($requestedId, 'folder');
    }

    public function deleteMaterialType($requestedId)
    {
        return $this->deleteTarget($requestedId, 'material_type');
    }

    private function deleteTarget($requestedId, $kind)
    {
        $targetId = PublicationDestinationLock::positiveId($requestedId);
        return $this->withTarget($targetId, $requestedId, $kind, function ($model, array $destinationIds) {
            if ($model->delete() === false) {
                throw new ServerErrorHttpException('Failed to delete the object for unknown reason.');
            }
            $this->registry->refresh($destinationIds);
            return true;
        });
    }

    private function withTarget($targetId, $requestedId, $kind, callable $change)
    {
        $attempt = 0;
        return Transactional::retrying(function () use ($targetId, $requestedId, $kind, $change, &$attempt) {
            $attempt++;
            $this->probe->checkpoint('attempt_started', $attempt);
            $discovered = $this->lookupRows($kind, $targetId, true);
            $this->probe->checkpoint('discovered', $attempt);
            $this->destinationLocks->lock(['offering_ids' => $discovered['offering_ids']]);
            $current = $this->lookupRows($kind, $targetId, false);
            $this->assertOfferingSet($discovered, $current);
            $model = $this->lockedTarget($kind, $targetId, $requestedId);
            $this->probe->checkpoint('locked', $attempt);
            $result = call_user_func($change, $model, $current['destination_ids']);
            $this->probe->checkpoint('before_commit', $attempt);
            return $result;
        });
    }

    private function lookupRows($kind, $targetId, $discover)
    {
        $method = $discover
            ? ($kind === 'folder' ? 'discoverFolder' : 'discoverMaterialType')
            : ($kind === 'folder' ? 'forFolder' : 'forMaterialType');
        return $this->lookup->$method($targetId);
    }

    private function assertOfferingSet(array $discovered, array $current)
    {
        if (array_diff($current['offering_ids'], $discovered['offering_ids'])) {
            throw new ItemAssociationChanged('The affected offering set grew during snapshot refresh.');
        }
    }

    private function lockedTarget($kind, $targetId, $requestedId)
    {
        $class = $kind === 'folder' ? Folder::class : MaterialTypes::class;
        $table = $kind === 'folder' ? 'folders' : 'material_types';
        $column = $kind === 'folder' ? 'folder_id' : 'material_type_id';
        $model = $targetId === null ? null : $class::findBySql(
            'SELECT * FROM ' . $table . ' WHERE ' . $column . ' = :id FOR UPDATE', [':id' => $targetId]
        )->one();
        if ($model === null) {
            throw new NotFoundHttpException('Object not found: ' . $requestedId);
        }
        return $model;
    }
}
