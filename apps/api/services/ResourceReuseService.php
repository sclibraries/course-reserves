<?php

namespace app\services;

use app\models\CourseOfferings;
use app\models\CourseResources;
use app\models\Resources;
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
        $offeringValue = $input['offering_id'] ?? null;
        $resourceValue = $input['resource_id'] ?? null;
        $offeringId = PublicationDestinationLock::positiveId($offeringValue);
        $resourceId = PublicationDestinationLock::positiveId($resourceValue);
        $attributes = [
            'offering_id' => $offeringValue,
            'resource_id' => $resourceValue,
            'order' => 999,
            'start_visibility' => null,
            'end_visibility' => null,
            'use_resource_visibility' => 0,
            'primary_link_start_visibility' => null,
            'primary_link_end_visibility' => null,
            'use_primary_link_visibility' => 0,
        ];
        if (array_key_exists('order', $input) && $input['order'] !== null) {
            $attributes['order'] = (int)$input['order'];
        }

        if ($offeringId === null) {
            $model = new CourseResources($attributes);
            $model->validate(['resource_id', 'order']);
            if ($offeringValue === null || $offeringValue === '') {
                $model->addError('offering_id', 'Course Offering ID cannot be blank.');
            } else {
                $isInteger = is_int($offeringValue) || (is_string($offeringValue)
                    && preg_match('/^-?\d+$/', $offeringValue));
                $model->addError('offering_id', $isInteger
                    ? 'Course Offering ID is invalid.' : 'Course Offering ID must be an integer.');
            }
            return ['status' => 422, 'body' => $model];
        }

        return $this->insertAssociation($offeringId, $resourceId, $attributes, true);
    }

    private function insertAssociation($offeringId, $resourceId, array $attributes, $legacy)
    {
        $attempt = 0;
        $modelValidated = false;
        try {
            return Transactional::retrying(function () use (
                $offeringId,
                $resourceId,
                $attributes,
                $legacy,
                &$attempt,
                &$modelValidated
            ) {
                $model = new CourseResources($attributes);
                $attempt++;
                $this->probe->checkpoint('attempt_started', $attempt);
                $this->probe->checkpoint('discovered', $attempt);
                (new PublicationDestinationLock())->lock(['offering_ids' => [$offeringId]]);

                $offering = CourseOfferings::findBySql(
                    'SELECT * FROM course_offerings WHERE offering_id = :id FOR UPDATE',
                    [':id' => $offeringId]
                )->one();
                if (!$offering) {
                    if ($legacy) {
                        $model->validate(['resource_id', 'order']);
                        $model->addError('offering_id', 'Course Offering ID is invalid.');
                        return ['status' => 422, 'body' => $model];
                    }
                    throw new NotFoundHttpException('Course offering not found.');
                }
                if ($resourceId === null && $legacy) {
                    $model->validate(['resource_id', 'order']);
                    if ($model->hasErrors()) {
                        return ['status' => 422, 'body' => $model];
                    }
                    throw new NotFoundHttpException('Resource not found.');
                }

                $resource = $resourceId === null ? null : Resources::findBySql(
                    'SELECT * FROM resources WHERE resource_id = :id FOR UPDATE',
                    [':id' => $resourceId]
                )->one();
                if (!$resource) {
                    throw new NotFoundHttpException('Resource not found.');
                }

                $duplicate = CourseResources::findBySql(
                    'SELECT * FROM course_resources WHERE offering_id = :offering_id '
                    . 'AND resource_id = :resource_id FOR UPDATE',
                    [':offering_id' => $offeringId, ':resource_id' => $resourceId]
                )->one();
                $this->probe->checkpoint('locked', $attempt);
                if ($duplicate) {
                    return $this->errorResult(409, 'Already on this course');
                }

                if (!$legacy && !$modelValidated) {
                    if (!$model->validate([
                        'order', 'start_visibility', 'end_visibility', 'use_resource_visibility',
                        'primary_link_start_visibility', 'primary_link_end_visibility', 'use_primary_link_visibility',
                    ])) {
                        return $this->errorResult(422, 'Please correct the highlighted fields.', $model->errors);
                    }
                    // These are immutable request fields; validate once, then replay only the locked write path.
                    $modelValidated = true;
                }
                if (!$model->save(false)) {
                    if ($model->hasErrors()) {
                        return $legacy
                            ? ['status' => 201, 'body' => $model]
                            : $this->errorResult(422, 'Please correct the highlighted fields.', $model->errors);
                    }
                    throw new ServerErrorHttpException('Failed to save resource association.');
                }
                $this->probe->checkpoint('after_insert', $attempt);
                return ['status' => 201, 'body' => $model];
            });
        } catch (IntegrityException $exception) {
            if (PublicationDestinationDuplicateKey::name($exception, ['course_id']) !== null) {
                return $this->errorResult(409, 'Already on this course');
            }
            throw $exception;
        }
    }

    private function errorResult($status, $message, array $errors = null)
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
