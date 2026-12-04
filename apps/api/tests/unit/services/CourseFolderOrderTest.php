<?php

namespace tests\unit\services;

use app\services\CourseFolderOrder;

class CourseFolderOrderTest extends \Codeception\Test\Unit
{
    /** @dataProvider folderOrderCases */
    public function testFolderListComparator(array $folders, array $looseItems, array $expected)
    {
        $entries = CourseFolderOrder::sortEntries($folders, $looseItems);
        $actual = array_map(function ($entry) {
            return $entry['entry_type'] . ':' . ($entry['folder_id'] ?? $entry['id']);
        }, $entries);

        $this->assertSame($expected, $actual);
    }

    public static function folderOrderCases()
    {
        return [
            'position' => [[
                ['folder_id' => 2, 'name' => 'Beta', 'position' => 4],
                ['folder_id' => 1, 'name' => 'Alpha', 'position' => 1],
            ], [], ['folder:1', 'folder:2']],
            'null positions follow ordered folders by name' => [[
                ['folder_id' => 3, 'name' => 'Zulu', 'position' => null],
                ['folder_id' => 2, 'name' => 'Beta', 'position' => 5],
                ['folder_id' => 1, 'name' => 'Alpha', 'position' => null],
            ], [], ['folder:2', 'folder:1', 'folder:3']],
            'folder follows a loose item at equal position' => [[
                ['folder_id' => 1, 'name' => 'Alpha', 'position' => 4],
            ], [['id' => 8, 'order' => 4]], ['item:8', 'folder:1']],
            'name order ignores case' => [[
                ['folder_id' => 10, 'name' => 'Beta', 'position' => 3],
                ['folder_id' => 20, 'name' => 'alpha', 'position' => 3],
            ], [], ['folder:20', 'folder:10']],
            'name order ignores multibyte case' => [[
                ['folder_id' => 2, 'name' => 'École', 'position' => 3],
                ['folder_id' => 1, 'name' => 'école', 'position' => 3],
            ], [], ['folder:1', 'folder:2']],
            'folder id breaks case-insensitive name ties' => [[
                ['folder_id' => 10, 'name' => 'Week', 'position' => 3],
                ['folder_id' => 2, 'name' => 'week', 'position' => 3],
            ], [], ['folder:2', 'folder:10']],
        ];
    }
}
