<?php

use app\services\SyllabusStore;
use PHPUnit\Framework\Assert;

trait Api116B3c3c2StaffCreateSupport
{
    private function assertAttemptReadsAndLockOrder(array $queries, $attempts, array $offeringIds, array $courseIds)
    {
        $segments = [];
        $segment = [];
        foreach ($queries as $query) {
            if (strtoupper(trim($query)) === 'ROLLBACK') {
                $segments[] = $segment;
                $segment = [];
            } else {
                $segment[] = $query;
            }
        }
        if ($segment) $segments[] = $segment;
        Assert::assertCount($attempts, $segments);
        sort($offeringIds, SORT_NUMERIC);
        sort($courseIds, SORT_NUMERIC);

        foreach ($segments as $segment) {
            $offeringLockPattern = '/SELECT [`]?offering_id[`]? FROM [`]?course_offerings[`]? '
                . 'WHERE [`]?offering_id[`]? IN\s*\(([^)]*)\) ORDER BY [`]?offering_id[`]? FOR UPDATE/i';
            $offeringLocks = $this->matchingIndexes($segment, $offeringLockPattern);
            $locks = $this->matchingIndexes($segment, '/\b(?:FOR UPDATE|LOCK IN SHARE MODE)\b/i');
            Assert::assertNotEmpty($offeringLocks);
            Assert::assertSame($offeringLocks[0], $locks[0], 'The first lock must be the offering lock.');
            Assert::assertSame($offeringIds, $this->sqlIds($segment[$offeringLocks[0]]));

            foreach (array_slice($segment, 0, $locks[0]) as $query) {
                Assert::assertSame(0, preg_match('/\b(?:FOR UPDATE|LOCK IN SHARE MODE)\b/i', $query));
            }
            Assert::assertNotEmpty($this->matchingIndexes(array_slice($segment, 0, $locks[0]),
                '/SELECT \* FROM [`]?courses[`]? WHERE .*course_number.*location_id/i'));
            Assert::assertNotEmpty($this->matchingIndexes(array_slice($segment, 0, $locks[0]),
                '/SELECT \* FROM [`]?course_offerings[`]? WHERE .*section_name/i'));

            $coursePattern = '/SELECT [`]?course_id[`]? FROM [`]?courses[`]? WHERE '
                . '[`]?course_id[`]? IN\s*\(([^)]*)\).*FOR UPDATE/i';
            $courseLocks = $this->matchingIndexes($segment, $coursePattern);
            Assert::assertCount(1, $courseLocks);
            Assert::assertSame($courseIds, $this->sqlIds($segment[$courseLocks[0]]));
            Assert::assertGreaterThan($offeringLocks[0], $courseLocks[0]);
            $writes = $this->matchingIndexes($segment, '/INSERT INTO [`]?faculty_submissions[`]?/i');
            Assert::assertCount(1, $writes);
            Assert::assertGreaterThan($courseLocks[0], $writes[0]);

            $duplicate = $this->matchingIndexes($segment,
                '/SELECT \* FROM [`]?faculty_submissions[`]? WHERE .*shibboleth_user_id.*FOR UPDATE/i');
            $materialType = $this->matchingIndexes($segment,
                '/SELECT [`]?material_type_id[`]? FROM [`]?material_types[`]? WHERE .*FOR UPDATE/i');
            Assert::assertCount(1, $duplicate);
            Assert::assertCount(1, $materialType);
            Assert::assertGreaterThan($offeringLocks[0], $duplicate[0]);
            Assert::assertGreaterThan($offeringLocks[0], $materialType[0]);
        }
    }

    private function sqlIds($sql)
    {
        Assert::assertSame(1, preg_match('/\bIN\s*\(([^)]*)\)/i', $sql, $match));
        preg_match_all('/\d+/', $match[1], $ids);
        $ids = array_map('intval', $ids[0]);
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    private function matchingIndexes(array $queries, $pattern)
    {
        $matches = [];
        foreach ($queries as $index => $sql) {
            if (preg_match($pattern, $sql)) $matches[] = $index;
        }
        return $matches;
    }

    private function storedFiles()
    {
        $files = glob($this->syllabusDirectory . DIRECTORY_SEPARATOR . '*') ?: [];
        sort($files);
        return array_map('basename', $files);
    }

    private function ownerSubmissionCount()
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM faculty_submissions WHERE shibboleth_user_id = :owner',
            [':owner' => $this->prefix . 'faculty']
        )->queryScalar();
    }

    private function cleanupSubmissions()
    {
        $db = \Yii::$app->db;
        $ids = $db->createCommand(
            'SELECT submission_id FROM faculty_submissions WHERE shibboleth_user_id LIKE :owner',
            [':owner' => $this->prefix . 'faculty%']
        )->queryColumn();
        if ($ids) {
            $paths = $db->createCommand(
                'SELECT stored_path FROM submission_syllabi WHERE submission_id IN ('
                . implode(',', array_map('intval', $ids)) . ')'
            )->queryColumn();
            foreach ([
                'workflow_events', 'submission_syllabi', 'submission_communications', 'submission_metadata',
                'submission_publication_state', 'submission_new_resources', 'submission_reuse_resources',
                'submission_folders',
            ] as $table) {
                $db->createCommand()->delete($table, ['submission_id' => $ids])->execute();
            }
            $db->createCommand()->delete('faculty_submissions', ['submission_id' => $ids])->execute();
            foreach ($paths as $path) {
                $stored = $this->syllabusDirectory . DIRECTORY_SEPARATOR . basename($path);
                if (is_file($stored)) @unlink($stored);
            }
        }
    }

    private function removeNewFiles()
    {
        foreach (array_diff($this->storedFiles(), $this->filesBefore) as $file) {
            $path = $this->syllabusDirectory . DIRECTORY_SEPARATOR . $file;
            if (is_file($path)) @unlink($path);
        }
        @rmdir($this->syllabusDirectory);
    }
}

class TestApi116B3c3c2TrackingSyllabusStore extends SyllabusStore
{
    public $inserted = [];

    public function add($submissionId, array $payload, array $actor, &$storedBasename = null)
    {
        $syllabus = parent::add($submissionId, $payload, $actor, $storedBasename);
        $this->inserted[] = [
            'basename' => $storedBasename,
            'submission_id' => (int)$submissionId,
            'id' => $syllabus['id'],
        ];
        return $syllabus;
    }
}
