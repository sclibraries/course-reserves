<?php

namespace app\services;

class SubmissionItemMaterializationService
{
    public static function isMaterialized($item)
    {
        foreach ([
            'materialized_resource_id',
            'materialized_course_resource_id',
            'materialized_physical_reference_id',
            'materialized_folder_id',
            'materialized_by_staff_id',
            'materialized_at',
        ] as $field) {
            if (is_array($item)) {
                $value = $item[$field] ?? null;
            } else {
                $value = is_object($item) && isset($item->$field) ? $item->$field : null;
            }

            if ($value !== null) {
                return true;
            }
        }

        return false;
    }
}
