<?php

namespace tests\unit\services;

use app\services\PublicResourceFields;

class PublicResourceFieldsTest extends \Codeception\Test\Unit
{
    public function testPublicSerializationKeepsPublicResourceAndNestedFieldsOnly()
    {
        $resource = [
            'resource_id' => 52,
            'name' => 'Synthetic resource',
            'internal_note' => 'secret',
            'external_note' => 'public',
            'assigned_pages' => '6-10',
            'start_visibility' => '2026-01-01',
            'order' => 7,
            'future_staff_flag' => true,
            'metadata' => [['metadata_id' => 3, 'field_name' => 'term', 'field_value' => 'Fall']],
            'links' => [['link_id' => 4, 'url' => 'https://example.test/resource', 'created_at' => '2026-01-01']],
        ];

        $result = PublicResourceFields::serialize($resource, null);

        $this->assertSame([
            'resource_id' => 52,
            'name' => 'Synthetic resource',
            'external_note' => 'public',
            'start_visibility' => '2026-01-01',
            'order' => 7,
            'metadata' => [['metadata_id' => 3, 'field_name' => 'term', 'field_value' => 'Fall']],
            'links' => [['link_id' => 4, 'url' => 'https://example.test/resource', 'created_at' => '2026-01-01']],
        ], $result);
        $offeringResult = PublicResourceFields::serialize($resource, null, true);
        $this->assertSame('6-10', $offeringResult['assigned_pages']);
    }

    public function testStaffSerializationAddsInternalNoteWithoutChangingPublicFields()
    {
        $resource = [
            'resource_id' => 52,
            'name' => 'Synthetic resource',
            'internal_note' => 'secret',
            'external_note' => 'public',
            'order' => 7,
        ];

        $result = PublicResourceFields::serialize($resource, (object) ['role' => 'staff']);

        $this->assertSame([
            'resource_id' => 52,
            'name' => 'Synthetic resource',
            'internal_note' => 'secret',
            'external_note' => 'public',
            'order' => 7,
        ], $result);
    }

    public function testFacultyAndUnknownRolesDoNotReceiveStaffFields()
    {
        $resource = ['name' => 'Synthetic resource', 'internal_note' => 'secret'];

        $this->assertSame(['name' => 'Synthetic resource'], PublicResourceFields::serialize($resource, (object) ['role' => 'faculty']));
        $this->assertSame(['name' => 'Synthetic resource'], PublicResourceFields::serialize($resource, (object) ['role' => 'unknown']));
    }

    public function testPhysicalPublishedFieldsUsePublicNamesAndOmitStoredPrivateNames()
    {
        $physical = PublicResourceFields::serializePhysical([
            'reference_id' => 14,
            'external_resource_id' => 'test-api115a-physical',
            'resource_type' => 'physical',
            'display_name' => 'Test physical reserve',
            'public_note' => 'Test published note',
            'assigned_pages' => '12-18',
            'use_visibility' => 1,
            'start_visibility' => '2026-01-02',
            'end_visibility' => '2026-02-03',
            'offering_id' => 27,
            'identity_status' => 'unverified',
            'folio_instance_id' => 'test-api115a-unverified-instance',
            'identity_provenance_json' => '{"private":true}',
        ]);

        $this->assertSame([
            'reference_id' => 14,
            'external_resource_id' => 'test-api115a-physical',
            'resource_type' => 'physical',
            'display_name' => 'Test physical reserve',
            'offering_id' => 27,
            'external_note' => 'Test published note',
            'assigned_pages' => '12-18',
            'use_resource_visibility' => 1,
            'start_visibility' => '2026-01-02',
            'end_visibility' => '2026-02-03',
        ], $physical);
        $this->assertArrayNotHasKey('folio_instance_id', $physical);
    }

    public function testResourceModelFieldDefinitionsUseTheSameRoleAllowlist()
    {
        $fields = [
            'resource_id' => 'resource_id',
            'internal_note' => 'internal_note',
            'assigned_pages' => 'assigned_pages',
            'name' => 'name',
            'future_field' => 'future_field',
        ];

        $this->assertSame(
            ['resource_id' => 'resource_id', 'name' => 'name'],
            PublicResourceFields::filterFieldDefinitions($fields, null)
        );
        $this->assertSame(
            ['resource_id' => 'resource_id', 'internal_note' => 'internal_note', 'name' => 'name'],
            PublicResourceFields::filterFieldDefinitions($fields, (object) ['role' => 'admin'])
        );
    }
}
