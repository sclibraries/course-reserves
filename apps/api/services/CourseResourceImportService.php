<?php

namespace app\services;

use Yii;
use yii\helpers\Console;

/** Imports resources in offering, course, resource, material type, then pair lock order. */
class CourseResourceImportService
{
    private $probe;

    public function __construct(?PublicationDestinationProbe $probe = null)
    {
        $this->probe = $probe ?: new NullPublicationDestinationProbe();
    }

    public function import(array $rows)
    {
        $attempt = 0;
        try {
            return Transactional::retrying(function () use ($rows, &$attempt) {
                $attempt++;
                $this->probe->checkpoint('attempt_started', $attempt);
                $discovered = $this->discoverMembership($rows);
                $resources = $this->discoverResources($rows);
                $offeringIds = [];
                foreach ($discovered as $membership) {
                    if ($membership !== null) {
                        $offeringIds = array_merge($offeringIds, $membership['offering_ids']);
                    }
                }
                $offeringIds = PublicationDestinationLock::ids($offeringIds);
                $this->probe->checkpoint('discovered', $attempt, ['offering_ids' => $offeringIds]);
                (new PublicationDestinationLock())->lock(['offering_ids' => $offeringIds]);
                $this->probe->checkpoint('locked', $attempt, ['offering_ids' => $offeringIds]);
                $membership = $this->lockAndVerifyMembership($discovered);
                $resourceIds = $this->lockAndVerifyResources($resources);

                $rowLines = [];
                foreach ($rows as $index => $row) {
                    $rowLines[$index] = [["\nProcessing resource [{$index}]: {$row['name']}\n", Console::FG_YELLOW]];
                    $key = $this->membershipKey($row['legacy_resource_id']);
                    if ($resourceIds[$key] !== null) {
                        $resourceId = $resourceIds[$key];
                        $rowLines[$index][] = ["  Resource already exists (ID: {$resourceId})\n", Console::FG_BLUE];
                        continue;
                    }
                    $materialTypeId = $this->materialTypeId($row['type'], $rowLines[$index]);
                    Yii::$app->db->createCommand()->insert('resources', [
                        'legacy_resource_id' => $row['legacy_resource_id'],
                        'name' => $this->sanitizeText($row['name']),
                        'item_url' => $row['url'],
                        'use_proxy' => $row['use_proxy'] ? 1 : 0,
                        'description' => $this->sanitizeText($row['description']),
                        'material_type_id' => $materialTypeId,
                    ])->execute();
                    $resourceId = (int)Yii::$app->db->getLastInsertID();
                    $resourceIds[$key] = $resourceId;
                    $rowLines[$index][] = ["  Created resource (ID: {$resourceId})\n", Console::FG_GREEN];
                }

                $lines = [];
                $linked = 0;
                $notLinked = 0;
                foreach ($rows as $index => $row) {
                    $resourceId = $resourceIds[$this->membershipKey($row['legacy_resource_id'])];
                    foreach ($row['course_ids'] as $legacyCourseId) {
                        $course = $membership[$this->membershipKey($legacyCourseId)];
                        if ($course === null) {
                            $rowLines[$index][] = ["  No course found with legacy ID: {$legacyCourseId}\n",
                                Console::FG_RED];
                            $notLinked++;
                            continue;
                        }
                        if (!$course['offering_ids']) {
                            $courseId = $course['course_id'];
                            $rowLines[$index][] = ["  No offerings found for course ID: {$courseId} "
                                . "(legacy ID: {$legacyCourseId})\n", Console::FG_YELLOW];
                            $notLinked++;
                            continue;
                        }
                        foreach ($course['offering_ids'] as $offeringId) {
                            $existingLink = Yii::$app->db->createCommand(
                                'SELECT course_resource_id FROM course_resources '
                                . 'WHERE offering_id = :offeringId AND resource_id = :resourceId FOR UPDATE',
                                [':offeringId' => $offeringId, ':resourceId' => $resourceId]
                            )->queryOne();
                            if ($existingLink) {
                                $rowLines[$index][] = ["  Resource already linked to offering ID: {$offeringId}\n",
                                    Console::FG_BLUE];
                                continue;
                            }
                            Yii::$app->db->createCommand()->insert('course_resources', [
                                'offering_id' => $offeringId,
                                'resource_id' => $resourceId,
                            ])->execute();
                            $linked++;
                            $rowLines[$index][] = ["  Linked resource to course offering ID: {$offeringId}\n",
                                Console::FG_GREEN];
                            $this->probe->checkpoint('link_inserted', $attempt, [
                                'offering_id' => $offeringId,
                                'resource_id' => $resourceId,
                            ]);
                        }
                    }
                    $processed = $index + 1;
                    if ($processed % 10 === 0) {
                        $rowLines[$index][] = ["Processed: {$processed} / " . count($rows) . "\n", null];
                    }
                    $lines = array_merge($lines, $rowLines[$index]);
                }

                $this->probe->checkpoint('before_commit', $attempt);
                return [
                    'lines' => $lines,
                    'processed' => count($rows),
                    'linked' => $linked,
                    'not_linked' => $notLinked,
                ];
            });
        } catch (\Throwable $exception) {
            if ($attempt === 0 && ($exception instanceof \yii\db\Exception || $exception instanceof \PDOException)) {
                throw new CourseResourceImportStartException(
                    'Could not start resource import transaction.', 0, $exception
                );
            }
            throw $exception;
        }
    }

    private function discoverMembership(array $rows)
    {
        $membership = [];
        foreach ($this->legacyCourseIds($rows) as $legacyCourseId) {
            $course = Yii::$app->db->createCommand(
                'SELECT course_id FROM courses WHERE legacy_course_id = :legacyId',
                [':legacyId' => $legacyCourseId]
            )->queryOne();
            if (!$course) {
                $membership[$this->membershipKey($legacyCourseId)] = null;
                continue;
            }
            $courseId = (int)$course['course_id'];
            $offerings = Yii::$app->db->createCommand(
                'SELECT offering_id FROM course_offerings WHERE course_id = :courseId ORDER BY offering_id',
                [':courseId' => $courseId]
            )->queryColumn();
            $membership[$this->membershipKey($legacyCourseId)] = [
                'course_id' => $courseId,
                'offering_ids' => array_map('intval', $offerings),
            ];
        }
        return $membership;
    }
    private function discoverResources(array $rows)
    {
        $resources = [];
        foreach ($rows as $row) {
            $key = $this->membershipKey($row['legacy_resource_id']);
            if (array_key_exists($key, $resources)) {
                continue;
            }
            $resource = Yii::$app->db->createCommand(
                'SELECT resource_id FROM resources WHERE legacy_resource_id = :legacyId',
                [':legacyId' => $row['legacy_resource_id']]
            )->queryOne();
            $resources[$key] = $resource ? (int)$resource['resource_id'] : null;
        }
        return $resources;
    }

    private function lockAndVerifyMembership(array $discovered)
    {
        $current = [];
        foreach ($discovered as $key => $known) {
            if ($known === null) {
                $current[$key] = null;
                continue;
            }
            $legacyCourseId = substr($key, strlen('legacy:'));
            $course = Yii::$app->db->createCommand(
                'SELECT course_id, legacy_course_id FROM courses WHERE course_id = :courseId FOR UPDATE',
                [':courseId' => $known['course_id']]
            )->queryOne();
            if (!$course || (string)$course['legacy_course_id'] !== (string)$legacyCourseId) {
                throw new ItemAssociationChanged('The course changed during resource import.');
            }
            $courseId = (int)$course['course_id'];
            $offerings = Yii::$app->db->createCommand(
                'SELECT offering_id FROM course_offerings WHERE course_id = :courseId '
                . 'ORDER BY offering_id FOR UPDATE',
                [':courseId' => $courseId]
            )->queryColumn();
            $current[$key] = [
                'course_id' => $courseId,
                'offering_ids' => array_map('intval', $offerings),
            ];
            if ($current[$key] !== $known) {
                throw new ItemAssociationChanged('The course offerings changed during resource import.');
            }
        }
        return $current;
    }

    private function lockAndVerifyResources(array $discovered)
    {
        $ids = array_filter($discovered, function ($id) {
            return $id !== null;
        });
        asort($ids, SORT_NUMERIC);
        foreach ($ids as $key => $resourceId) {
            $legacyResourceId = substr($key, strlen('legacy:'));
            $resource = Yii::$app->db->createCommand(
                'SELECT resource_id, legacy_resource_id FROM resources WHERE resource_id = :resourceId FOR UPDATE',
                [':resourceId' => $resourceId]
            )->queryOne();
            if (!$resource || (string)$resource['legacy_resource_id'] !== (string)$legacyResourceId) {
                throw new ItemAssociationChanged('The resource changed during resource import.');
            }
        }
        return $discovered;
    }

    private function legacyCourseIds(array $rows)
    {
        $ids = [];
        foreach ($rows as $row) {
            foreach ($row['course_ids'] as $legacyCourseId) {
                $ids[] = $legacyCourseId;
            }
        }
        return array_values(array_unique($ids));
    }

    private function membershipKey($legacyId)
    {
        return 'legacy:' . $legacyId;
    }

    private function materialTypeId($typeString, array &$lines)
    {
        if (empty($typeString)) {
            return null;
        }
        $mappings = [
            'book' => ['book', 'ebook', 'e-book', 'chapter'],
            'article' => ['article', 'journal', 'paper'],
            'media' => ['media', 'audio', 'video', 'dvd', 'cd'],
            'website' => ['website', 'web', 'online', 'url'],
            'instructor' => ['instructor', 'syllabus', 'handout'],
        ];
        $typeStringLower = strtolower($typeString);
        $typeToUse = null;
        foreach ($mappings as $materialType => $keywords) {
            foreach ($keywords as $keyword) {
                if (strpos($typeStringLower, $keyword) !== false) {
                    $typeToUse = $materialType;
                    break 2;
                }
            }
        }
        if ($typeToUse) {
            $lines[] = ["  Mapped '{$typeString}' to existing type '{$typeToUse}'\n", Console::FG_BLUE];
            $materialType = $this->findMaterialType($typeToUse);
            if ($materialType) {
                return $materialType['material_type_id'];
            }
        }
        $materialType = $this->findMaterialType($typeString);
        if ($materialType) {
            return $materialType['material_type_id'];
        }
        $lines[] = ["  Creating new material type: '{$typeString}'\n", Console::FG_GREEN];
        Yii::$app->db->createCommand()->insert('material_types', [
            'name' => $typeString,
            'description' => $typeString,
        ])->execute();
        return (int)Yii::$app->db->getLastInsertID();
    }

    private function findMaterialType($name)
    {
        return Yii::$app->db->createCommand(
            'SELECT material_type_id FROM material_types WHERE name = :name FOR UPDATE',
            [':name' => $name]
        )->queryOne();
    }

    private function sanitizeText($text)
    {
        if ($text === null) {
            return null;
        }
        $text = preg_replace('/\p{C}/u', ' ', $text);
        $text = iconv('UTF-8', 'UTF-8//IGNORE', $text);
        return str_replace(["\r", "\n\n\n"], ["\n", "\n\n"], $text);
    }
}
