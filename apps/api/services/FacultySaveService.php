<?php

namespace app\services;

use app\models\FacultySubmission;

/** Coordinates one submitted faculty save inside the retrying transaction. */
class FacultySaveService
{
    public const NONEDITABLE_MESSAGE_PREFIX = 'Submission cannot be modified in current status: ';

    private const PLACEMENT_FIELDS = ['folder_name', 'display_order', 'position_in_folder'];
    private const ERRORS = [
        'payload_format' => [422, 'The save request is invalid.'],
        'duplicate_reference' => [422, 'The save request repeats an operation reference.'],
        'unknown_folder' => [422, 'The requested folder was not found.'],
        'folder_ambiguous' => [409, 'The requested folder name is ambiguous.'],
        'folder_name_shared' => [409, 'The requested folder shares a name with another folder.'],
        'item_not_found' => [404, 'The requested item was not found.'],
        'item_read_only' => [422, 'This item cannot be changed here.'],
        'folder_name_taken' => [422, 'A folder with this name cannot be created.'],
        'order_stale' => [409, 'The submission order no longer matches its items.'],
    ];

    private $contexts;
    private $applier;
    private $folderOperations;
    private $conflicts;
    private $membership;
    private $publication;
    private $events;
    private $reorders;

    public function __construct($contexts = null, $applier = null, $conflicts = null,
        $publication = null, $events = null, $folderOperations = null, $membership = null, $reorders = null)
    {
        $this->contexts = $contexts ?: new FacultySaveContext();
        $this->applier = $applier ?: new FacultySaveApplier();
        $this->folderOperations = $folderOperations ?: new FacultyFolderOperations(null, $this->contexts);
        $this->conflicts = $conflicts ?: new FacultyItemLockConflict();
        $this->membership = $membership ?: new FacultyMembershipCheck($this->contexts, $this->conflicts);
        $this->publication = $publication ?: new SubmissionPublicationStateService();
        $this->events = $events ?: new WorkflowEventLog();
        $this->reorders = $reorders ?: new FacultyReorderOperations($this->folderOperations, null, $this->events);
    }

    public function update($submissionId, array $actor, array $payload)
    {
        try {
            return Transactional::retrying(function () use ($submissionId, $actor, $payload) {
                $now = date('Y-m-d H:i:s');
                $context = $this->contexts->load($submissionId, $now);
                if ($context === null) {
                    $this->reject($this->error(404, 'submission_not_found', 'Submission not found.'));
                }

                $submission = $context['submission'];
                if ($submission->isLocked()) {
                    $lock = $submission->getLockStatus();
                    $this->reject(423, [
                        'success' => false,
                        'error' => 'This submission is locked for processing and cannot be edited',
                        'locked_at' => $lock['locked_at'],
                        'locked_by' => $lock['locked_by'],
                        'lock_reason' => $lock['lock_reason'],
                    ]);
                }
                if (!$submission->canEdit()) {
                    $this->reject(400, [
                        'error' => self::NONEDITABLE_MESSAGE_PREFIX . $submission->status,
                    ]);
                }

                try {
                    (new SubmissionOwnershipPolicy())->assertUpdateDoesNotChangeOwnership($payload);
                } catch (\yii\web\BadRequestHttpException $exception) {
                    $this->reject(400, ['error' => $exception->getMessage()]);
                }

                $parsed = FacultySaveOperations::parse($payload);
                if (isset($parsed['error_code'])) {
                    $this->reject($this->errorFor($parsed['error_code']));
                }
                $this->folderOperations->validate($context, $parsed['operations']);

                $headerChanged = $this->applyHeaders($submission, $parsed['submission']);
                if ($headerChanged) {
                    $this->saveSubmission($submission);
                }

                $lockResult = $this->conflicts->check($context, $parsed['operations'], $now);
                if ($lockResult['body'] !== null) {
                    $this->reject(409, $lockResult['body']);
                }
                $itemsChanged = $context['item_attributes'] !== $lockResult['context']['item_attributes'];
                $context = $lockResult['context'];
                $snapshot = $this->membership->snapshot($context, $now);
                $created = [];
                $publicationFields = [];
                $audits = [];

                foreach ($parsed['operations'] as $operation) {
                    if ($operation['op'] !== 'delete_item') {
                        continue;
                    }
                    $this->applier->delete($operation['kind'], $operation['id'], $context);
                    $itemsChanged = true;
                    $context = $this->contexts->load($submissionId, $now);
                }

                $folderResult = $this->folderOperations->apply(
                    $submissionId, $parsed['operations'], $context, $now
                );
                if (isset($folderResult['clash'])) {
                    $refusal = $this->errorFor('folder_name_taken');
                    $refusal['body'] += $folderResult['clash'];
                    $this->reject($refusal);
                }
                $created += $folderResult['created'];
                $itemsChanged = $itemsChanged || $folderResult['changed'];
                $this->addPlacementChanges($publicationFields, $folderResult['placement_changes']);
                $context = $folderResult['context'];

                foreach ($parsed['operations'] as $operation) {
                    $op = $operation['op'];
                    if ($op === 'delete_item') {
                        continue;
                    }
                    if ($op === 'create_item') {
                        $result = $this->applier->create(
                            $submissionId,
                            $operation['data'],
                            $this->folderId($operation['folder'], $created),
                            $context
                        );
                        $created[$operation['client_key']] = $result['id'];
                        $itemsChanged = true;
                        $this->addPlacementChanges($publicationFields, $result['placement_changes']);
                        $context = $this->contexts->load($submissionId, $now);
                    } elseif ($op === 'change_item') {
                        $kind = $operation['kind'];
                        $id = (int)$operation['id'];
                        $result = $this->applier->apply($context['items'][$kind][$id], $operation['changes']);
                        if ($result['changed_fields']) {
                            $key = $this->itemKey($kind, $id);
                            $publicationFields[$key] = array_merge(
                                $publicationFields[$key] ?? [], $result['publication_fields']
                            );
                            $audits[$key] = ['kind' => $kind, 'id' => $id] + $result;
                            $itemsChanged = true;
                            $context = $this->contexts->load($submissionId, $now);
                        }
                    } elseif ($op === 'move_item') {
                        $result = $this->applier->move(
                            $operation['kind'],
                            $operation['id'],
                            $this->folderId($operation['to_folder'], $created),
                            $context
                        );
                        if ($result['placement_changes']) {
                            $itemsChanged = true;
                            $this->addPlacementChanges($publicationFields, $result['placement_changes']);
                            $context = $this->contexts->load($submissionId, $now);
                        }
                    }
                }

                $reorder = $this->reorders->apply($submissionId, $parsed['operations'], $created, $context, $actor);
                $itemsChanged = $itemsChanged || $reorder['changed'];
                $this->addPlacementChanges($publicationFields, $reorder['placement_changes']);

                $body = $this->membership->check($snapshot, $submissionId, $now);
                if ($body !== null) {
                    $this->reject(409, $body);
                }

                if (!$headerChanged && $itemsChanged) {
                    $context['submission']->touch('updated_at');
                }

                foreach ($publicationFields as $key => $fields) {
                    list($kind, $id) = explode(':', $key, 2);
                    if (!array_key_exists($id, $snapshot[$kind]) || !isset($context['items'][$kind][$id])) {
                        continue;
                    }
                    $class = ItemChangeClass::classify(array_values(array_unique($fields)));
                    if ($class !== null) {
                        $this->publication->recordChange($kind, $id, $submissionId, $class);
                    }
                }
                foreach ($audits as $audit) {
                    $kind = $audit['kind'];
                    $id = $audit['id'];
                    if (!isset($context['items'][$kind][$id])) {
                        continue;
                    }
                    $before = ['changed_fields' => $audit['changed_fields'], 'values' => $audit['before']];
                    $after = ['changed_fields' => $audit['changed_fields'], 'values' => $audit['after']];
                    $this->events->record(
                        $submissionId, $id, $actor, 'faculty_item_changed', null, $before, $after, $kind
                    );
                }

                return ['submission' => $context['submission'], 'created' => $created];
            });
        } catch (FacultySaveRefusal $exception) {
            return $exception->result();
        } catch (ItemContention $exception) {
            return $this->error(409, 'save_contention', 'The save could not complete because items kept changing.',
                $exception->reference);
        } catch (\DomainException $exception) {
            $code = $exception->getMessage();
            return $this->errorFor($code);
        }
    }

    private function applyHeaders(FacultySubmission $submission, array $fields)
    {
        $changed = false;
        foreach ($fields as $field => $value) {
            if ($submission->$field !== $value) {
                $submission->$field = $value;
                $changed = true;
            }
        }
        return $changed;
    }

    private function saveSubmission(FacultySubmission $submission)
    {
        if (!$submission->save()) {
            throw new \RuntimeException('Failed to save faculty submission: ' . json_encode($submission->errors));
        }
    }

    private function addPlacementChanges(array &$fieldsByItem, array $changes)
    {
        foreach ($changes as $change) {
            $key = $this->itemKey($change['kind'], $change['id']);
            $fieldsByItem[$key] = array_merge($fieldsByItem[$key] ?? [], self::PLACEMENT_FIELDS);
        }
    }

    private function folderId($folder, array $created)
    {
        if ($folder === null) {
            return null;
        }
        return isset($folder['client_key']) ? (int)$created[$folder['client_key']] : (int)$folder['id'];
    }

    private function itemKey($kind, $id)
    {
        return $kind . ':' . (int)$id;
    }

    private function error($status, $code, $message, $reference = null)
    {
        return [
            'status_code' => $status,
            'body' => [
                'error_code' => $code,
                'message' => $message,
                'reference' => $reference ?: FailureReference::generate(),
            ],
        ];
    }

    private function errorFor($code)
    {
        list($status, $message) = self::ERRORS[$code] ?? [422, 'The save request could not be applied.'];
        return $this->error($status, $code, $message);
    }

    private function reject($statusOrResult, ?array $body = null)
    {
        $result = is_array($statusOrResult) ? $statusOrResult : [
            'status_code' => $statusOrResult,
            'body' => $body,
        ];
        throw new FacultySaveRefusal($result);
    }
}

/** Carries a response out of Transactional so refused attempts roll back. */
final class FacultySaveRefusal extends \RuntimeException
{
    private $result;

    public function __construct(array $result)
    {
        parent::__construct();
        $this->result = $result;
    }

    public function result()
    {
        return $this->result;
    }
}
