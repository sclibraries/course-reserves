<?php

use PHPUnit\Framework\Assert;

require_once __DIR__ . '/Api115APublicFieldsTestBase.php';

class Api115APublicFieldsCest extends Api115APublicFieldsTestBase
{
    public function singleOfferingRoutesExposeOnlyPublishedFieldsForEachCaller(FunctionalTester $I)
    {
        $beta = $this->resourceIds[0];
        $alphaPhysical = $this->physicalReferenceIds[1];
        $alphaExternalId = 'test-api115a-alpha-' . $this->suffix;
        $routes = [
            ['/course/' . $this->offeringIds['target'] . '/resources', 'resource_id', $beta, 'electronic'],
            ['/course/get-resources?courseListingId=' . $this->listingIds['target'], 'resource_id', $beta, 'electronic'],
            ['/course/get-merged-resources?courseListingId=' . $this->listingIds['target'], 'id', $beta, 'electronic'],
            ['/course/get-merged-resources?courseListingId=' . $this->listingIds['target'], 'id', $alphaExternalId, 'physical'],
            ['/physical-resource/get-references?offering_id=' . $this->offeringIds['target'], 'reference_id', $alphaPhysical, 'physical'],
        ];
        $callers = [
            ['anonymous', null], ['faculty', $this->facultyToken], ['invalid', $this->invalidToken],
            ['expired', $this->expiredToken], ['staff', $this->staffToken],
        ];

        foreach ($routes as $route) {
            foreach ($callers as $caller) {
                list($status, $response) = $this->request($I, $route[0], $caller[1]);
                Assert::assertSame(200, $status, $route[0] . ' must stay public for ' . $caller[0] . '.');
                $field = $this->findBy($response, $route[1], $route[2]);
                Assert::assertNotNull($field, $route[0] . ' must return the expected synthetic item.');
                Assert::assertFalse($this->containsKey($response, 'public_note'));

                if ($route[3] === 'electronic') {
                    $this->assertElectronicFields($field);
                    if ($route[0] === '/course/get-resources?courseListingId=' . $this->listingIds['target']) {
                        Assert::assertArrayNotHasKey('use_resource_visibility', $field);
                        $expectedKeys = [
                            'resource_id', 'name', 'item_url', 'description', 'external_note', 'assigned_pages',
                            'start_visibility', 'end_visibility', 'use_proxy', 'folder_id', 'folder_name',
                            'material_type_name', 'course_resource_id', 'order', 'metadata', 'links',
                        ];
                        if ($caller[0] === 'staff') {
                            $expectedKeys[] = 'internal_note';
                        }
                        $actualKeys = array_keys($field);
                        sort($actualKeys);
                        sort($expectedKeys);
                        Assert::assertSame($expectedKeys, $actualKeys);
                    } else {
                        Assert::assertSame('1', (string)$field['use_resource_visibility']);
                    }
                    if ($caller[0] === 'staff') {
                        Assert::assertSame($this->staffNote, $field['internal_note']);
                    } else {
                        Assert::assertArrayNotHasKey('internal_note', $field);
                    }
                } else {
                    $this->assertPhysicalFields(
                        $field,
                        (string)$route[2] === (string)$alphaPhysical || $route[2] === $alphaExternalId
                    );
                    Assert::assertTrue(
                        !array_key_exists('internal_note', $field) || $field['internal_note'] === null
                    );
                }
            }
        }
    }

    public function courseReadRoutesKeepTheirExistingOrderRules(FunctionalTester $I)
    {
        $this->db->createCommand()->update('course_resources', [
            'start_visibility' => null,
            'end_visibility' => null,
        ], ['offering_id' => $this->offeringIds['target'], 'resource_id' => $this->resourceIds[0]])->execute();

        $courseResources = $this->get($I, '/course/' . $this->offeringIds['target'] . '/resources')['resources'];
        $cleared = $this->findBy($courseResources, 'resource_id', $this->resourceIds[0]);
        Assert::assertNull($cleared['start_visibility']);
        Assert::assertNull($cleared['end_visibility']);

        $resources = $this->get($I, '/course/get-resources?courseListingId=' . $this->listingIds['target'])['resources'];
        $cleared = $this->findBy($resources, 'resource_id', $this->resourceIds[0]);
        Assert::assertNull($cleared['start_visibility']);
        Assert::assertNull($cleared['end_visibility']);
        Assert::assertArrayNotHasKey('use_resource_visibility', $cleared);

        Assert::assertSame([
            $this->resourceIds[0], $this->resourceIds[1], $this->resourceIds[5],
            $this->resourceIds[2], $this->resourceIds[4], $this->resourceIds[3],
        ], array_map('intval', array_column($courseResources, 'resource_id')));

        $resources = $this->get($I, '/course/get-resources?courseListingId=' . $this->listingIds['target'])['resources'];
        Assert::assertSame((string)$this->resourceIds[2], (string)$resources[0]['resource_id']);
        $equalOrderIds = array_map('intval', array_column(array_slice($resources, 1, 2), 'resource_id'));
        sort($equalOrderIds);
        $expectedEqualOrderIds = [$this->resourceIds[0], $this->resourceIds[1]];
        sort($expectedEqualOrderIds);
        Assert::assertSame($expectedEqualOrderIds, $equalOrderIds);
        $nineNinetyNineIds = array_map('intval', array_column(array_slice($resources, 3, 2), 'resource_id'));
        sort($nineNinetyNineIds);
        $expectedNineNinetyNineIds = [$this->resourceIds[3], $this->resourceIds[4]];
        sort($expectedNineNinetyNineIds);
        Assert::assertSame($expectedNineNinetyNineIds, $nineNinetyNineIds);
        Assert::assertSame(1000, (int)$resources[5]['order']);

        $merged = $this->get($I, '/course/get-merged-resources?courseListingId=' . $this->listingIds['target'])['resources'];
        Assert::assertSame([
            ['electronic', (string)$this->resourceIds[2], null],
            ['electronic', (string)$this->resourceIds[1], 5],
            ['electronic', (string)$this->resourceIds[0], 5],
        ], array_map(function ($row) {
            return [$row['resource_type'], (string)$row['id'], $row['order'] === null ? null : (int)$row['order']];
        }, array_slice($merged, 0, 3)));
        $nineNinetyNine = array_slice($merged, 3, 4);
        Assert::assertSame([999, 999, 999, 999], array_map('intval', array_column($nineNinetyNine, 'order')));
        $nineNinetyNineElectronic = array_values(array_filter($nineNinetyNine, function ($row) {
            return $row['resource_type'] === 'electronic';
        }));
        Assert::assertSame([
            (string)$this->resourceIds[4], (string)$this->resourceIds[3],
        ], array_map('strval', array_column($nineNinetyNineElectronic, 'id')));
        $nineNinetyNineKinds = array_column($nineNinetyNine, 'resource_type');
        sort($nineNinetyNineKinds);
        Assert::assertSame(['electronic', 'electronic', 'physical', 'physical'], $nineNinetyNineKinds);
        Assert::assertSame((string)$this->resourceIds[5], (string)$merged[7]['id']);
        Assert::assertSame(1000, (int)$merged[7]['order']);

        $physicalOnly = $this->get(
            $I,
            '/course/get-merged-resources?courseListingId=' . $this->listingIds['physical-only']
        )['resources'];
        Assert::assertSame([
            'test-api115a Alpha physical ' . $this->suffix,
            'test-api115a Zulu physical ' . $this->suffix,
        ], array_column($physicalOnly, 'title'));
    }

    public function courseReadsUseGlobalFolderFallbackAndTreatDanglingPointersAsUnfiled(FunctionalTester $I)
    {
        $routes = [
            '/course/' . $this->offeringIds['target'] . '/resources',
            '/course/get-resources?courseListingId=' . $this->listingIds['target'],
            '/course/get-merged-resources?courseListingId=' . $this->listingIds['target'],
        ];
        foreach ($routes as $path) {
            $response = $this->get($I, $path);
            $fallback = $this->findBy($response, 'id', $this->resourceIds[1]);
            if ($fallback === null) {
                $fallback = $this->findBy($response, 'resource_id', $this->resourceIds[1]);
            }
            Assert::assertSame((string)$this->folderIds['global'], (string)$fallback['folder_id']);
            Assert::assertSame('test-api115a global folder ' . $this->suffix, $fallback['folder_name']);
            $dangling = $this->findBy($response, 'id', $this->resourceIds[2]);
            if ($dangling === null) {
                $dangling = $this->findBy($response, 'resource_id', $this->resourceIds[2]);
            }
            Assert::assertNull($dangling['folder_id']);
            Assert::assertNull($dangling['folder_name']);
        }
    }

    private function assertElectronicFields(array $resource)
    {
        Assert::assertSame('test-api115a assigned pages ' . $this->suffix, $resource['assigned_pages']);
        Assert::assertSame((string)$this->folderIds['association'], (string)$resource['folder_id']);
        Assert::assertSame('test-api115a association folder ' . $this->suffix, $resource['folder_name']);
        Assert::assertSame('2027-03-04', $resource['start_visibility']);
        Assert::assertSame('2027-04-05', $resource['end_visibility']);
        Assert::assertSame(5, (int)$resource['order']);
    }

    private function assertPhysicalFields(array $resource, $isAlpha)
    {
        $suffix = $isAlpha ? 'Alpha' : 'Zulu';
        Assert::assertSame('test-api115a ' . $suffix . ' public note', $resource['external_note']);
        Assert::assertSame('test-api115a physical pages ' . $this->suffix, $resource['assigned_pages']);
        Assert::assertSame('2027-05-06', $resource['start_visibility']);
        Assert::assertSame('2027-06-07', $resource['end_visibility']);
        Assert::assertSame('1', (string)$resource['use_resource_visibility']);
        Assert::assertArrayNotHasKey('public_note', $resource);
    }

}
