<?php

namespace app\services;

use Yii;
use app\models\SubmissionNewResource;

/** Expires and checks the locked items named by one faculty save. */
class FacultyItemLockConflict
{
    private const CAPABILITIES = [
        'change_item' => 'edit',
        'delete_item' => 'delete',
        'move_item' => 'move',
    ];

    private const MESSAGE = 'Some items can no longer be changed.';

    private $expiry;

    public function __construct($expiry = null)
    {
        $this->expiry = $expiry ?: new ItemClaimExpiryService(
            new ItemClaimRepository(),
            new WorkflowEventLog(),
            function () {
                return date('Y-m-d H:i:s');
            },
            new NullWorkflowNotifier()
        );
    }

    public function check(array $context, array $operations, $now)
    {
        $this->requireTransaction();
        $foldersById = array_column($context['grouping']['folders'], null, 'folder_id');
        $items = [];

        foreach ($operations as $operation) {
            if (!isset(self::CAPABILITIES[$operation['op']])) {
                continue;
            }

            $kind = $operation['kind'];
            $id = (int)$operation['id'];
            if (!isset($context['items'][$kind][$id])) {
                throw new \DomainException('item_not_found');
            }
            if (!isset($context['evidence'][$kind][$id]) || array_diff(
                ['open_run', 'publication_history', 'published', 'open_review'],
                array_keys($context['evidence'][$kind][$id])
            )) {
                throw new \LogicException('Faculty save context is missing item evidence.');
            }

            $folderId = $context['grouping']['containers'][$kind][$id];
            $items[] = [
                'operation' => $operation,
                'kind' => $kind,
                'id' => $id,
                'ambiguous_folder' => $folderId !== null && $foldersById[$folderId]['ambiguous'],
            ];
        }

        $predicate = new FacultyItemLockPredicate($now);
        $conflicts = [];
        foreach ($items as $named) {
            $kind = $named['kind'];
            $id = $named['id'];
            $item = $context['item_attributes'][$kind][$id];
            if (ItemClaimExpiryService::isDue($item, $now)) {
                $expiryItem = $item;
                $expiryItem['status'] = $item['item_status'];
                $notification = $this->expiry->expireLocked($kind, $expiryItem, $now);
                if ($notification) {
                    Yii::$app->get('workflowNotificationQueue')->enqueue(function () use ($notification) {
                        $this->expiry->notify($notification);
                    });
                }
                $this->refreshItem($context, $kind, $id);
                $item = $context['item_attributes'][$kind][$id];
            }

            $reason = self::CAPABILITIES[$named['operation']['op']];
            $lock = $predicate->evaluate(
                $context['submission'],
                $kind,
                $item,
                $context['evidence'][$kind][$id],
                $named['ambiguous_folder']
            );
            if (!$lock['capabilities'][$reason]) {
                $conflicts[] = [
                    'kind' => $kind,
                    'id' => $id,
                    'title' => $this->title($item),
                    'reason' => $reason,
                    'lock' => $lock['lock'],
                ];
            }
        }

        return [
            'context' => $context,
            'body' => $conflicts ? [
                'error_code' => 'item_locked',
                'message' => self::MESSAGE,
                'reference' => FailureReference::generate(),
                'conflicts' => $conflicts,
                'folder_conflicts' => [],
            ] : null,
        ];
    }

    private function refreshItem(array &$context, $kind, $id)
    {
        if ($kind === 'new') {
            $item = SubmissionNewResource::findBySql(
                'SELECT * FROM submission_new_resources WHERE id = :id FOR UPDATE',
                [':id' => $id]
            )->one();
            $context['items'][$kind][$id] = $item;
            $context['item_attributes'][$kind][$id] = $item->getAttributes();
            return;
        }

        $item = Yii::$app->db->createCommand(
            'SELECT * FROM submission_reuse_resources WHERE id = :id FOR UPDATE',
            [':id' => $id]
        )->queryOne();
        $context['items'][$kind][$id] = $item;
        $context['item_attributes'][$kind][$id] = $item;
    }

    private function title(array $item)
    {
        $data = json_decode($item['resource_data'] ?? '', true);
        $data = is_array($data) ? $data : [];
        $sourceName = $item['source_resource_name'] ?? null;
        if (!isset($data['title']) && $sourceName === null) {
            $sourceId = SourceResourceId::canonical($item['source_resource_id'] ?? null);
            if ($sourceId !== null) {
                $sourceName = Yii::$app->db->createCommand(
                    'SELECT name FROM resources WHERE resource_id = :id',
                    [':id' => $sourceId]
                )->queryScalar();
                $sourceName = $sourceName === false ? null : $sourceName;
            }
        }
        return FacultyItemRepresentation::title($data, $sourceName);
    }

    private function requireTransaction()
    {
        $transaction = Yii::$app->db->getTransaction();
        if ($transaction === null || !$transaction->isActive) {
            throw new \LogicException('Faculty item lock conflict check requires an active transaction.');
        }
    }
}
