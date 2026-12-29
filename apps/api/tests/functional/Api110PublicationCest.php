<?php

use PHPUnit\Framework\Assert;

require_once __DIR__ . '/Api110PublicationSupport.php';

class Api110PublicationCest extends Api109FunctionalCest
{
    protected $prefix = 'test-api110-';

    use Api110PublicationSupport;

    public function publishesOnlineEntryAndKeepsOnlyPendingEditsInClaimLists(FunctionalTester $I)
    {
        $onlineUrl = 'https://links.example.test/' . str_repeat('a', 610);
        $item = $this->createItem('online', 'ebook', 'new', [
            'title' => 'Synthetic API-110 online title',
            'url' => $onlineUrl,
            'description' => 'Synthetic online description',
            'authors' => ['Synthetic online author', ' ', 'Synthetic second author'],
            'publisher' => 'Synthetic Press',
            'publicationYear' => '2027',
            'isbn' => 'Synthetic ISBN',
            'issn' => 'Synthetic ISSN',
            'doi' => '10.0000/api110',
            'journalTitle' => 'Synthetic Journal',
            'volume' => '0',
            'issue' => '2',
            'edition' => 'Third',
            'pages' => '1-9',
            'displayStartDate' => '2027-01-10T05:00:00.000Z',
            'displayEndDate' => '2027-05-10',
            'useProxy' => 1,
            'usePrimaryLinkVisibility' => 1,
            'primaryLinkStartVisibility' => '2027-01-11',
            'primaryLinkEndVisibility' => '2027-05-11',
            'links' => [[
                'url' => 'https://links.example.test/api110/secondary',
                'title' => 'Synthetic secondary title',
                'description' => 'Synthetic secondary description',
                'order' => 7,
                'useProxy' => 1,
                'useLinkVisibility' => 1,
                'startVisibility' => '2027-02-01',
                'endVisibility' => '2027-04-01',
            ]],
        ]);
        $folderName = $this->prefix . 'folder';
        $this->linkRenamedFolder($item['submission_id'], $folderName);
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'folder_name' => $folderName, 'position_in_folder' => 0, 'display_order' => 8,
            'public_note' => 'Synthetic student note', 'assigned_pages' => '4-6',
        ], ['id' => $item['id']])->execute();
        $this->claimAndReady($I, $item);

        $this->publish($I, $item, 1);
        $I->seeResponseCodeIs(200);
        $publication = $this->response($I)['publication'];
        Assert::assertSame('published', $publication['state']);
        Assert::assertSame(['draft' => 1, 'published' => 1], $publication['revision']);
        Assert::assertFalse($publication['has_pending_edits']);

        $entry = \Yii::$app->db->createCommand(
            'SELECT cr.*, f.name AS folder_name, r.resource_id, r.name, r.item_url, r.description, '
            . 'r.external_note, r.assigned_pages, r.material_type_id, r.start_visibility, r.end_visibility, '
            . 'r.use_proxy, r.use_primary_link_visibility, r.primary_link_start_visibility, '
            . 'r.primary_link_end_visibility FROM course_resources cr '
            . 'JOIN resources r ON r.resource_id = cr.resource_id LEFT JOIN folders f ON f.folder_id = cr.folder_id '
            . 'WHERE cr.offering_id = :offering', [':offering' => $this->offeringId]
        )->queryOne();
        Assert::assertSame('Synthetic API-110 online title', $entry['name']);
        Assert::assertSame('https://libproxy.smith.edu/login?url=' . $onlineUrl, $entry['item_url']);
        Assert::assertSame(1, (int)$entry['use_proxy']);
        Assert::assertSame('Synthetic online description', $entry['description']);
        Assert::assertSame('Synthetic student note', $entry['external_note']);
        Assert::assertSame('4-6', $entry['assigned_pages']);
        Assert::assertSame($folderName, $entry['folder_name']);
        Assert::assertSame(0, (int)$entry['order']);
        Assert::assertSame(1, (int)$entry['use_resource_visibility']);
        Assert::assertSame('2027-01-10', $entry['start_visibility']);
        Assert::assertSame('2027-05-10', $entry['end_visibility']);
        Assert::assertSame(1, (int)$entry['use_primary_link_visibility']);
        Assert::assertSame('2027-01-11', $entry['primary_link_start_visibility']);
        Assert::assertSame('2027-05-11', $entry['primary_link_end_visibility']);
        Assert::assertSame(3, (int)\Yii::$app->db->createCommand(
            'SELECT position FROM course_folder_order WHERE offering_id = :offering AND folder_id = :folder',
            [':offering' => $this->offeringId, ':folder' => $entry['folder_id']]
        )->queryScalar());
        $metadata = \Yii::$app->db->createCommand(
            'SELECT field_name, field_value FROM resource_metadata WHERE resource_id = :id ORDER BY metadata_id',
            [':id' => $entry['resource_id']]
        )->queryAll();
        Assert::assertSame([
            'author' => 'Synthetic online author; Synthetic second author', 'publisher' => 'Synthetic Press',
            'publication_date' => '2027', 'isbn' => 'Synthetic ISBN', 'issn' => 'Synthetic ISSN',
            'doi' => '10.0000/api110', 'journal_title' => 'Synthetic Journal', 'volume' => '0',
            'issue' => '2', 'edition' => 'Third', 'pages' => '1-9',
        ], array_column($metadata, 'field_value', 'field_name'));
        $link = \Yii::$app->db->createCommand(
            'SELECT url, title, description, `order`, use_proxy, use_link_visibility, start_visibility, end_visibility '
            . 'FROM resource_links WHERE resource_id = :id', [':id' => $entry['resource_id']]
        )->queryOne();
        Assert::assertSame(
            'https://libproxy.smith.edu/login?url=https://links.example.test/api110/secondary', $link['url']
        );
        Assert::assertSame('Synthetic secondary title', $link['title']);
        Assert::assertSame('Synthetic secondary description', $link['description']);
        Assert::assertSame(7, (int)$link['order']);
        Assert::assertSame(1, (int)$link['use_proxy']);
        Assert::assertSame(1, (int)$link['use_link_visibility']);
        Assert::assertSame('2027-02-01', $link['start_visibility']);
        Assert::assertSame('2027-04-01', $link['end_visibility']);

        $state = \Yii::$app->db->createCommand(
            'SELECT * FROM submission_publication_state WHERE item_kind = :kind AND item_id = :id',
            [':kind' => 'new', ':id' => $item['id']]
        )->queryOne();
        Assert::assertSame('published', $state['state']);
        Assert::assertSame(1, (int)$state['published_revision']);
        Assert::assertSame('none', $state['pending_changes']);
        $destination = json_decode($state['published_destination_json'], true);
        Assert::assertSame('electronic', $destination['kind']);
        Assert::assertSame((int)$entry['course_resource_id'], (int)$destination['course_resource_id']);
        $snapshot = json_decode($state['published_snapshot'], true);
        Assert::assertSame('electronic', $snapshot['kind']);
        Assert::assertSame('Synthetic API-110 online title', $snapshot['resource']['name']);
        Assert::assertSame((int)$entry['folder_id'], (int)$snapshot['course_resource']['folder_id']);
        $event = \Yii::$app->db->createCommand(
            'SELECT actor_username, event_type, before_json, after_json FROM workflow_events '
            . 'WHERE item_kind = :kind AND item_id = :id AND event_type = "item_published"',
            [':kind' => 'new', ':id' => $item['id']]
        )->queryOne();
        Assert::assertSame($this->prefix . 'staff', $event['actor_username']);
        Assert::assertSame('item_published', $event['event_type']);
        Assert::assertSame($this->prefix . 'staff', json_decode($event['before_json'], true)['claimed_by']);
        Assert::assertNull(json_decode($event['after_json'], true)['claimed_by']);
        Assert::assertNull(\Yii::$app->db->createCommand(
            'SELECT claimed_by FROM submission_new_resources WHERE id = :id', [':id' => $item['id']]
        )->queryScalar());

        $this->createGroup();
        $this->assertAbsentFromLists($item);
        $counts = $this->publishedCounts();
        $this->publish($I, $item, 1);
        $I->seeResponseCodeIs(200);
        Assert::assertSame($counts, $this->publishedCounts());
        Assert::assertSame(1, $this->itemPublishedEvents($item));

        $this->claim($I, $item['kind'], $item['id']);
        $this->request($I, 'PUT', 'workflow-item-details/update', [
            'public_note' => 'Synthetic pending edit',
        ], ['kind' => 'new', 'id' => $item['id']]);
        $I->seeResponseCodeIs(200);
        $this->assertListHas('my', $item, true);
        $this->request($I, 'POST', 'workflow-claim/release', [], ['kind' => 'new', 'id' => $item['id']]);
        $I->seeResponseCodeIs(200);
        $this->assertListHas('open', $item, true);
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'assigned_group_id' => $this->groupId,
        ], ['id' => $item['id']])->execute();
        $this->assertListHas('group', $item, true);
    }

    public function publishesVerifiedPrintBookEvenWhenCatalogFlagIsSet(FunctionalTester $I)
    {
        $instanceId = '00000000-0000-4000-8000-000000001110';
        $item = $this->createItem('print', 'book', 'new', [
            'title' => 'Synthetic API-110 print title',
            'eds' => ['an' => $this->accession($instanceId)],
            'displayStartDate' => '2027-01-02T05:00:00.000Z',
        ]);
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'is_reuse' => 1, 'source_resource_id' => '00000000-0000-4000-8000-000000001112',
            'public_note' => 'Synthetic print note', 'assigned_pages' => '10-12',
            'folder_name' => $this->prefix . 'print-folder', 'position_in_folder' => null, 'display_order' => 9,
        ], ['id' => $item['id']])->execute();
        \Yii::$app->db->createCommand()->insert('submission_folders', [
            'submission_id' => $item['submission_id'], 'folder_name' => $this->prefix . 'print-folder',
            'display_order' => 4,
        ])->execute();
        $this->claimAndReady($I, $item);

        $this->publish($I, $item, 1);
        $I->seeResponseCodeIs(200);
        $row = \Yii::$app->db->createCommand(
            'SELECT * FROM physical_resource_references WHERE offering_id = :offering',
            [':offering' => $this->offeringId]
        )->queryOne();
        Assert::assertSame($instanceId, $row['external_resource_id']);
        Assert::assertSame($instanceId, $row['folio_instance_id']);
        Assert::assertSame('verified', $row['identity_status']);
        Assert::assertSame('Synthetic API-110 print title', $row['display_name']);
        Assert::assertSame('Synthetic print note', $row['public_note']);
        Assert::assertSame('10-12', $row['assigned_pages']);
        Assert::assertSame('2027-01-02', $row['start_visibility']);
        Assert::assertSame(1, (int)$row['use_visibility']);
        Assert::assertSame(999, (int)$row['order']);
        Assert::assertNotEmpty($row['folder_id']);
        Assert::assertSame(4, (int)\Yii::$app->db->createCommand(
            'SELECT position FROM course_folder_order WHERE offering_id = :offering AND folder_id = :folder',
            [':offering' => $this->offeringId, ':folder' => $row['folder_id']]
        )->queryScalar());
        $provenance = json_decode($row['identity_provenance_json'], true);
        Assert::assertSame('resource_data.eds.an', $provenance['matched_field']);
        Assert::assertSame('verified', $provenance['outcome']);
    }

    public function refusesPublicationCasesWithoutWritingDestinationRows(FunctionalTester $I)
    {
        $sourceId = $this->createSource($this->materialTypeId('ebook'));
        $cases = [
            ['suffix' => 'not-ready', 'type' => 'ebook', 'ready' => false, 'code' => 'not_ready'],
            ['suffix' => 'wrong-revision', 'type' => 'ebook', 'ready' => true, 'revision' => 2,
                'code' => 'draft_revision_changed'],
            ['suffix' => 'not-claim-holder', 'type' => 'ebook', 'ready' => false, 'claim_other' => true,
                'code' => 'not_claimed_by_you'],
            ['suffix' => 'reuse-kind', 'type' => 'book', 'ready' => true, 'kind' => 'reuse',
                'code' => 'reuse_publish_not_available'],
            ['suffix' => 'reuse-source', 'type' => 'ebook', 'ready' => true, 'source_id' => true,
                'code' => 'reuse_publish_not_available'],
            ['suffix' => 'projection-blocker', 'type' => null, 'ready' => true,
                'code' => 'publication_projection_blocked'],
            ['suffix' => 'changed-republish', 'type' => 'ebook', 'ready' => true,
                'changed_republish' => true, 'revision' => 2, 'code' => 'republish_not_available'],
            ['suffix' => 'long-url', 'type' => 'ebook', 'ready' => true, 'long_url' => true,
                'code' => 'publication_data_too_long', 'status' => 422],
            ['suffix' => 'print-duplicate', 'type' => 'book', 'ready' => true, 'duplicate_print' => true,
                'code' => 'print_title_already_on_course'],
        ];
        foreach ($cases as $case) {
            $data = ['title' => 'Synthetic API-110 refused ' . $case['suffix']];
            if (!empty($case['long_url'])) {
                $data['url'] = 'https://links.example.test/' . str_repeat('b', 2030);
            }
            if (!empty($case['duplicate_print'])) {
                $instanceId = '00000000-0000-4000-8000-000000001111';
                $data['eds'] = ['an' => $this->accession($instanceId)];
                \Yii::$app->db->createCommand()->insert('physical_resource_references', [
                    'external_resource_id' => $instanceId, 'folio_instance_id' => $instanceId,
                    'identity_status' => 'verified', 'resource_type' => 'physical',
                    'display_name' => 'Synthetic existing print title', 'offering_id' => $this->offeringId,
                ])->execute();
            }
            $kind = $case['kind'] ?? 'new';
            $item = $this->createItem($case['suffix'], $case['type'], $kind, $data);
            if (!empty($case['source_id'])) {
                \Yii::$app->db->createCommand()->update('submission_new_resources', [
                    'source_resource_id' => $sourceId,
                ], ['id' => $item['id']])->execute();
            }
            if (!empty($case['changed_republish'])) {
                \Yii::$app->db->createCommand()->insert('submission_publication_state', [
                    'item_kind' => 'new', 'item_id' => $item['id'], 'submission_id' => $item['submission_id'],
                    'state' => 'published_with_pending_edits', 'draft_revision' => 2,
                    'workflow_revision' => 1, 'published_revision' => 1, 'pending_changes' => 'pending',
                ])->execute();
            }
            if (!empty($case['claim_other'])) {
                $this->requestAs($I, 'POST', 'workflow-claim/claim', [], $this->otherToken, $item);
                $I->seeResponseCodeIs(200);
            } else {
                $this->claim($I, $item['kind'], $item['id']);
                if (!empty($case['ready'])) {
                    $this->ready($I, $item);
                }
            }
            $before = $this->publicRowCounts();
            $eventCount = $this->itemPublishedEvents($item);
            $revision = $case['revision'] ?? 1;
            $this->publish($I, $item, $revision);
            $I->seeResponseCodeIs($case['status'] ?? 409);
            Assert::assertSame($case['code'], $this->response($I)['error_code'], $case['suffix']);
            if ($case['code'] === 'publication_projection_blocked') {
                Assert::assertContains('unknown_material_type', $this->response($I)['blockers']);
            }
            Assert::assertSame($before, $this->publicRowCounts(), $case['suffix']);
            Assert::assertSame($eventCount, $this->itemPublishedEvents($item), $case['suffix']);
        }
    }

    public function rollsBackRowsWhenTheCourseEntryInsertFails(FunctionalTester $I)
    {
        $item = $this->createItem('forced-failure', 'ebook', 'new', [
            'title' => 'Synthetic API-110 rolled back title', 'url' => 'https://links.example.test/rollback',
        ]);
        $this->claimAndReady($I, $item);
        $db = \Yii::$app->db;
        $db->getTransaction()->commit();
        $db->createCommand(
            'CREATE TRIGGER ' . $this->failureTrigger . ' BEFORE INSERT ON course_resources FOR EACH ROW '
            . 'SIGNAL SQLSTATE "45000" SET MESSAGE_TEXT = "Synthetic API-110 row failure"'
        )->execute();

        $this->publish($I, $item, 1);
        $this->assertFailedInsertRolledBack($I, $item);
    }

}
