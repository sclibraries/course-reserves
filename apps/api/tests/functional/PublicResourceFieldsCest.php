<?php

/**
 * Public resource endpoints expose staff notes only to valid staff tokens.
 * All rows are synthetic and removed after the test.
 *
 * PHP 7.2 compatible.
 */
class PublicResourceFieldsCest extends BaseFunctionalCest
{
    private $db;
    private $courseId;
    private $offeringId;
    private $resourceId;
    private $otherResourceId;
    private $folderIds = [];
    private $courseListingId;
    private $resourceName;
    private $staffNote = 'API-057 synthetic staff-only note';
    private $facultyToken;
    private $staffToken;
    private $invalidToken = 'garbage.jwt.token';
    private $expiredToken;

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->db = \Yii::$app->db;
        $suffix = bin2hex(random_bytes(6));
        $this->courseListingId = 'api057-listing-' . $suffix;
        $this->resourceName = 'API-057 synthetic resource ' . $suffix;

        $this->db->createCommand()->insert('courses', [
            'permanent_course_uuid' => $this->syntheticUuid(),
            'course_name' => 'API-057 synthetic course ' . $suffix,
            'course_number' => 'TEST-API057-' . $suffix,
        ])->execute();
        $this->courseId = (int)$this->db->getLastInsertID();

        $this->db->createCommand()->insert('course_offerings', [
            'offering_uuid' => $this->syntheticUuid(),
            'course_id' => $this->courseId,
            'folio_course_id' => $this->courseListingId,
            'term_id' => 'api057-term-' . $suffix,
            'term_name' => 'API-057 synthetic term',
            'section_name' => '01',
        ])->execute();
        $this->offeringId = (int)$this->db->getLastInsertID();

        foreach ([
            'Zulu' => 1,
            'Alpha' => 2,
            'Empty' => 0,
        ] as $name => $position) {
            $this->db->createCommand()->insert('folders', [
                'name' => 'test-api057-' . $name . '-' . $suffix,
            ])->execute();
            $folderId = (int)$this->db->getLastInsertID();
            $this->folderIds[$name] = $folderId;
            $this->db->createCommand()->insert('course_folder_order', [
                'offering_id' => $this->offeringId,
                'folder_id' => $folderId,
                'position' => $position,
            ])->execute();
        }

        $this->db->createCommand()->insert('resources', [
            'name' => $this->resourceName,
            'item_url' => 'https://example.test/api057-resource',
            'description' => 'API-057 public description',
            'external_note' => 'API-057 public note',
            'assigned_pages' => 'API-057 pages 4-8',
            'internal_note' => $this->staffNote,
            'folder_id' => $this->folderIds['Zulu'],
        ])->execute();
        $this->resourceId = (int)$this->db->getLastInsertID();

        $this->db->createCommand()->insert('course_resources', [
            'offering_id' => $this->offeringId,
            'resource_id' => $this->resourceId,
            'order' => 7,
        ])->execute();
        $this->db->createCommand()->insert('resources', [
            'name' => 'test-api057 ordered folder resource ' . $suffix,
            'item_url' => 'https://example.test/api057-folder-resource',
            'folder_id' => $this->folderIds['Alpha'],
        ])->execute();
        $this->otherResourceId = (int)$this->db->getLastInsertID();
        $this->db->createCommand()->insert('course_resources', [
            'offering_id' => $this->offeringId,
            'resource_id' => $this->otherResourceId,
            'order' => 3,
            'folder_id' => $this->folderIds['Alpha'],
        ])->execute();
        $this->db->createCommand()->insert('resource_metadata', [
            'resource_id' => $this->resourceId,
            'field_name' => 'api057_fixture',
            'field_value' => 'preserved',
        ])->execute();
        $this->db->createCommand()->insert('resource_links', [
            'resource_id' => $this->resourceId,
            'url' => 'https://example.test/api057-secondary',
            'title' => 'API-057 synthetic secondary link',
            'order' => 3,
        ])->execute();
        $this->db->createCommand()->insert('physical_resource_references', [
            'external_resource_id' => 'api057-physical-' . $suffix,
            'resource_type' => 'physical',
            'display_name' => 'API-057 synthetic physical reserve',
            'public_note' => 'API-057 physical public note',
            'assigned_pages' => 'API-057 physical pages 9-12',
            'start_visibility' => '2026-02-01',
            'end_visibility' => '2026-03-01',
            'use_visibility' => 1,
            'offering_id' => $this->offeringId,
            'order' => 8,
            'folder_id' => $this->folderIds['Zulu'],
        ])->execute();

        $issuedAt = time();
        $this->facultyToken = $this->syntheticToken('faculty', $issuedAt, $issuedAt + 3600, 'test-api057-', 999000057);
        $this->staffToken = $this->syntheticToken('staff', $issuedAt, $issuedAt + 3600, 'test-api057-', 999000057);
        $this->expiredToken = $this->syntheticToken('staff', $issuedAt - 3600, $issuedAt - 1, 'test-api057-', 999000057);
    }

    public function _after(FunctionalTester $I)
    {
        $resourceIds = array_values(array_filter([$this->resourceId, $this->otherResourceId]));
        if ($resourceIds) {
            $this->db->createCommand()->delete('resources', ['resource_id' => $resourceIds])->execute();
        }
        if ($this->courseId) {
            $this->db->createCommand()->delete('courses', ['course_id' => $this->courseId])->execute();
        }
        if ($this->folderIds) {
            $this->db->createCommand()->delete('folders', ['folder_id' => array_values($this->folderIds)])->execute();
        }
    }

    public function internalNoteIsVisibleOnlyToValidStaffOnEveryPublicResourceRoute(FunctionalTester $I)
    {
        $routes = [
            ['course/resources', ['offeringId' => $this->offeringId]],
            ['course/get-resources', ['courseListingId' => $this->courseListingId]],
            ['course/get-merged-resources', ['courseListingId' => $this->courseListingId]],
            ['physical-resource/get-references', ['offering_id' => $this->offeringId], 'public-only'],
            ['course/search-resources', ['search' => $this->resourceName], 'global-no-pages'],
            ['resource/index', [], 'global-no-pages'],
            ['resource/view', ['id' => $this->resourceId], 'global-no-pages'],
            ['resource/search', ['name' => $this->resourceName]],
        ];

        foreach ($routes as $route) {
            $I->deleteHeader('Authorization');
            $anonymous = $this->request($I, $route);
            if (in_array($route[0], [
                'course/resources', 'course/get-resources', 'course/get-merged-resources',
            ], true)) {
                \PHPUnit\Framework\Assert::assertSame([
                    [
                        'folder_id' => $this->folderIds['Zulu'],
                        'name' => 'test-api057-Zulu-' . substr($this->courseListingId, strlen('api057-listing-')),
                        'position' => 1,
                    ],
                    [
                        'folder_id' => $this->folderIds['Alpha'],
                        'name' => 'test-api057-Alpha-' . substr($this->courseListingId, strlen('api057-listing-')),
                        'position' => 2,
                    ],
                ], $anonymous['folders'], $route[0] . ' must list only live folders in faculty order.');
            }
            \PHPUnit\Framework\Assert::assertFalse(
                $this->hasPrivateNoteKey($anonymous),
                $route[0] . ' must omit private submission notes for anonymous callers.'
            );
            if (isset($route[2]) && $route[2] === 'global-no-pages') {
                \PHPUnit\Framework\Assert::assertFalse(
                    $this->hasAssignedPages($anonymous),
                    $route[0] . ' must keep assigned_pages off global resource routes.'
                );
            }

            $faculty = $this->request($I, $route, $this->facultyToken);
            \PHPUnit\Framework\Assert::assertFalse(
                $this->hasPrivateNoteKey($faculty),
                $route[0] . ' must omit private submission notes for faculty callers.'
            );

            $staff = $this->request($I, $route, $this->staffToken);
            if (isset($route[2]) && $route[2] === 'public-only') {
                \PHPUnit\Framework\Assert::assertFalse(
                    $this->hasPrivateNoteKey($staff),
                    $route[0] . ' must keep the public physical list for valid staff callers.'
                );
                \PHPUnit\Framework\Assert::assertSame(
                    $anonymous[0],
                    $staff[0],
                    'Staff and anonymous callers must receive the identical public physical reference.'
                );
            } else {
                \PHPUnit\Framework\Assert::assertTrue(
                    $this->hasInternalNoteValue($staff, $this->staffNote),
                    $route[0] . ' must preserve internal_note for valid staff callers.'
                );
            }

            $invalid = $this->request($I, $route, $this->invalidToken);
            \PHPUnit\Framework\Assert::assertFalse(
                $this->hasPrivateNoteKey($invalid),
                $route[0] . ' must treat an invalid token as anonymous and omit private submission notes.'
            );

            $expired = $this->request($I, $route, $this->expiredToken);
            \PHPUnit\Framework\Assert::assertFalse(
                $this->hasPrivateNoteKey($expired),
                $route[0] . ' must treat an expired token as anonymous and omit private submission notes.'
            );
        }
    }

    private function request(FunctionalTester $I, array $route, $token = null)
    {
        // Codeception reuses the Yii application between requests; start each as a fresh HTTP request.
        \Yii::$app->user->logout(false);
        if ($token !== null) {
            $I->haveHttpHeader('Authorization', 'Bearer ' . $token);
        } else {
            $I->deleteHeader('Authorization');
        }

        $I->amOnRoute($route[0], $route[1]);
        $I->seeResponseCodeIs(200);

        return $I->grabJsonResponse();
    }

    private function hasPrivateNoteKey($value)
    {
        if (!is_array($value)) {
            return false;
        }
        foreach (['internal_note', 'faculty_notes', 'staff_notes', 'public_note'] as $field) {
            if (array_key_exists($field, $value)) {
                return true;
            }
        }
        foreach ($value as $child) {
            if ($this->hasPrivateNoteKey($child)) {
                return true;
            }
        }
        return false;
    }

    private function hasInternalNoteValue($value, $expected)
    {
        if (!is_array($value)) {
            return false;
        }
        if (isset($value['internal_note']) && $value['internal_note'] === $expected) {
            return true;
        }
        foreach ($value as $child) {
            if ($this->hasInternalNoteValue($child, $expected)) {
                return true;
            }
        }

        return false;
    }

    private function hasAssignedPages($value)
    {
        if (!is_array($value)) {
            return false;
        }
        if (array_key_exists('assigned_pages', $value)) {
            return true;
        }
        foreach ($value as $child) {
            if ($this->hasAssignedPages($child)) {
                return true;
            }
        }
        return false;
    }
}
