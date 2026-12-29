<?php

namespace app\services;

use app\components\ResourceUrl;

/** Prepares and validates the exact values written for one published entry. */
class PublishedEntryValues
{
    private const PROXY_PREFIX = 'https://libproxy.smith.edu/login?url=';

    private const METADATA_FIELDS = [
        'authors' => 'author',
        'publisher' => 'publisher',
        'publicationYear' => 'publication_date',
        'isbn' => 'isbn',
        'issn' => 'issn',
        'doi' => 'doi',
        'journalTitle' => 'journal_title',
        'volume' => 'volume',
        'issue' => 'issue',
        'edition' => 'edition',
        'pages' => 'pages',
    ];

    public function prepare(array $projection)
    {
        $inputs = $projection['inputs'];
        $title = $this->value($inputs['title'] ?? null);
        if ($title === null || (is_string($title) && trim($title) === '')) {
            return $this->refusal('publication_title_required');
        }

        $destinationClass = $projection['destination_class'];
        $values = [
            'destination_class' => $destinationClass,
            'title' => $title,
            'description' => null,
            'public_note' => $this->value($inputs['public_note'] ?? null),
            'assigned_pages' => $this->value($inputs['assigned_pages'] ?? null),
            'display_start_date' => null,
            'display_end_date' => null,
            'url' => null,
            'use_proxy' => 0,
            'use_primary_link_visibility' => 0,
            'primary_link_start_visibility' => null,
            'primary_link_end_visibility' => null,
            'additional_links' => [],
            'bibliographic_metadata' => [],
        ];

        list($valid, $values['display_start_date']) = $this->date($inputs['display_start_date'] ?? null);
        if (!$valid) {
            return $this->tooLong();
        }
        list($valid, $values['display_end_date']) = $this->date($inputs['display_end_date'] ?? null);
        if (!$valid) {
            return $this->tooLong();
        }

        if ($destinationClass === 'electronic') {
            $primary = $projection['copy_inputs']['primary_link'];
            $values['description'] = $this->value($inputs['description'] ?? null);
            $values['use_proxy'] = (int)$primary['use_proxy'];
            $values['use_primary_link_visibility'] = (int)$primary['use_primary_link_visibility'];
            list($valid, $values['primary_link_start_visibility']) = $this->date(
                $primary['primary_link_start_visibility']
            );
            if (!$valid) {
                return $this->tooLong();
            }
            list($valid, $values['primary_link_end_visibility']) = $this->date(
                $primary['primary_link_end_visibility']
            );
            if (!$valid) {
                return $this->tooLong();
            }

            list($valid, $values['url']) = $this->url($primary['url'], $values['use_proxy']);
            if (!$valid) {
                return $this->refusal('publication_url_invalid');
            }

            foreach ($projection['copy_inputs']['additional_links'] as $link) {
                $useProxy = (int)$link['use_proxy'];
                list($valid, $url) = $this->url($link['url'], $useProxy);
                if (!$valid) {
                    return $this->refusal('publication_url_invalid');
                }
                if ($url === null) {
                    continue;
                }
                list($valid, $start) = $this->date($link['start_visibility']);
                if (!$valid) {
                    return $this->tooLong();
                }
                list($valid, $end) = $this->date($link['end_visibility']);
                if (!$valid) {
                    return $this->tooLong();
                }
                $values['additional_links'][] = [
                    'url' => $url,
                    'title' => $this->value($link['label']),
                    'description' => $this->value($link['description']),
                    'order' => (int)$link['order'],
                    'use_proxy' => $useProxy,
                    'use_link_visibility' => (int)$link['use_link_visibility'],
                    'start_visibility' => $start,
                    'end_visibility' => $end,
                ];
            }

            foreach (self::METADATA_FIELDS as $field => $name) {
                $value = $this->metadataValue($field, $projection['copy_inputs']['bibliographic_metadata'][$field] ?? null);
                if ($value !== null && $value !== '') {
                    $values['bibliographic_metadata'][] = [
                        'field_name' => $name,
                        'field_value' => $value,
                    ];
                }
            }
        }

        if (!$this->fits($values)) {
            return $this->tooLong();
        }
        return ['status' => 200, 'values' => $values];
    }

    private function fits(array $values)
    {
        $print = $values['destination_class'] === 'print';
        if (!($print
            ? $this->fitsBytes($values['title'], 65535)
            : $this->fitsChars($values['title'], 1025))
            || !$this->fitsBytes($values['public_note'], $print ? 65535 : 16777215)
            || !$this->fitsBytes($values['assigned_pages'], 65535)
            || !$this->fitsDate($values['display_start_date'])
            || !$this->fitsDate($values['display_end_date'])) {
            return false;
        }
        if ($print) {
            return true;
        }
        if (!$this->fitsChars($values['url'], 2048)
            || !$this->fitsBytes($values['description'], 65535)
            || !$this->fitsDate($values['primary_link_start_visibility'])
            || !$this->fitsDate($values['primary_link_end_visibility'])) {
            return false;
        }
        foreach ($values['additional_links'] as $link) {
            if (!$this->fitsChars($link['url'], 2048)
                || !$this->fitsChars($link['title'], 255)
                || !$this->fitsBytes($link['description'], 65535)
                || !$this->fitsDate($link['start_visibility'])
                || !$this->fitsDate($link['end_visibility'])) {
                return false;
            }
        }
        foreach ($values['bibliographic_metadata'] as $metadata) {
            if (!$this->fitsBytes($metadata['field_value'], 65535)) {
                return false;
            }
        }
        return true;
    }

    private function url($value, $useProxy)
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return [true, null];
        }
        $normalized = ResourceUrl::normalize($value);
        if ($normalized === null) {
            return [false, null];
        }
        if ($useProxy && strncmp($normalized, self::PROXY_PREFIX, strlen(self::PROXY_PREFIX)) !== 0) {
            $normalized = self::PROXY_PREFIX . $normalized;
        }
        return [true, $normalized];
    }

    private function date($value)
    {
        if ($value === null || $value === '') {
            return [true, null];
        }
        if (!is_string($value)) {
            return [false, null];
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date !== false && $date->format('Y-m-d') === $value) {
            return [true, $value];
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?Z$/D', $value, $parts) !== 1) {
            return [false, null];
        }
        $timestamp = $parts[1] . 'T' . $parts[2] . ':' . $parts[3] . ':' . $parts[4] . '.'
            . str_pad($parts[5] ?? '', 6, '0');
        $date = \DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s.u', $timestamp, new \DateTimeZone('UTC')
        );
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
            || $date->format('Y-m-d\TH:i:s.u') !== $timestamp) {
            return [false, null];
        }
        $local = $date->setTimezone(new \DateTimeZone('America/New_York'));
        if ($local->format('H:i:s.u') !== '00:00:00.000000') {
            return [false, null];
        }
        return [true, $local->format('Y-m-d')];
    }

    private function fitsChars($value, $limit)
    {
        return $value === null || (is_scalar($value) && mb_strlen((string)$value, 'UTF-8') <= $limit);
    }

    private function fitsBytes($value, $limit)
    {
        return $value === null || (is_scalar($value) && strlen((string)$value) <= $limit);
    }

    private function fitsDate($value)
    {
        if ($value === null) {
            return true;
        }
        if (!is_string($value)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function metadataValue($field, $value)
    {
        if ($field === 'authors' && is_array($value)) {
            $names = [];
            foreach ($value as $name) {
                if (is_scalar($name) && trim((string)$name) !== '') {
                    $names[] = trim((string)$name);
                }
            }
            return $names ? implode('; ', $names) : null;
        }
        return $this->value($value);
    }

    private function value($value)
    {
        return $value === null || !is_scalar($value) ? $value : (string)$value;
    }

    private function tooLong()
    {
        return $this->refusal('publication_data_too_long');
    }

    private function refusal($errorCode)
    {
        return ['status' => 422, 'body' => ['error_code' => $errorCode]];
    }
}
