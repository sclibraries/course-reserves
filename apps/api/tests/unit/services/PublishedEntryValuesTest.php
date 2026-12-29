<?php

namespace tests\unit\services;

use app\services\PublishedEntryValues;

class PublishedEntryValuesTest extends \Codeception\Test\Unit
{
    /** @dataProvider valueCases */
    public function testPreparesProjectedValues(array $changes, $status, array $expected)
    {
        $projection = self::baseProjection();
        $projection['inputs'] = array_replace($projection['inputs'], $changes['inputs'] ?? []);
        $projection['copy_inputs']['primary_link'] = array_replace(
            $projection['copy_inputs']['primary_link'], $changes['primary_link'] ?? []
        );
        if (isset($changes['primary_link']['url'])) {
            $projection['inputs']['url'] = $changes['primary_link']['url'];
        }
        if (isset($changes['additional_link'])) {
            $projection['copy_inputs']['additional_links'][0] = array_replace(
                $projection['copy_inputs']['additional_links'][0], $changes['additional_link']
            );
        }

        $result = (new PublishedEntryValues())->prepare($projection);
        $this->assertSame($status, $result['status']);
        if ($status !== 200) {
            $this->assertSame($expected['error_code'], $result['body']['error_code']);
            return;
        }
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $result['values'][$key]);
        }
    }

    public static function valueCases()
    {
        $winter = '2027-01-10T05:00:00.000Z';
        $summer = '2027-07-10T04:00:00.000Z';
        $prefix = 'https://libproxy.smith.edu/login?url=';
        return [
            'winter local midnight' => [[
                'inputs' => ['display_start_date' => $winter],
                'primary_link' => ['primary_link_start_visibility' => $winter],
                'additional_link' => ['start_visibility' => $winter],
            ], 200, [
                'display_start_date' => '2027-01-10',
                'primary_link_start_visibility' => '2027-01-10',
                'additional_links' => [[
                    'url' => 'https://example.test/secondary', 'title' => 'Secondary',
                    'description' => 'Secondary description', 'order' => 2, 'use_proxy' => 0,
                    'use_link_visibility' => 0, 'start_visibility' => '2027-01-10', 'end_visibility' => null,
                ]],
            ]],
            'summer local midnight' => [[
                'inputs' => ['display_end_date' => $summer],
                'primary_link' => ['primary_link_end_visibility' => $summer],
                'additional_link' => ['end_visibility' => $summer],
            ], 200, [
                'display_end_date' => '2027-07-10',
                'primary_link_end_visibility' => '2027-07-10',
                'additional_links' => [[
                    'url' => 'https://example.test/secondary', 'title' => 'Secondary',
                    'description' => 'Secondary description', 'order' => 2, 'use_proxy' => 0,
                    'use_link_visibility' => 0, 'start_visibility' => null, 'end_visibility' => '2027-07-10',
                ]],
            ]],
            'day picked in California' => [['inputs' => ['display_end_date' => '2027-01-10T08:00:00.000Z']], 200, [
                'display_end_date' => '2027-01-10',
            ]],
            'bad date' => [['inputs' => ['display_end_date' => '2027-02-30']], 422, [
                'error_code' => 'publication_data_too_long',
            ]],
            'bad URL' => [['primary_link' => ['url' => 'ftp://example.test/item']], 422, [
                'error_code' => 'publication_url_invalid',
            ]],
            'already prefixed URL' => [[
                'primary_link' => ['url' => $prefix . 'https://example.test/item', 'use_proxy' => 1],
            ], 200, ['url' => $prefix . 'https://example.test/item']],
            'blank title' => [['inputs' => ['title' => '  ']], 422, [
                'error_code' => 'publication_title_required',
            ]],
            'missing URL allowed' => [['primary_link' => ['url' => null]], 200, ['url' => null]],
        ];
    }

    private static function baseProjection()
    {
        return [
            'destination_class' => 'electronic',
            'inputs' => [
                'title' => 'Synthetic title', 'url' => 'https://example.test/primary',
                'description' => 'Synthetic description', 'public_note' => null, 'assigned_pages' => null,
                'display_start_date' => null, 'display_end_date' => null,
            ],
            'copy_inputs' => [
                'primary_link' => [
                    'url' => 'https://example.test/primary', 'use_proxy' => 0,
                    'use_primary_link_visibility' => 0, 'primary_link_start_visibility' => null,
                    'primary_link_end_visibility' => null,
                ],
                'additional_links' => [[
                    'url' => 'https://example.test/secondary', 'label' => 'Secondary',
                    'description' => 'Secondary description', 'order' => 2, 'use_proxy' => 0,
                    'use_link_visibility' => 0, 'start_visibility' => null, 'end_visibility' => null,
                ]],
                'bibliographic_metadata' => array_fill_keys([
                    'title', 'authors', 'publisher', 'publicationYear', 'isbn', 'issn', 'doi',
                    'journalTitle', 'volume', 'issue', 'edition', 'pages',
                ], null),
            ],
        ];
    }
}
