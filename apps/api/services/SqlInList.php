<?php

namespace app\services;

/** Builds parameterized IN-list placeholders shared by removal and invalidation queries. */
class SqlInList
{
    public static function placeholders(array $values, $prefix, array &$params)
    {
        $slots = [];
        foreach (array_values($values) as $index => $value) {
            $slot = ':' . $prefix . $index;
            $slots[] = $slot;
            $params[$slot] = $value;
        }
        return implode(', ', $slots);
    }
}
