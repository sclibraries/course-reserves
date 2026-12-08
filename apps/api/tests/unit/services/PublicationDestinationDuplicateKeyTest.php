<?php

namespace tests\unit\services;

use app\services\PublicationDestinationDuplicateKey;
use yii\db\IntegrityException;

class PublicationDestinationDuplicateKeyTest extends \Codeception\Test\Unit
{
    private const KEYS = ['uq_pub_dest_course_resource'];

    public function testOnlyTheIndexNameAtTheMessageSuffixIsClassified()
    {
        $allowlistedValue = $this->duplicate(
            "Duplicate entry 'uq_pub_dest_course_resource' for key 'other_index'"
        );
        $mariaDbName = $this->duplicate(
            "Duplicate entry '7' for key 'uq_pub_dest_course_resource'"
        );
        $qualifiedName = $this->duplicate(
            "Duplicate entry '7' for key 'publication_destinations.uq_pub_dest_course_resource'"
        );

        $this->assertNull(PublicationDestinationDuplicateKey::name($allowlistedValue, self::KEYS));
        $this->assertSame(
            self::KEYS[0],
            PublicationDestinationDuplicateKey::name($mariaDbName, self::KEYS)
        );
        $this->assertSame(
            self::KEYS[0],
            PublicationDestinationDuplicateKey::name($qualifiedName, self::KEYS)
        );
    }

    private function duplicate($message)
    {
        return new IntegrityException('Synthetic duplicate', ['23000', 1062, $message]);
    }
}
