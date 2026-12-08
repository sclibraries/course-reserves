<?php

namespace app\services;

/** Shared UTC conversion and status rules for course offering dates. */
class CourseOfferingDates
{
    public static function isoToMysql($value)
    {
        if (!$value) return null;
        $date = new \DateTimeImmutable($value);
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function computeOfferingStatus($start, $end)
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $startDate = $start ? new \DateTimeImmutable($start, new \DateTimeZone('UTC')) : null;
        $endDate = $end ? new \DateTimeImmutable($end, new \DateTimeZone('UTC')) : null;
        if (!$startDate || !$endDate) return 'active';
        return ($now >= $startDate && $now <= $endDate) ? 'active' : 'inactive';
    }

    public static function computeLinkOfferingStatus($start, $end)
    {
        if (!$start || !$end) return 'active';
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $startDate = new \DateTimeImmutable($start, new \DateTimeZone('UTC'));
        $endDate = new \DateTimeImmutable($end, new \DateTimeZone('UTC'));
        return ($now >= $startDate && $now <= $endDate) ? 'active' : 'inactive';
    }
}
