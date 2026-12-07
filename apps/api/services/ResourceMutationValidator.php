<?php

namespace app\services;

use Yii;
use app\models\Resources;
use yii\validators\ExistValidator;

/** Runs resource validators while checking foreign keys with current locking reads. */
class ResourceMutationValidator
{
    public function validate(Resources $resource)
    {
        $resource->clearErrors();
        if (!$resource->beforeValidate()) {
            return false;
        }

        foreach ($resource->getActiveValidators() as $validator) {
            if ($validator instanceof ExistValidator) {
                $this->validateExistence($resource, $validator);
            } else {
                $validator->validateAttributes($resource);
            }
        }
        $resource->afterValidate();
        return !$resource->hasErrors();
    }

    private function validateExistence(Resources $resource, ExistValidator $validator)
    {
        if ($validator->targetRelation !== null || $validator->filter !== null || $validator->allowArray) {
            throw new \LogicException('Resource mutation existence validators need a simple target column.');
        }

        foreach ($validator->getValidationAttributes() as $attribute) {
            if ($validator->skipOnError && $resource->hasErrors($attribute)) {
                continue;
            }
            if ($validator->skipOnEmpty && $validator->isEmpty($resource->$attribute)) {
                continue;
            }
            if ($validator->when !== null && !call_user_func($validator->when, $resource, $attribute)) {
                continue;
            }

            $targetClass = $validator->targetClass ?: get_class($resource);
            $targetAttribute = $validator->targetAttribute;
            if (is_array($targetAttribute)) {
                $targetAttribute = $targetAttribute[$attribute] ?? null;
            }
            $schema = $targetClass::getTableSchema();
            $column = $schema->getColumn($targetAttribute ?: $attribute);
            if (!$column) {
                throw new \LogicException('Resource mutation existence validator has no target column.');
            }

            $exists = Yii::$app->db->createCommand(
                'SELECT ' . Yii::$app->db->quoteColumnName($column->name)
                . ' FROM ' . Yii::$app->db->quoteTableName($schema->name)
                . ' WHERE ' . Yii::$app->db->quoteColumnName($column->name) . ' = :value FOR UPDATE',
                [':value' => $resource->$attribute]
            )->queryScalar();
            if ($exists === false) {
                $validator->addError($resource, $attribute, $validator->message);
            }
        }
    }
}
