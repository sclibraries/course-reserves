<?php

namespace app\services;

use Yii;
use app\models\CourseOfferings;
use app\models\Courses;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;

/** Reads and assembles student-facing course resource responses. */
class PublicCourseResourcesReader
{
    public function resources($offeringId, $identity)
    {
        $offering = CourseOfferings::findOne($offeringId);
        if (!$offering) {
            throw new NotFoundHttpException('Course offering not found.');
        }
        $course = Courses::findOne($offering->course_id);
        if (!$course) {
            throw new NotFoundHttpException('Course not found.');
        }

        $sql = "
            SELECT r.*, cr.course_resource_id, cr.`order`, cr.start_visibility, cr.end_visibility,
                   cr.use_resource_visibility, cr.use_primary_link_visibility,
                   cr.primary_link_start_visibility, cr.primary_link_end_visibility,
                   f.folder_id AS folder_id, f.name AS folder_name, mt.name AS material_type_name
            FROM resources r
            JOIN course_resources cr ON r.resource_id = cr.resource_id
            LEFT JOIN folders f ON " . CourseFolderOrder::ELECTRONIC_FOLDER_ID . " = f.folder_id
            LEFT JOIN material_types mt ON r.material_type_id = mt.material_type_id
            WHERE cr.offering_id = :offering_id
            ORDER BY CASE WHEN cr.`order` IS NOT NULL AND cr.`order` != 999
                          THEN cr.`order` ELSE 999999 END ASC,
                     cr.course_resource_id ASC
        ";
        $resources = Yii::$app->db->createCommand($sql, [':offering_id' => $offeringId])->queryAll();

        foreach ($resources as &$resource) {
            $metadata = Yii::$app->db->createCommand(
                'SELECT field_name, field_value FROM resource_metadata WHERE resource_id = :resource_id',
                [':resource_id' => $resource['resource_id']]
            )->queryAll();
            $links = Yii::$app->db->createCommand(
                'SELECT * FROM resource_links WHERE resource_id = :resource_id ORDER BY `order` ASC',
                [':resource_id' => $resource['resource_id']]
            )->queryAll();
            $resource = PublicResourceFields::serialize(
                array_merge($resource, ['metadata' => $metadata, 'links' => $links]),
                $identity,
                true
            );
        }
        unset($resource);

        return [
            'course' => $course,
            'resources' => $resources,
            'folders' => (new CourseFolderOrder())->foldersForOffering($offeringId, $resources),
        ];
    }

    public function getResources($courseListingId, $identity)
    {
        $offering = CourseOfferings::findOne(['folio_course_id' => $courseListingId]);
        if (!$offering) {
            throw new NotFoundHttpException('Course offering not found.');
        }
        $course = Courses::findOne(['course_id' => $offering->course_id]);
        if (!$course) {
            throw new NotFoundHttpException('Course not found.');
        }

        $sql = "
            SELECT r.resource_id, r.name, r.item_url, r.description, r.external_note, r.internal_note,
                   r.assigned_pages, cr.start_visibility, cr.end_visibility,
                   cr.use_primary_link_visibility,
                   cr.primary_link_start_visibility, cr.primary_link_end_visibility, r.use_proxy,
                   f.folder_id AS folder_id, mt.name AS material_type_name,
                   rm.field_name, rm.field_value, cr.course_resource_id, cr.`order`, f.name AS folder_name
            FROM course_resources cr
            JOIN resources r ON cr.resource_id = r.resource_id
            LEFT JOIN material_types mt ON r.material_type_id = mt.material_type_id
            LEFT JOIN course_offerings co ON cr.offering_id = co.offering_id
            LEFT JOIN courses c ON co.course_id = c.course_id
            LEFT JOIN resource_metadata rm ON r.resource_id = rm.resource_id
            LEFT JOIN folders f ON " . CourseFolderOrder::ELECTRONIC_FOLDER_ID . " = f.folder_id
            WHERE co.folio_course_id = :courseListingId
            ORDER BY cr.`order` ASC
        ";
        $rows = Yii::$app->db->createCommand($sql, [':courseListingId' => $courseListingId])->queryAll();
        $resources = [];
        foreach ($rows as $row) {
            $id = $row['resource_id'];
            if (!isset($resources[$id])) {
                $resources[$id] = [
                    'resource_id' => $row['resource_id'], 'name' => $row['name'],
                    'item_url' => $row['item_url'], 'description' => $row['description'],
                    'external_note' => $row['external_note'], 'internal_note' => $row['internal_note'],
                    'assigned_pages' => $row['assigned_pages'],
                    'start_visibility' => $row['start_visibility'], 'end_visibility' => $row['end_visibility'],
                    'use_proxy' => $row['use_proxy'], 'folder_id' => $row['folder_id'],
                    'folder_name' => $row['folder_name'], 'material_type_name' => $row['material_type_name'],
                    'course_resource_id' => $row['course_resource_id'], 'order' => $row['order'],
                    'metadata' => [], 'links' => [],
                ];
            }
            if ($row['field_name'] !== null) {
                $resources[$id]['metadata'][] = [
                    'field_name' => $row['field_name'], 'field_value' => $row['field_value'],
                ];
            }
        }

        $resourceIds = array_keys($resources);
        if ($resourceIds) {
            $links = Yii::$app->db->createCommand(
                'SELECT link_id, resource_id, url, title, description, use_proxy, `order` FROM resource_links '
                . 'WHERE resource_id IN (' . implode(',', $resourceIds) . ') ORDER BY `order` ASC'
            )->queryAll();
            foreach ($links as $link) {
                $id = $link['resource_id'];
                if (isset($resources[$id])) {
                    $resources[$id]['links'][] = [
                        'link_id' => $link['link_id'], 'url' => $link['url'], 'title' => $link['title'],
                        'description' => $link['description'], 'use_proxy' => (bool)$link['use_proxy'],
                        'order' => $link['order'],
                    ];
                }
            }
        }

        $resources = PublicResourceFields::serializeMany(array_values($resources), $identity, true);
        return [
            'course' => $course,
            'resources' => $resources,
            'count' => count($resources),
            'folders' => (new CourseFolderOrder())->foldersForOffering($offering->offering_id, $resources),
        ];
    }

    public function getMergedResources($courseListingId, $identity)
    {
        if (!$courseListingId) {
            throw new BadRequestHttpException('Missing courseListingId parameter.');
        }
        $offering = CourseOfferings::findOne(['folio_course_id' => $courseListingId]);
        if (!$offering) {
            throw new NotFoundHttpException('Course offering not found.');
        }

        $electronicSql = "
            SELECT 'electronic' AS resource_type, r.resource_id AS id, r.name AS title,
                   r.item_url, r.description, r.external_note, r.internal_note, r.assigned_pages,
                   cr.start_visibility, cr.end_visibility, cr.use_resource_visibility, r.use_proxy,
                   f.folder_id AS folder_id, f.name AS folder_name, cr.course_resource_id, cr.`order`,
                   cr.use_primary_link_visibility, cr.primary_link_start_visibility,
                   cr.primary_link_end_visibility, rl.link_id, rl.url AS link_url,
                   rl.title AS link_title, rl.description AS link_description,
                   rl.use_proxy AS link_use_proxy, rl.`order` AS link_order,
                   rl.start_visibility AS link_start_visibility, rl.end_visibility AS link_end_visibility,
                   rl.use_link_visibility
            FROM course_resources cr
            JOIN resources r ON cr.resource_id = r.resource_id
            LEFT JOIN folders f ON " . CourseFolderOrder::ELECTRONIC_FOLDER_ID . " = f.folder_id
            LEFT JOIN resource_links rl ON r.resource_id = rl.resource_id
            WHERE cr.offering_id = :offering_id
            ORDER BY cr.`order` ASC, rl.`order` ASC
        ";
        $rows = Yii::$app->db->createCommand($electronicSql, [':offering_id' => $offering->offering_id])->queryAll();
        $electronic = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            if (!isset($electronic[$id])) {
                $electronic[$id] = [
                    'resource_type' => $row['resource_type'], 'id' => $row['id'], 'title' => $row['title'],
                    'item_url' => $row['item_url'], 'description' => $row['description'],
                    'external_note' => $row['external_note'], 'internal_note' => $row['internal_note'],
                    'assigned_pages' => $row['assigned_pages'], 'start_visibility' => $row['start_visibility'],
                    'end_visibility' => $row['end_visibility'], 'use_resource_visibility' => $row['use_resource_visibility'],
                    'use_proxy' => $row['use_proxy'], 'folder_id' => $row['folder_id'],
                    'folder_name' => $row['folder_name'], 'course_resource_id' => $row['course_resource_id'],
                    'order' => $row['order'], 'use_primary_link_visibility' => $row['use_primary_link_visibility'],
                    'primary_link_start_visibility' => $row['primary_link_start_visibility'],
                    'primary_link_end_visibility' => $row['primary_link_end_visibility'], 'links' => [],
                ];
            }
            if ($row['link_id'] !== null) {
                $electronic[$id]['links'][] = [
                    'link_id' => $row['link_id'], 'url' => $row['link_url'], 'title' => $row['link_title'],
                    'description' => $row['link_description'], 'use_proxy' => (bool)$row['link_use_proxy'],
                    'order' => $row['link_order'], 'start_visibility' => $row['link_start_visibility'],
                    'end_visibility' => $row['link_end_visibility'], 'use_link_visibility' => (bool)$row['use_link_visibility'],
                ];
            }
        }

        $physicalSql = "
            SELECT pr.*, f.folder_id AS folder_id, f.name AS folder_name
            FROM physical_resource_references pr
            LEFT JOIN folders f ON " . CourseFolderOrder::PHYSICAL_FOLDER_ID . " = f.folder_id
            WHERE pr.offering_id = :offering_id
        ";
        $references = Yii::$app->db->createCommand($physicalSql, [':offering_id' => $offering->offering_id])->queryAll();
        $physical = [];
        foreach ($references as $reference) {
            $folderName = $reference['folder_name'];
            $reference = PublicResourceFields::serializePhysical($reference);
            $physical[] = [
                'resource_type' => $reference['resource_type'], 'id' => $reference['external_resource_id'],
                'title' => $reference['display_name'], 'item_url' => null, 'description' => null,
                'external_note' => $reference['external_note'], 'internal_note' => null,
                'assigned_pages' => $reference['assigned_pages'],
                'start_visibility' => $reference['start_visibility'], 'end_visibility' => $reference['end_visibility'],
                'use_resource_visibility' => $reference['use_resource_visibility'], 'use_proxy' => 0,
                'folder_id' => $reference['folder_id'], 'folder_name' => $folderName,
                'course_resource_id' => $reference['reference_id'], 'order' => $reference['order'],
                'links' => [], 'use_primary_link_visibility' => null,
                'primary_link_start_visibility' => null, 'primary_link_end_visibility' => null,
            ];
        }

        $merged = PublicResourceFields::serializeMany(
            array_merge(array_values($electronic), $physical),
            $identity,
            true
        );
        usort($merged, function ($a, $b) {
            if ($a['resource_type'] === 'electronic' && $a['order'] == 999
                && $b['resource_type'] === 'electronic' && $b['order'] == 999) {
                return $a['course_resource_id'] - $b['course_resource_id'];
            }
            if ($a['resource_type'] === 'electronic' && $a['order'] == 999) {
                return 999 - $b['order'];
            }
            if ($b['resource_type'] === 'electronic' && $b['order'] == 999) {
                return $a['order'] - 999;
            }
            if ($a['order'] != $b['order']) {
                return $a['order'] - $b['order'];
            }
            return strcmp($a['title'], $b['title']);
        });

        return [
            'resources' => $merged,
            'count' => count($merged),
            'folders' => (new CourseFolderOrder())->foldersForOffering($offering->offering_id, $merged),
        ];
    }
}
