<?php

use PHPUnit\Framework\Assert;

require_once __DIR__ . '/../_support/Api115APublicFieldsFixture.php';

class Api115APublicFieldsCest extends Api115APublicFieldsFixture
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
            ['/offering-link/get-linked-resources?courseListingId=' . $this->listingIds['source'], 'resource_id', $beta, 'electronic'],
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
        $resources = $this->get($I, '/course/' . $this->offeringIds['target'] . '/resources')['resources'];
        Assert::assertSame([
            $this->resourceIds[0], $this->resourceIds[1], $this->resourceIds[5],
            $this->resourceIds[2], $this->resourceIds[3], $this->resourceIds[4],
        ], array_map('intval', array_column($resources, 'resource_id')));

        $resources = $this->get($I, '/course/get-resources?courseListingId=' . $this->listingIds['target'])['resources'];
        Assert::assertSame((string)$this->resourceIds[2], (string)$resources[0]['resource_id']);
        $equalOrderIds = array_map('intval', array_column(array_slice($resources, 1, 2), 'resource_id'));
        sort($equalOrderIds);
        $expectedEqualOrderIds = [$this->resourceIds[0], $this->resourceIds[1]];
        sort($expectedEqualOrderIds);
        Assert::assertSame($expectedEqualOrderIds, $equalOrderIds);
        Assert::assertSame(999, (int)$resources[3]['order']);
        Assert::assertSame(999, (int)$resources[4]['order']);
        Assert::assertSame(1000, (int)$resources[5]['order']);

        $merged = $this->get($I, '/course/get-merged-resources?courseListingId=' . $this->listingIds['target'])['resources'];
        $electronic = array_values(array_filter($merged, function ($row) {
            return $row['resource_type'] === 'electronic';
        }));
        Assert::assertSame((string)$this->resourceIds[2], (string)$electronic[0]['id']);
        Assert::assertSame(['test-api115a Alpha resource ' . $this->suffix, 'test-api115a Beta resource ' . $this->suffix], [
            $electronic[1]['title'], $electronic[2]['title'],
        ]);
        Assert::assertSame([
            (string)$this->resourceIds[3], (string)$this->resourceIds[4],
        ], array_map('strval', array_column(array_values(array_filter($electronic, function ($row) {
            return $row['order'] == 999;
        })), 'id')));
        $physicalTitles = array_column(array_values(array_filter($merged, function ($row) {
            return $row['resource_type'] === 'physical' && (int)$row['order'] === 999;
        })), 'title');
        Assert::assertSame([
            'test-api115a Alpha physical ' . $this->suffix,
            'test-api115a Zulu physical ' . $this->suffix,
        ], $physicalTitles);
        Assert::assertSame(1000, (int)$electronic[5]['order']);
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
        Assert::assertSame('1', (string)$resource['use_resource_visibility']);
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
