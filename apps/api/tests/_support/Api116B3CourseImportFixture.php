<?php

class Api116B3CourseImportFixture
{
    private $csvFiles = [];
    private $resourceIds = [];
    private $courseResourceIds = [];
    private $destinationIds = [];
    private $attachmentIds = [];
    public $prefix;
    public $resourceNames;
    public $courseIds = [];
    public $offeringIds = [];
    public $legacyCourseId;
    public $existingLegacyCourseId;
    public $unknownLegacyCourseId;
    public $newLegacyResourceId;
    public $existingLegacyResourceId;
    public $unknownLegacyResourceId;
    public $existingOfferingId;
    public $materialType;

    public function __construct($prefix, $baseId, $materialType)
    {
        $this->prefix = $prefix;
        $this->legacyCourseId = $baseId;
        $this->existingLegacyCourseId = $baseId + 1;
        $this->unknownLegacyCourseId = $baseId + 2;
        $this->newLegacyResourceId = $baseId + 3;
        $this->existingLegacyResourceId = $baseId + 4;
        $this->unknownLegacyResourceId = $baseId + 5;
        $this->materialType = $materialType;
        $this->resourceNames = [
            $prefix . 'new resource', $prefix . 'existing-resource', $prefix . 'unknown-resource',
        ];
        $this->createCourse($this->legacyCourseId, 'two-offerings', ['01', '02']);
        $this->createCourse($this->existingLegacyCourseId, 'existing-pair', ['01']);
        $this->createExistingPair();
    }

    public function trackOffering($offeringId)
    {
        $this->offeringIds[] = (int)$offeringId;
    }

    public function cleanup()
    {
        $db = Yii::$app->db;
        foreach ($this->csvFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $resourceIds = (new \yii\db\Query())->select('resource_id')->from('resources')
            ->where(['name' => $this->resourceNames])->column($db);
        $resourceIds = array_values(array_unique(array_merge($this->resourceIds, $resourceIds)));
        if ($this->attachmentIds) {
            $db->createCommand()->delete('publication_attachments', ['id' => $this->attachmentIds])->execute();
        }
        if ($this->destinationIds) {
            $db->createCommand()->delete('publication_destinations', ['id' => $this->destinationIds])->execute();
        }
        if ($resourceIds) {
            $linkIds = (new \yii\db\Query())->select('course_resource_id')->from('course_resources')
                ->where(['resource_id' => $resourceIds])->column($db);
            $linkIds = array_values(array_unique(array_merge($this->courseResourceIds, $linkIds)));
            if ($linkIds) {
                $db->createCommand()->delete('course_resources', ['course_resource_id' => $linkIds])->execute();
            }
            $db->createCommand()->delete('resource_links', ['resource_id' => $resourceIds])->execute();
            $db->createCommand()->delete('resource_metadata', ['resource_id' => $resourceIds])->execute();
            $db->createCommand()->delete('resources', ['resource_id' => $resourceIds])->execute();
        }
        $db->createCommand()->delete('material_types', ['name' => $this->materialType])->execute();
        $db->createCommand()->delete('course_offerings', ['offering_id' => $this->offeringIds])->execute();
        $db->createCommand()->delete('courses', ['course_id' => $this->courseIds])->execute();
    }

    public function csvFile()
    {
        $file = tempnam(sys_get_temp_dir(), 'test-api116b3-');
        $this->csvFiles[] = $file;
        $handle = fopen($file, 'w');
        fputcsv($handle, ['id', 'type', 'name', 'description', 'url', 'proxy', 'course_ids']);
        $this->writeCsvResource($handle, $this->newLegacyResourceId, $this->materialType,
            'new' . chr(1) . 'resource', 1, $this->legacyCourseId);
        $this->writeCsvResource($handle, $this->existingLegacyResourceId, 'book', 'existing-resource', 0,
            $this->existingLegacyCourseId);
        $this->writeCsvResource($handle, $this->unknownLegacyResourceId, '', 'unknown-resource', 0,
            $this->unknownLegacyCourseId);
        fclose($handle);
        return $file;
    }

    public function malformedCsvFile()
    {
        $file = tempnam(sys_get_temp_dir(), 'test-api116b3-malformed-');
        $this->csvFiles[] = $file;
        $handle = fopen($file, 'w');
        fputcsv($handle, ['id', 'name', 'url']);
        fputcsv($handle, ['42']);
        fclose($handle);
        return $file;
    }

    public function resourceByName($name)
    {
        return Yii::$app->db->createCommand(
            'SELECT * FROM resources WHERE name = :name', [':name' => $name]
        )->queryOne();
    }

    public function resourceCount($legacyId)
    {
        return (int)Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM resources WHERE legacy_resource_id = :id', [':id' => $legacyId]
        )->queryScalar();
    }

    public function courseResourceCount()
    {
        return (int)Yii::$app->db->createCommand('SELECT COUNT(*) FROM course_resources WHERE resource_id IN '
            . '(SELECT resource_id FROM resources WHERE legacy_resource_id IN (:new_id, :existing_id, :unknown_id))', [
                ':new_id' => $this->newLegacyResourceId, ':existing_id' => $this->existingLegacyResourceId,
                ':unknown_id' => $this->unknownLegacyResourceId,
            ])->queryScalar();
    }

    public function importedRowCounts()
    {
        return [
            $this->resourceCount($this->newLegacyResourceId), $this->resourceCount($this->unknownLegacyResourceId),
            $this->courseResourceCount(), (int)Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM material_types WHERE name = :name', [':name' => $this->materialType]
            )->queryScalar(),
        ];
    }

    public function existingPairSnapshot()
    {
        return [
            Yii::$app->db->createCommand('SELECT * FROM course_resources WHERE course_resource_id = :id',
                [':id' => $this->courseResourceIds[0]])->queryOne(),
            Yii::$app->db->createCommand('SELECT * FROM publication_destinations WHERE id = :id',
                [':id' => $this->destinationIds[0]])->queryOne(),
            Yii::$app->db->createCommand('SELECT * FROM publication_attachments WHERE destination_id = :id ORDER BY id',
                [':id' => $this->destinationIds[0]])->queryAll(),
        ];
    }

    public function publicationCounts()
    {
        return [
            (int)Yii::$app->db->createCommand('SELECT COUNT(*) FROM publication_destinations')->queryScalar(),
            (int)Yii::$app->db->createCommand('SELECT COUNT(*) FROM publication_attachments')->queryScalar(),
        ];
    }

    public function expectedOfferingIds()
    {
        $ids = $this->offeringIds;
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    private function createCourse($legacyId, $suffix, array $sections)
    {
        $db = Yii::$app->db;
        $db->createCommand()->insert('courses', [
            'permanent_course_uuid' => $this->syntheticUuid(), 'legacy_course_id' => $legacyId,
            'course_name' => $this->prefix . $suffix, 'course_number' => $this->prefix . $suffix,
        ])->execute();
        $courseId = (int)$db->getLastInsertID();
        $this->courseIds[] = $courseId;
        foreach ($sections as $section) {
            $db->createCommand()->insert('course_offerings', [
                'offering_uuid' => $this->syntheticUuid(), 'course_id' => $courseId,
                'folio_course_id' => $this->prefix . $suffix . '-' . $section,
                'term_id' => $this->prefix . $suffix, 'term_name' => 'Synthetic test term', 'section_name' => $section,
            ])->execute();
            $offeringId = (int)$db->getLastInsertID();
            $this->offeringIds[] = $offeringId;
            if ($suffix === 'existing-pair') {
                $this->existingOfferingId = $offeringId;
            }
        }
    }

    private function createExistingPair()
    {
        $db = Yii::$app->db;
        $db->createCommand()->insert('resources', [
            'legacy_resource_id' => $this->existingLegacyResourceId,
            'name' => $this->prefix . 'existing-resource',
            'item_url' => 'https://example.test/' . $this->prefix . 'existing-resource',
        ])->execute();
        $resourceId = (int)$db->getLastInsertID();
        $this->resourceIds[] = $resourceId;
        $db->createCommand()->insert('course_resources', [
            'offering_id' => $this->existingOfferingId, 'resource_id' => $resourceId,
        ])->execute();
        $this->courseResourceIds[] = (int)$db->getLastInsertID();
        $db->createCommand()->insert('publication_destinations', [
            'destination_kind' => 'electronic', 'course_resource_id' => $this->courseResourceIds[0],
            'offering_id' => $this->existingOfferingId, 'origin_offering_id' => $this->existingOfferingId,
            'owner_item_kind' => 'new', 'owner_item_id' => $this->unknownLegacyResourceId,
            'owner_live' => 1, 'ownership_source' => 'published',
        ])->execute();
        $destinationId = (int)$db->getLastInsertID();
        $this->destinationIds[] = $destinationId;
        $db->createCommand()->insert('publication_attachments', [
            'destination_id' => $destinationId, 'item_kind' => 'reuse', 'item_id' => $this->unknownLegacyResourceId,
            'attached_snapshot_json' => '{"title":"Synthetic published item"}', 'live' => 1,
        ])->execute();
        $this->attachmentIds[] = (int)$db->getLastInsertID();
    }

    private function writeCsvResource($handle, $legacyId, $type, $name, $proxy, $courseId)
    {
        fputcsv($handle, [
            $legacyId, $type, $this->prefix . $name, 'Synthetic description',
            'https://example.test/' . $this->prefix . $name, $proxy, (string)$courseId,
        ]);
    }

    private function syntheticUuid()
    {
        return sprintf('%08x-%04x-4000-8000-%012x', random_int(1, 0x7fffffff), random_int(1, 65535),
            random_int(1, 0x7fffffff));
    }
}
