<?php

namespace app\services;

use Yii;
use yii\db\ActiveRecord;
use yii\validators\ExistValidator;
use yii\validators\UniqueValidator;

/** Runs model validators while checking foreign keys with current locking reads. */
class ResourceMutationValidator
{
    public function validate(ActiveRecord $model, array $skipExistenceAttributes = [], $skipUnique = false)
    {
        $model->clearErrors();
        if (!$model->beforeValidate()) {
            return false;
        }

        foreach ($model->getActiveValidators() as $validator) {
            if ($validator instanceof ExistValidator) {
                $attributes = array_diff($validator->getValidationAttributes(), $skipExistenceAttributes);
                if ($attributes) {
                    $this->validateExistence($model, $validator, $attributes);
                }
            } elseif ($skipUnique && $validator instanceof UniqueValidator) {
                continue;
            } else {
                $validator->validateAttributes($model);
            }
        }
        $model->afterValidate();
        return !$model->hasErrors();
    }

    private function validateExistence(ActiveRecord $model, ExistValidator $validator, array $attributes)
    {
        if ($validator->targetRelation !== null || $validator->filter !== null || $validator->allowArray) {
            throw new \LogicException('Resource mutation existence validators need a simple target column.');
        }

        foreach ($attributes as $attribute) {
            if ($validator->skipOnError && $model->hasErrors($attribute)) {
                continue;
            }
            if ($validator->skipOnEmpty && $validator->isEmpty($model->$attribute)) {
                continue;
            }
            if ($validator->when !== null && !call_user_func($validator->when, $model, $attribute)) {
                continue;
            }

            $targetClass = $validator->targetClass ?: get_class($model);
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
                [':value' => $model->$attribute]
            )->queryScalar();
            if ($exists === false) {
                $validator->addError($model, $attribute, $validator->message);
            }
        }
    }
}
