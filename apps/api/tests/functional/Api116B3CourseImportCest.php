<?php

require_once __DIR__ . '/../_support/Api116B1CommittedConnection.php';

use PHPUnit\Framework\Assert;
use app\commands\CourseImportController;
use app\services\CourseResourceImportService;
use app\services\PublicationDestinationProbe;
use yii\console\ExitCode;

class Api116B3CourseImportCest extends BaseFunctionalCest
{
    private $restore;
    private $prefix;
    private $csvFiles = [];
    private $courseIds = [];
    private $offeringIds = [];
    private $resourceIds = [];
    private $existingOfferingId;
    private $legacyCourseId, $existingLegacyCourseId, $unknownLegacyCourseId;
    private $newLegacyResourceId, $existingLegacyResourceId, $unknownLegacyResourceId;
    private $materialType;

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->restore = Api116B1CommittedConnection::swap();
        $suffix = substr(md5(uniqid('', true)), 0, 8);
        $this->prefix = 'test-api116b3-import-' . $suffix . '-';
        $baseId = 999000000 + random_int(100000, 999994);
        $this->legacyCourseId = $baseId;
        $this->existingLegacyCourseId = $baseId + 1;
        $this->unknownLegacyCourseId = $baseId + 2;
        $this->newLegacyResourceId = $baseId + 3;
        $this->existingLegacyResourceId = $baseId + 4;
        $this->unknownLegacyResourceId = $baseId + 5;
        $this->materialType = $this->prefix . 'material';
        $this->createCourse($this->legacyCourseId, 'two-offerings', ['01', '02']);
        $this->createCourse($this->existingLegacyCourseId, 'existing-pair', ['01']);
        $this->createExistingPair();
    }

    public function _after(FunctionalTester $I)
    {
        try {
            $db = Yii::$app->db;
            foreach ($this->csvFiles as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            $resourceIds = (new \yii\db\Query())->select('resource_id')->from('resources')
                ->where(['legacy_resource_id' => [
                    $this->newLegacyResourceId,
                    $this->existingLegacyResourceId,
                    $this->unknownLegacyResourceId,
                ]])->column($db);
            $resourceIds = array_values(array_unique(array_merge($this->resourceIds, $resourceIds)));
            if ($resourceIds) {
                $db->createCommand()->delete('course_resources', ['resource_id' => $resourceIds])->execute();
                $db->createCommand()->delete('resources', ['resource_id' => $resourceIds])->execute();
            }
            if ($this->materialType !== null) {
                $db->createCommand()->delete('material_types', ['name' => $this->materialType])->execute();
            }
            if ($this->offeringIds) {
                $db->createCommand()->delete('course_offerings', ['offering_id' => $this->offeringIds])->execute();
            }
            if ($this->courseIds) {
                $db->createCommand()->delete('courses', ['course_id' => $this->courseIds])->execute();
            }
        } finally {
            if ($this->restore !== null) {
                call_user_func($this->restore);
            }
        }
    }

    public function importResourcesCharacterizesLegacyOutput(FunctionalTester $I)
    {
        $result = $this->runImport($this->csvFile());
        Assert::assertSame(ExitCode::OK, $result['status'], $result['errors']);
        foreach ([0, 1, 2] as $index) {
            Assert::assertSame(1, substr_count($result['output'], "Processing resource [{$index}]:"));
        }
        Assert::assertStringContainsString('Resource already exists (ID:', $result['output']);
        Assert::assertStringContainsString("Resource already linked to offering ID: {$this->existingOfferingId}",
            $result['output']);
        Assert::assertStringContainsString('No course found with legacy ID: ' . $this->unknownLegacyCourseId,
            $result['output']);
        Assert::assertStringContainsString('Processed: 3, Linked: 2, Not linked: 1', $result['output']);
        Assert::assertStringContainsString('Resource import completed successfully!', $result['output']);
        foreach ([$this->newLegacyResourceId, $this->existingLegacyResourceId, $this->unknownLegacyResourceId] as $id) {
            Assert::assertSame(1, $this->resourceCount($id));
        }
        Assert::assertSame(3, $this->courseResourceCount());
    }

    public function repeatImportSkipsAllExistingPairs(FunctionalTester $I)
    {
        $file = $this->csvFile();
        $first = $this->runImport($file);
        $before = $this->importedRowCounts();
        $second = $this->runImport($file);

        Assert::assertSame(ExitCode::OK, $first['status'], $first['errors']);
        Assert::assertSame(ExitCode::OK, $second['status'], $second['errors']);
        Assert::assertSame($before, $this->importedRowCounts());
        Assert::assertStringContainsString('Processed: 3, Linked: 0, Not linked: 1', $second['output']);
        Assert::assertSame(3, substr_count($second['output'], 'Resource already linked to offering ID:'));
    }

    public function importRetriesDeadlocksAndPrintsOnlyCommittedAttempt(FunctionalTester $I)
    {
        $probe = $this->deadlockProbe(2);
        $result = $this->runImport($this->csvFile(), $probe);
        Assert::assertSame(ExitCode::OK, $result['status'], $result['errors']);
        Assert::assertSame(3, $probe->attempts);
        foreach ([0, 1, 2] as $index) {
            Assert::assertSame(1, substr_count($result['output'], "Processing resource [{$index}]:"));
        }
        Assert::assertSame(2, substr_count($result['output'], 'Created resource (ID:')); // new + unknown-course rows
        Assert::assertSame(1, substr_count($result['output'], 'Processed: 3, Linked: 2, Not linked: 1'));
        Assert::assertSame([1, 1, 3, 1], $this->importedRowCounts());
    }

    public function importExhaustionRollsBackAndOmitsSuccessOutput(FunctionalTester $I)
    {
        $before = $this->importedRowCounts();
        $probe = $this->deadlockProbe(3);
        $result = $this->runImport($this->csvFile(), $probe);

        Assert::assertSame(ExitCode::SOFTWARE, $result['status']);
        Assert::assertSame(3, $probe->attempts);
        Assert::assertSame($before, $this->importedRowCounts());
        Assert::assertStringContainsString('reference=', $result['errors']);
        Assert::assertStringNotContainsString('completed successfully', $result['output']);
        Assert::assertStringNotContainsString('Processing resource [0]:', $result['output']);
    }

    private function runImport($file, $probe = null)
    {
        $controller = new class('course-import', Yii::$app) extends CourseImportController {
            public $capturedOutput = '';
            public $capturedErrors = '';
            public $importService;

            public function stdout($string)
            {
                $this->capturedOutput .= $string;
                return strlen($string);
            }

            public function stderr($string)
            {
                $this->capturedErrors .= $string;
                return strlen($string);
            }

            protected function createResourceImportService()
            {
                return $this->importService ?: new CourseResourceImportService();
            }
        };
        if ($probe !== null) {
            $controller->importService = new CourseResourceImportService($probe);
        }
        $status = $controller->actionImportResources($file);
        return [
            'status' => $status,
            'output' => $controller->capturedOutput,
            'errors' => $controller->capturedErrors,
        ];
    }

    private function deadlockProbe($failures)
    {
        return new class($failures) implements PublicationDestinationProbe {
            private $failureLimit;
            private $failedAttempts = [];
            public $attempts = 0;

            public function __construct($failureLimit)
            {
                $this->failureLimit = $failureLimit;
            }

            public function checkpoint($phase, $attempt, array $context = [])
            {
                if ($phase === 'attempt_started') {
                    $this->attempts++;
                }
                if ($phase !== 'link_inserted' || $attempt > $this->failureLimit
                    || isset($this->failedAttempts[$attempt])
                ) {
                    return;
                }
                $this->failedAttempts[$attempt] = true;
                $previous = new PDOException('Synthetic deadlock after a course resource insert.');
                $previous->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
                throw Yii::$app->db->getSchema()->convertException($previous, 'INSERT INTO course_resources');
            }
        };
    }

    private function createCourse($legacyId, $suffix, array $sections)
    {
        $db = Yii::$app->db;
        $db->createCommand()->insert('courses', [
            'permanent_course_uuid' => $this->syntheticUuid(),
            'legacy_course_id' => $legacyId,
            'course_name' => $this->prefix . $suffix,
            'course_number' => $this->prefix . $suffix,
        ])->execute();
        $courseId = (int)$db->getLastInsertID();
        $this->courseIds[] = $courseId;
        foreach ($sections as $section) {
            $db->createCommand()->insert('course_offerings', [
                'offering_uuid' => $this->syntheticUuid(),
                'course_id' => $courseId,
                'folio_course_id' => $this->prefix . $suffix . '-' . $section,
                'term_id' => $this->prefix . $suffix,
                'term_name' => 'Synthetic test term',
                'section_name' => $section,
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
            'offering_id' => $this->existingOfferingId,
            'resource_id' => $resourceId,
        ])->execute();
    }

    private function csvFile()
    {
        $file = tempnam(sys_get_temp_dir(), 'test-api116b3-');
        $this->csvFiles[] = $file;
        $handle = fopen($file, 'w');
        fputcsv($handle, ['id', 'type', 'name', 'description', 'url', 'proxy', 'course_ids']);
        $this->writeCsvResource($handle, $this->newLegacyResourceId, $this->materialType, 'new-resource', 1,
            $this->legacyCourseId);
        $this->writeCsvResource($handle, $this->existingLegacyResourceId, 'book', 'existing-resource', 0,
            $this->existingLegacyCourseId);
        $this->writeCsvResource($handle, $this->unknownLegacyResourceId, '', 'unknown-resource', 0,
            $this->unknownLegacyCourseId);
        fclose($handle);
        return $file;
    }

    private function writeCsvResource($handle, $legacyId, $type, $name, $proxy, $courseId)
    {
        fputcsv($handle, [
            $legacyId, $type, $this->prefix . $name, 'Synthetic description',
            'https://example.test/' . $this->prefix . $name, $proxy, (string)$courseId,
        ]);
    }

    private function resourceCount($legacyId)
    {
        return (int)Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM resources WHERE legacy_resource_id = :id', [':id' => $legacyId]
        )->queryScalar();
    }

    private function courseResourceCount()
    {
        return (int)Yii::$app->db->createCommand('SELECT COUNT(*) FROM course_resources WHERE resource_id IN '
            . '(SELECT resource_id FROM resources WHERE legacy_resource_id IN (:new_id, :existing_id, :unknown_id))', [
                ':new_id' => $this->newLegacyResourceId, ':existing_id' => $this->existingLegacyResourceId,
                ':unknown_id' => $this->unknownLegacyResourceId,
            ])->queryScalar();
    }

    private function importedRowCounts()
    {
        return [
            $this->resourceCount($this->newLegacyResourceId),
            $this->resourceCount($this->unknownLegacyResourceId),
            $this->courseResourceCount(),
            (int)Yii::$app->db->createCommand('SELECT COUNT(*) FROM material_types WHERE name = :name',
                [':name' => $this->materialType])->queryScalar(),
        ];
    }
}
