<?php

use yii\db\Migration;

class m261204_000001_create_course_folder_order extends Migration
{
    public function safeUp()
    {
        if ($this->db->schema->getTableSchema('course_folder_order', true) !== null) {
            return;
        }

        $this->execute(
            "CREATE TABLE `course_folder_order` (
                `offering_id` INT(11) NOT NULL,
                `folder_id` INT(11) NOT NULL,
                `position` INT(11) NOT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_course_folder_order_offering_folder` (`offering_id`, `folder_id`),
                KEY `idx_course_folder_order_offering_position` (`offering_id`, `position`),
                CONSTRAINT `fk_course_folder_order_offering` FOREIGN KEY (`offering_id`)
                    REFERENCES `course_offerings` (`offering_id`) ON DELETE CASCADE,
                CONSTRAINT `fk_course_folder_order_folder` FOREIGN KEY (`folder_id`)
                    REFERENCES `folders` (`folder_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function safeDown()
    {
        if ($this->db->schema->getTableSchema('course_folder_order', true) !== null) {
            $this->execute('DROP TABLE `course_folder_order`');
        }
    }
}
