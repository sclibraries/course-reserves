<?php

namespace app\services;

use yii\base\Model;
use yii\validators\ExistValidator;
use yii\validators\UniqueValidator;

/** Runs model validators that do not query database state already checked with locking reads. */
class CurrentReadValidator
{
    public static function validateAndSave(Model $model)
    {
        return self::validate($model) && $model->save(false);
    }

    public static function validate(Model $model)
    {
        $model->clearErrors();
        if (!$model->beforeValidate()) return false;
        foreach ($model->getActiveValidators() as $validator) {
            if ($validator instanceof ExistValidator || $validator instanceof UniqueValidator) continue;
            $validator->validateAttributes($model);
        }
        $model->afterValidate();
        return !$model->hasErrors();
    }
}
