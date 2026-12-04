<?php

use PHPUnit\Framework\Assert;

require_once __DIR__ . '/BaseFunctionalCest.php';

class Api115APublicFieldsTestBase extends BaseFunctionalCest
{
    protected $db;
    protected $courseIds = [];
    protected $offeringIds = [];
    protected $listingIds = [];
    protected $resourceIds = [];
    protected $physicalIds = [];
    protected $physicalReferenceIds = [];
    protected $folderIds = [];
    protected $materialTypeId;
    protected $suffix;
    protected $originalUrlManager;
    protected $staffToken;
    protected $facultyToken;
    protected $invalidToken = 'garbage.jwt.token';
    protected $expiredToken;
    protected $staffNote = 'test-api115a internal note';

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->courseIds = $this->offeringIds = $this->listingIds = [];
        $this->resourceIds = $this->physicalIds = $this->physicalReferenceIds = $this->folderIds = [];
        $this->materialTypeId = null;
        $this->originalUrlManager = $this->useProductionRouter();
        $this->db = \Yii::$app->db;
        $this->suffix = bin2hex(random_bytes(5));
        $this->createCourseOffering('source');
        $this->createCourseOffering('target');
        $this->createCourseOffering('physical-only');
        $this->db->createCommand()->insert('offering_links', [
            'offering_id' => $this->offeringIds['source'],
            'linked_offering_id' => $this->offeringIds['target'],
        ])->execute();

        $this->createFolder('global');
        $this->createFolder('association');
        $this->db->createCommand()->insert('material_types', ['name' => 'test-api115a type ' . $this->suffix])->execute();
        $this->materialTypeId = (int)$this->db->getLastInsertID();
        $this->createResource('Beta resource', 5, true);
        $this->createResource('Alpha resource', 5, false);
        $this->createResource('Null resource', null, false, 999999999);
        $this->createResource('999 Alpha resource', 999, false, null, true);
        $this->createResource('999 Zulu resource', 999, false, null, true);
        $this->createResource('1000 resource', 1000, false);
        $this->createAssociation($this->resourceIds[4], 999, false);
        $this->createAssociation($this->resourceIds[3], 999, false);
        $this->createPhysical('Zulu physical', 'test-api115a-zulu-' . $this->suffix, 'test-api115a Zulu public note');
        $this->createPhysical('Alpha physical', 'test-api115a-alpha-' . $this->suffix, 'test-api115a Alpha public note');
        $this->createPhysical(
            'Zulu physical', 'test-api115a-zulu-only-' . $this->suffix,
            'test-api115a Zulu public note', $this->offeringIds['physical-only']
        );
        $this->createPhysical(
            'Alpha physical', 'test-api115a-alpha-only-' . $this->suffix,
            'test-api115a Alpha public note', $this->offeringIds['physical-only']
        );

        $issuedAt = time();
        $this->staffToken = $this->syntheticToken('staff', $issuedAt, $issuedAt + 3600, 'test-api115a-', 999000115);
        $this->facultyToken = $this->syntheticToken('faculty', $issuedAt, $issuedAt + 3600, 'test-api115a-', 999000115);
        $this->expiredToken = $this->syntheticToken('staff', $issuedAt - 3600, $issuedAt - 1, 'test-api115a-', 999000115);
    }

    public function _after(FunctionalTester $I)
    {
        $this->cleanup();
        $this->restoreProductionRouter($this->originalUrlManager);
        $this->originalUrlManager = null;
    }
    protected function createCourseOffering($label)
    {
        $this->db->createCommand()->insert('courses', [
            'permanent_course_uuid' => $this->syntheticUuid(),
            'course_name' => 'test-api115a ' . $label . ' course ' . $this->suffix,
            'course_number' => 'test-api115a-' . $label . '-' . $this->suffix,
        ])->execute();
        $this->courseIds[$label] = (int)$this->db->getLastInsertID();
        $this->listingIds[$label] = 'test-api115a-' . $label . '-' . $this->suffix;
        $this->db->createCommand()->insert('course_offerings', [
            'offering_uuid' => $this->syntheticUuid(), 'course_id' => $this->courseIds[$label],
            'folio_course_id' => $this->listingIds[$label], 'term_id' => 'test-api115a-term-' . $this->suffix,
            'term_name' => 'test-api115a term', 'section_name' => '01',
        ])->execute();
        $this->offeringIds[$label] = (int)$this->db->getLastInsertID();
    }

    protected function createFolder($label)
    {
        $this->db->createCommand()->insert('folders', [
            'name' => 'test-api115a ' . $label . ' folder ' . $this->suffix,
        ])->execute();
        $this->folderIds[$label] = (int)$this->db->getLastInsertID();
    }

    protected function createResource($label, $order, $withOverrides, $associationFolderId = null, $deferAssociation = false)
    {
        $this->db->createCommand()->insert('resources', [
            'name' => 'test-api115a ' . $label . ' ' . $this->suffix,
            'item_url' => 'https://example.test/test-api115a-' . strtolower(str_replace(' ', '-', $label)),
            'description' => 'test-api115a description', 'external_note' => 'test-api115a public note',
            'internal_note' => $this->staffNote, 'assigned_pages' => 'test-api115a assigned pages ' . $this->suffix,
            'folder_id' => $this->folderIds['global'], 'start_visibility' => '2026-01-02',
            'end_visibility' => '2026-02-03', 'material_type_id' => $this->materialTypeId,
        ])->execute();
        $resourceId = (int)$this->db->getLastInsertID();
        $this->resourceIds[] = $resourceId;
        if (!$deferAssociation) {
            $this->createAssociation($resourceId, $order, $withOverrides, $associationFolderId);
        }
        return $resourceId;
    }

    protected function createAssociation($resourceId, $order, $withOverrides, $associationFolderId = null)
    {
        $association = ['offering_id' => $this->offeringIds['target'], 'resource_id' => $resourceId, 'order' => $order];
        if ($withOverrides) {
            $association = array_merge($association, [
                'folder_id' => $this->folderIds['association'], 'start_visibility' => '2027-03-04',
                'end_visibility' => '2027-04-05', 'use_resource_visibility' => 1,
            ]);
        } elseif ($associationFolderId !== null) {
            $association['folder_id'] = $associationFolderId;
        }
        $this->db->createCommand()->insert('course_resources', $association)->execute();
    }

    protected function createPhysical($label, $externalId, $note, $offeringId = null)
    {
        $this->db->createCommand()->insert('physical_resource_references', [
            'external_resource_id' => $externalId, 'resource_type' => 'physical',
            'display_name' => 'test-api115a ' . $label . ' ' . $this->suffix,
            'public_note' => $note, 'assigned_pages' => 'test-api115a physical pages ' . $this->suffix,
            'start_visibility' => '2027-05-06', 'end_visibility' => '2027-06-07',
            'use_visibility' => 1,
            'offering_id' => $offeringId === null ? $this->offeringIds['target'] : $offeringId,
            'order' => 999,
        ])->execute();
        $this->physicalReferenceIds[] = (int)$this->db->getLastInsertID();
        $this->physicalIds[] = $externalId;
    }

    protected function get(FunctionalTester $I, $path)
    {
        list($status, $response) = $this->request($I, $path, null);
        Assert::assertSame(200, $status, $path . ' should return HTTP 200.');
        return $response;
    }

    protected function request(FunctionalTester $I, $path, $token)
    {
        \Yii::$app->user->logout(false);
        return [$I->sendApiRequest('GET', $path, $token), $I->grabJsonResponse()];
    }

    protected function findBy($value, $key, $id)
    {
        if (!is_array($value)) {
            return null;
        }
        if (isset($value[$key]) && (string)$value[$key] === (string)$id) {
            return $value;
        }
        foreach ($value as $child) {
            $found = $this->findBy($child, $key, $id);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    protected function containsKey($value, $key)
    {
        if (!is_array($value)) {
            return false;
        }
        if (array_key_exists($key, $value)) {
            return true;
        }
        foreach ($value as $child) {
            if ($this->containsKey($child, $key)) {
                return true;
            }
        }
        return false;
    }

    protected function cleanup()
    {
        if (!$this->db) {
            return;
        }
        if ($this->offeringIds) {
            $ids = array_values($this->offeringIds);
            $this->db->createCommand()->delete('offering_links', ['or', ['offering_id' => $ids], ['linked_offering_id' => $ids]])->execute();
            $this->db->createCommand()->delete('physical_resource_references', ['offering_id' => $ids])->execute();
        }
        if ($this->resourceIds) {
            $this->db->createCommand()->delete('course_resources', ['resource_id' => $this->resourceIds])->execute();
            $this->db->createCommand()->delete('resources', ['resource_id' => $this->resourceIds])->execute();
        }
        if ($this->courseIds) {
            $this->db->createCommand()->delete('course_offerings', ['course_id' => array_values($this->courseIds)])->execute();
            $this->db->createCommand()->delete('courses', ['course_id' => array_values($this->courseIds)])->execute();
        }
        if ($this->folderIds) {
            $this->db->createCommand()->delete('folders', ['folder_id' => array_values($this->folderIds)])->execute();
        }
        if ($this->materialTypeId) {
            $this->db->createCommand()->delete('material_types', ['material_type_id' => $this->materialTypeId])->execute();
        }
    }

}
