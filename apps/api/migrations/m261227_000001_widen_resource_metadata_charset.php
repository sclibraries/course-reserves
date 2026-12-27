<?php

use yii\db\Migration;

class m261227_000001_widen_resource_metadata_charset extends Migration
{
    public function safeUp()
    {
        $metadataId = $this->db->createCommand(
            'SELECT metadata_id FROM resource_metadata '
            . 'WHERE OCTET_LENGTH(CONVERT(field_value USING utf8mb4)) > 65535 '
            . 'ORDER BY metadata_id LIMIT 1'
        )->queryScalar();
        if ($metadataId !== false) {
            echo 'Cannot widen resource_metadata: metadata_id ' . $metadataId
                . " field_value exceeds 65535 utf8mb4 bytes.\n";
            return false;
        }

        $this->execute(
            'ALTER TABLE `resource_metadata` '
            . 'MODIFY COLUMN `field_name` VARCHAR(255) CHARACTER SET utf8mb4 '
            . 'COLLATE utf8mb4_unicode_ci NOT NULL, '
            . 'MODIFY COLUMN `field_value` TEXT CHARACTER SET utf8mb4 '
            . 'COLLATE utf8mb4_unicode_ci NOT NULL'
        );
    }

    public function safeDown()
    {
        $metadataId = $this->db->createCommand(
            'SELECT metadata_id FROM resource_metadata WHERE '
            . 'BINARY CONVERT(field_name USING utf8mb4) <> '
            . 'BINARY CONVERT(CONVERT(field_name USING latin1) USING utf8mb4) '
            . 'OR BINARY CONVERT(field_value USING utf8mb4) <> '
            . 'BINARY CONVERT(CONVERT(field_value USING latin1) USING utf8mb4) '
            . 'ORDER BY metadata_id LIMIT 1'
        )->queryScalar();
        if ($metadataId !== false) {
            echo 'Cannot restore resource_metadata to latin1: metadata_id ' . $metadataId
                . " contains text that would change.\n";
            return false;
        }

        $this->execute(
            'ALTER TABLE `resource_metadata` '
            . 'MODIFY COLUMN `field_name` VARCHAR(255) CHARACTER SET latin1 '
            . 'COLLATE latin1_swedish_ci NOT NULL, '
            . 'MODIFY COLUMN `field_value` TEXT CHARACTER SET latin1 '
            . 'COLLATE latin1_swedish_ci NOT NULL'
        );
    }
}
