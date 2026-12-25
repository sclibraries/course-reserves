<?php

use yii\db\Migration;

class m261224_000001_create_course_resource_sources extends Migration
{
    public function safeUp()
    {
        if ($this->db->schema->getTableSchema('course_resource_sources', true) !== null) {
            return;
        }

        $this->execute(
            "CREATE TABLE `course_resource_sources` (
                `offering_id` INT(11) NOT NULL,
                `source_resource_id` INT(11) NOT NULL,
                `course_resource_id` INT(11) NOT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_course_resource_sources_offering_source` (`offering_id`, `source_resource_id`),
                KEY `idx_course_resource_sources_source` (`source_resource_id`),
                KEY `idx_course_resource_sources_entry` (`course_resource_id`),
                CONSTRAINT `fk_course_resource_sources_source` FOREIGN KEY (`source_resource_id`)
                    REFERENCES `resources` (`resource_id`) ON DELETE CASCADE,
                CONSTRAINT `fk_course_resource_sources_entry` FOREIGN KEY (`course_resource_id`)
                    REFERENCES `course_resources` (`course_resource_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function safeDown()
    {
        if ($this->db->schema->getTableSchema('course_resource_sources', true) !== null) {
            $this->execute('DROP TABLE `course_resource_sources`');
        }
    }
}
