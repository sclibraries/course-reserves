<?php

use PHPUnit\Framework\Assert;

/** Synthetic course data and assertions for the copy-forward retry cases. */
trait Api116B3c1b2ReactivateRetrySupport
{
    private function courseWithSource($suffix)
    {
        $uuid = $this->syntheticUuid();
        $course = $this->fixtures->createCourseOffering([
            'permanent_course_uuid' => $uuid,
            'course_name' => $this->prefix . $suffix . ' original course',
            'course_number' => $this->prefix . $suffix,
            'department_id' => $this->prefix . 'original department',
            'department_name' => $this->prefix . 'original department name',
            'location_id' => $this->prefix . 'original location',
            'location_name' => $this->prefix . 'original location name',
        ], [
            'folio_course_id' => $this->prefix . $suffix . '-initial-folio',
            'term_id' => $this->prefix . $suffix . '-initial-term',
            'term_name' => 'Initial term',
            'section_name' => '01',
        ]);
        $course['permanent_course_uuid'] = $uuid;
        $db = Yii::$app->db;
        $db->createCommand()->insert('course_offerings', [
            'course_id' => $course['course_id'],
            'folio_course_id' => $this->prefix . $suffix . '-source-folio',
            'term_id' => $this->prefix . $suffix . '-source-term',
            'term_name' => 'Source term',
            'section_name' => '01',
            'start_date' => '2026-01-01 00:00:00',
            'end_date' => '2026-05-01 00:00:00',
        ])->execute();
        $source = ['offering_id' => (int)$db->getLastInsertID()];
        $this->extraOfferingIds[] = $source['offering_id'];
        $this->targetKeys[] = ['course_id' => $course['course_id'], 'term_id' => $this->targetTerm($suffix)];
        $resources = [
            $this->fixtures->createElectronicDestination($source['offering_id'], $suffix . '-copy-source-first'),
            $this->fixtures->createElectronicDestination($source['offering_id'], $suffix . '-copy-source-second'),
        ];
        return [$course, $source, $resources];
    }

    private function payload($uuid, $suffix)
    {
        return ['params' => [
            'permanentCourseUUID' => $uuid,
            'folioCourseId' => $this->prefix . $suffix . '-target-folio',
            'courseOfferings' => [
                'course' => [
                    'course_name' => $this->prefix . $suffix . ' updated course',
                    'department_id' => $this->prefix . 'updated department id',
                    'department_name' => $this->prefix . 'updated department',
                    'location_id' => $this->prefix . 'updated location id',
                    'location_name' => $this->prefix . 'updated location',
                ],
                'offering' => [
                    'folio_course_id' => $this->prefix . $suffix . '-target-folio',
                    'term_id' => $this->targetTerm($suffix),
                    'term_name' => 'Target term',
                    'section_name' => '01',
                    'start_date' => '2037-01-10T00:00:00Z',
                    'end_date' => '2037-06-30T23:59:59Z',
                ],
            ],
        ]];
    }

    private function targetTerm($suffix)
    {
        return $this->prefix . $suffix . '-target-term';
    }

    private function withUnforced(callable $callback)
    {
        $db = Api116B1CommittedConnection::unforced(Yii::$app->db);
        try {
            return call_user_func($callback, $db);
        } finally {
            $db->close();
        }
    }

    private function course($courseId, $db = null)
    {
        $db = $db ?: Yii::$app->db;
        return $db->createCommand(
            'SELECT * FROM courses WHERE course_id = :id', [':id' => $courseId]
        )->queryOne();
    }

    private function target($courseId, $suffix, $db = null)
    {
        $db = $db ?: Yii::$app->db;
        return $db->createCommand(
            'SELECT * FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id '
            . 'AND section_name = :section',
            [':course_id' => $courseId, ':term_id' => $this->targetTerm($suffix), ':section' => '01']
        )->queryOne();
    }

    private function sourceOffering($courseId, $suffix, $db = null)
    {
        $db = $db ?: Yii::$app->db;
        return $db->createCommand(
            'SELECT offering_id FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id',
            [':course_id' => $courseId, ':term_id' => $this->prefix . $suffix . '-source-term']
        )->queryOne();
    }

    private function targetCount($courseId, $suffix, $db = null)
    {
        $db = $db ?: Yii::$app->db;
        return (int)$db->createCommand(
            'SELECT COUNT(*) FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id '
            . 'AND section_name = :section',
            [':course_id' => $courseId, ':term_id' => $this->targetTerm($suffix), ':section' => '01']
        )->queryScalar();
    }

    private function pairCount($offeringId, $resourceId, $db = null)
    {
        $db = $db ?: Yii::$app->db;
        return (int)$db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE offering_id = :offering_id AND resource_id = :resource_id',
            [':offering_id' => $offeringId, ':resource_id' => $resourceId]
        )->queryScalar();
    }

    private function pairCountForTerm($courseId, $suffix, $db = null)
    {
        $db = $db ?: Yii::$app->db;
        return (int)$db->createCommand(
            'SELECT COUNT(*) FROM course_resources cr INNER JOIN course_offerings co '
            . 'ON co.offering_id = cr.offering_id WHERE co.course_id = :course_id AND co.term_id = :term_id',
            [':course_id' => $courseId, ':term_id' => $this->targetTerm($suffix)]
        )->queryScalar();
    }

    private function publicationCounts($db = null)
    {
        $db = $db ?: Yii::$app->db;
        $counts = [];
        foreach ([
            'publication_destinations', 'publication_attachments', 'submission_publication_state', 'workflow_events',
        ] as $table) {
            $counts[$table] = (int)$db->createCommand('SELECT COUNT(*) FROM ' . $table)->queryScalar();
        }
        return $counts;
    }

    private function resourcePairsForCourse($courseId, $db)
    {
        return $db->createCommand(
            'SELECT cr.* FROM course_resources cr INNER JOIN course_offerings co '
            . 'ON co.offering_id = cr.offering_id WHERE co.course_id = :course_id ORDER BY cr.course_resource_id',
            [':course_id' => $courseId]
        )->queryAll();
    }

    private function assertFailureAfterStatement(array $queries, $statementPattern)
    {
        $statementIndex = null;
        $rollbackIndex = null;
        foreach ($queries as $index => $sql) {
            if ($statementIndex === null && preg_match($statementPattern, $sql)) {
                $statementIndex = $index;
            }
            if ($rollbackIndex === null && preg_match('/^\\s*ROLLBACK\\s*$/i', $sql)) {
                $rollbackIndex = $index;
            }
        }
        Assert::assertNotNull($statementIndex, 'The injected statement was not recorded.');
        Assert::assertNotNull($rollbackIndex, 'The injected attempt did not roll back.');
        Assert::assertLessThan($rollbackIndex, $statementIndex);
    }

    private function cleanupForwardRows()
    {
        $db = Yii::$app->db;
        $offeringIds = $this->extraOfferingIds;
        foreach ($this->targetKeys as $target) {
            $offeringIds = array_merge($offeringIds, $db->createCommand(
                'SELECT offering_id FROM course_offerings WHERE course_id = :course_id AND term_id = :term_id',
                [':course_id' => $target['course_id'], ':term_id' => $target['term_id']]
            )->queryColumn());
        }
        $offeringIds = array_values(array_unique(array_map('intval', $offeringIds)));
        if (!$offeringIds) {
            return;
        }
        $db->createCommand()->delete('course_resources', ['offering_id' => $offeringIds])->execute();
        $db->createCommand()->delete('course_offerings', ['offering_id' => $offeringIds])->execute();
    }

    private function failOnResourceInsert($resourceId)
    {
        return '~^INSERT\\s+INTO\\s+`?course_resources`?\\s*\\([^)]*\\)\\s*VALUES\\s*\\([^,]+,\\s*\'?' .
            preg_quote((string)$resourceId, '~') . '\'?\\s*,~i';
    }

    private function sendReactivateRequest(FunctionalTester $I, $method, $route, array $body)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->staffToken);
        $I->sendJsonRequest($method, $route, $body);
    }

    private function response(FunctionalTester $I)
    {
        $body = json_decode($I->grabPageSource(), true);
        Assert::assertIsArray($body);
        return $body;
    }

    private function assertDecidingReadsAreCurrent(array $queries, $attemptCount)
    {
        $normalized = array_map(function ($sql) {
            return preg_replace('/\\s+/', ' ', trim($sql));
        }, $queries);
        $discoveryIndexes = [];
        $lockIndexes = [];
        foreach ($normalized as $index => $sql) {
            if (preg_match(
                '/^SELECT\\s+`?offering_id`?\\s+FROM\\s+`?course_offerings`?\\s+'
                . 'WHERE\\s+`?course_id`?\\s*=/i',
                $sql
            )) {
                $discoveryIndexes[] = $index;
            }
            if (preg_match(
                '/\\bFROM\\s+`?course_offerings`?\\s+WHERE\\s+`?offering_id`?\\s+IN\\s*\\([^)]*\\)\\s+'
                . 'ORDER\\s+BY\\s+`?offering_id`?\\s+FOR\\s+UPDATE\\b/i',
                $sql
            )) {
                $lockIndexes[] = $index;
            }
        }
        Assert::assertCount($attemptCount, $discoveryIndexes, 'Each attempt must discover the course offerings.');
        Assert::assertCount($attemptCount, $lockIndexes, 'Each attempt must lock the known offerings.');
        $nonDecidingReadAllowlist = []; // Every post-lock SELECT in this path can decide a write or response.
        for ($attempt = 0; $attempt < $attemptCount; $attempt++) {
            Assert::assertLessThan($lockIndexes[$attempt], $discoveryIndexes[$attempt]);
            $end = $attempt + 1 < $attemptCount ? $discoveryIndexes[$attempt + 1] : count($normalized);
            if ($attempt + 1 < $attemptCount) {
                Assert::assertLessThan($lockIndexes[$attempt + 1], $discoveryIndexes[$attempt + 1]);
            }
            Assert::assertLessThan($end, $lockIndexes[$attempt]);
            for ($index = $lockIndexes[$attempt] + 1; $index < $end; $index++) {
                $sql = $normalized[$index];
                if (!preg_match('/^SELECT\\b/i', $sql)) {
                    continue;
                }
                $currentRead = preg_match('/\\bFOR\\s+UPDATE\\b|\\bLOCK\\s+IN\\s+SHARE\\s+MODE\\b/i', $sql);
                $allowlisted = null;
                foreach ($nonDecidingReadAllowlist as $name => $pattern) {
                    if (preg_match($pattern, $sql)) {
                        $allowlisted = $name;
                        break;
                    }
                }
                Assert::assertTrue(
                    $currentRead || $allowlisted !== null,
                    'Unlisted plain SELECT after offering lock: '
                    . ($allowlisted === null ? '' : '(' . $allowlisted . ') ') . $sql
                );
            }
        }
    }
}
