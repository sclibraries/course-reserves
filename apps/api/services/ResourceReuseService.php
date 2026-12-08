<?php

namespace app\services;

use app\models\CourseOfferings;
use app\models\CourseResources;
use Yii;
use yii\db\IntegrityException;
use yii\web\NotFoundHttpException;
use yii\web\ServerErrorHttpException;

class ResourceReuseService
{
    private const SETTINGS = [
        'start_visibility' => 'date',
        'end_visibility' => 'date',
        'use_resource_visibility' => 'flag',
        'primary_link_start_visibility' => 'date',
        'primary_link_end_visibility' => 'date',
        'use_primary_link_visibility' => 'flag',
    ];

    private $probe;

    public function __construct(?PublicationDestinationProbe $probe = null)
    {
        $this->probe = $probe ?: new NullPublicationDestinationProbe();
    }

    public function create(array $input)
    {
        $offeringId = PublicationDestinationLock::positiveId($input['offering_id'] ?? null);
        $resourceId = PublicationDestinationLock::positiveId($input['resource_id'] ?? null);
        $errors = [];
        if ($offeringId === null) {
            $errors['offering_id'][] = 'A positive integer is required.';
        }
        if ($resourceId === null) {
            $errors['resource_id'][] = 'A positive integer is required.';
        }
        if (array_key_exists('order', $input) && !is_int($input['order'])) {
            $errors['order'][] = 'Order must be an integer.';
        }

        $settings = $input['settings'] ?? [];
        if (array_key_exists('settings', $input) && !is_array($input['settings'])) {
            $errors['settings'][] = 'Settings must be an object.';
        } else {
            foreach ($settings as $field => $value) {
                if (!isset(self::SETTINGS[$field])) {
                    $errors['settings'][] = 'Unknown setting: ' . $field . '.';
                } elseif (self::SETTINGS[$field] === 'date' && $value !== null && !is_string($value)) {
                    $errors[$field][] = 'Date must be a string or null.';
                } elseif (self::SETTINGS[$field] === 'flag') {
                    if (!in_array($value, [0, 1, '0', '1', true, false], true)) {
                        $errors[$field][] = 'Value must be 0 or 1.';
                    } else {
                        $settings[$field] = (int)$value;
                    }
                }
            }
        }
        if ($errors) {
            return $this->errorResult(422, 'Please correct the highlighted fields.', $errors);
        }

        $attributes = array_merge([
            'offering_id' => $offeringId,
            'resource_id' => $resourceId,
            'order' => $input['order'] ?? 999,
            'start_visibility' => null,
            'end_visibility' => null,
            'use_resource_visibility' => 0,
            'primary_link_start_visibility' => null,
            'primary_link_end_visibility' => null,
            'use_primary_link_visibility' => 0,
        ], $settings);

        return $this->insertAssociation($offeringId, $resourceId, $attributes, false);
    }

    /** Preserves the legacy GET's query values and model response while using the same insert path. */
    public function createFromLegacyGet(array $input)
    {
        $attributes = [
            'offering_id' => $input['offering_id'] ?? null,
            'resource_id' => $input['resource_id'] ?? null,
        ];
        if (($input['order'] ?? null) !== null) {
            $attributes['order'] = (int)$input['order'];
        }
        $model = new CourseResources($attributes);
        $validator = new ResourceMutationValidator();
        if (!$validator->validate($model, ['offering_id'])) {
            return ['status' => 422, 'body' => $model];
        }

        $offeringId = (int)$model->offering_id;
        $resourceId = (int)$model->resource_id;

        return $this->insertAssociation($offeringId, $resourceId, $attributes, true);
    }

    private function insertAssociation($offeringId, $resourceId, array $attributes, $legacy)
    {
        $attempt = 0;
        try {
            return Transactional::retrying(function () use ($offeringId, $resourceId, $attributes, $legacy, &$attempt) {
                $model = new CourseResources($attributes);
                $attempt++;
                $this->probe->checkpoint('attempt_started', $attempt);
                $this->probe->checkpoint('discovered', $attempt);
                if ($offeringId > 0) {
                    (new PublicationDestinationLock())->lock(['offering_ids' => [$offeringId]]);
                }

                if ($legacy && !(new ResourceMutationValidator())->validate($model)) {
                    return ['status' => 422, 'body' => $model];
                }
                if (!$legacy) {
                    $offering = CourseOfferings::findBySql(
                        'SELECT * FROM course_offerings WHERE offering_id = :id FOR UPDATE',
                        [':id' => $offeringId]
                    )->one();
                    if (!$offering) {
                        throw new NotFoundHttpException('Course offering not found.');
                    }
                }

                $resource = Yii::$app->db->createCommand(
                    'SELECT resource_id FROM resources WHERE resource_id = :id FOR UPDATE',
                    [':id' => $resourceId]
                )->queryScalar();
                if ($resource === false) {
                    if ($legacy) {
                        return $this->errorResult(400, 'Resource not found.');
                    }
                    throw new NotFoundHttpException('Resource not found.');
                }

                $duplicate = CourseResources::findBySql(
                    'SELECT * FROM course_resources WHERE offering_id = :offering_id '
                    . 'AND resource_id = :resource_id FOR UPDATE',
                    [':offering_id' => $offeringId, ':resource_id' => $resourceId]
                )->one();
                $this->probe->checkpoint('locked', $attempt);
                if ($duplicate) {
                    return $this->errorResult($legacy ? 400 : 409, 'Already on this course');
                }

                if (!$legacy && !$model->validate([
                    'order', 'start_visibility', 'end_visibility', 'use_resource_visibility',
                    'primary_link_start_visibility', 'primary_link_end_visibility', 'use_primary_link_visibility',
                ])) {
                    return $this->errorResult(422, 'Please correct the highlighted fields.', $model->errors);
                }
                if (!$model->save(false)) {
                    if ($model->hasErrors()) {
                        return $legacy
                            ? $this->errorResult(400, 'Resource could not be linked.')
                            : $this->errorResult(422, 'Please correct the highlighted fields.', $model->errors);
                    }
                    throw new ServerErrorHttpException('Failed to save resource association.');
                }
                $this->probe->checkpoint('after_insert', $attempt);
                return ['status' => 201, 'body' => $model];
            });
        } catch (IntegrityException $exception) {
            if (PublicationDestinationDuplicateKey::name($exception, ['course_id']) !== null) {
                return $legacy
                    ? $this->loggedLegacyFailure($exception, 'Already on this course')
                    : $this->errorResult(409, 'Already on this course');
            }
            if ($legacy) {
                return $this->loggedLegacyFailure($exception, 'Resource could not be linked.');
            }
            throw $exception;
        }
    }

    private function loggedLegacyFailure(IntegrityException $exception, $message)
    {
        $reference = Yii::$app->security->generateRandomString(12);
        Yii::error(
            'Legacy resource reuse failed reference=' . $reference . ' cause=' . $exception->getMessage(),
            __METHOD__
        );
        return [
            'status' => 400,
            'body' => ['message' => $message, 'reference' => $reference],
        ];
    }

    private function errorResult($status, $message, ?array $errors = null)
    {
        $body = [
            'message' => $message,
            'reference' => Yii::$app->security->generateRandomString(12),
        ];
        if ($errors !== null) {
            $body['errors'] = $errors;
        }
        return ['status' => $status, 'body' => $body];
    }
}
