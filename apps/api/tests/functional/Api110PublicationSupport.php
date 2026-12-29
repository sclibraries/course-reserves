<?php

use PHPUnit\Framework\Assert;

trait Api110PublicationSupport
{
    private $courseId;
    private $offeringId;
    private $groupId;
    private $otherToken;
    private $failureTrigger = 'api110_fail_course_resource_insert';

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $db = \Yii::$app->db;
        $db->createCommand()->insert('courses', [
            'course_name' => $this->prefix . 'course',
            'course_number' => $this->prefix . 'course',
        ])->execute();
        $this->courseId = (int)$db->getLastInsertID();
        $db->createCommand()->insert('course_offerings', [
            'course_id' => $this->courseId,
            'folio_course_id' => $this->prefix . 'folio',
            'term_id' => $this->prefix . 'term',
            'term_name' => 'Fall 2027',
            'section_name' => '01',
        ])->execute();
        $this->offeringId = (int)$db->getLastInsertID();
        $this->insertOtherStaff();
        $this->otherToken = $this->tokenFor('other');
    }

    public function _after(FunctionalTester $I)
    {
        $db = \Yii::$app->db;
        $db->createCommand('DROP TRIGGER IF EXISTS ' . $this->failureTrigger)->execute();
        $this->cleanupPublishedRows();
        parent::_after($I);
        $db->createCommand()->delete('users', ['username' => $this->prefix . 'other'])->execute();
        if ($this->groupId) {
            $db->createCommand()->delete('staff_groups', ['id' => $this->groupId])->execute();
        }
        if ($this->offeringId) {
            $db->createCommand()->delete('course_folder_order', ['offering_id' => $this->offeringId])->execute();
            $db->createCommand()->delete('course_offerings', ['offering_id' => $this->offeringId])->execute();
        }
        if ($this->courseId) {
            $db->createCommand()->delete('courses', ['course_id' => $this->courseId])->execute();
        }
        $this->groupId = null;
        $this->offeringId = null;
        $this->courseId = null;
    }

    private function createItem($suffix, $materialType, $kind, array $data)
    {
        $submissionId = parent::createSubmission($suffix);
        \Yii::$app->db->createCommand()->update('faculty_submissions', [
            'offering_id' => $this->offeringId,
        ], ['submission_id' => $submissionId])->execute();
        if ($kind === 'reuse') {
            \Yii::$app->db->createCommand()->delete('submission_new_resources', ['submission_id' => $submissionId])->execute();
            \Yii::$app->db->createCommand()->insert('submission_reuse_resources', [
                'submission_id' => $submissionId, 'material_type_id' => $this->materialTypeId($materialType),
                'source_snapshot_json' => json_encode($data), 'item_status' => 'pending',
            ])->execute();
            return ['kind' => 'reuse', 'id' => (int)\Yii::$app->db->getLastInsertID(), 'submission_id' => $submissionId];
        }
        $itemId = $this->firstItemId($submissionId);
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'material_type_id' => $materialType === null ? null : $this->materialTypeId($materialType),
            'resource_data' => json_encode($data),
        ], ['id' => $itemId])->execute();
        return ['kind' => 'new', 'id' => $itemId, 'submission_id' => $submissionId];
    }

    private function claimAndReady(FunctionalTester $I, array $item)
    {
        $this->claim($I, $item['kind'], $item['id']);
        $this->ready($I, $item);
    }

    private function ready(FunctionalTester $I, array $item)
    {
        $this->request($I, 'POST', 'workflow-publication/ready', [
            'reason' => 'Synthetic API-110 ready for publication',
        ], ['kind' => $item['kind'], 'id' => $item['id']]);
        $I->seeResponseCodeIs(200);
    }

    private function publish(FunctionalTester $I, array $item, $revision)
    {
        $this->request($I, 'POST', 'workflow-publication/publish', ['draft_revision' => $revision], [
            'kind' => $item['kind'], 'id' => $item['id'],
        ]);
    }

    private function createGroup()
    {
        \Yii::$app->db->createCommand()->insert('staff_groups', [
            'name' => $this->prefix . 'group', 'description' => 'Synthetic API-110 group',
            'created_by' => $this->prefix . 'staff',
        ])->execute();
        $this->groupId = (int)\Yii::$app->db->getLastInsertID();
    }

    private function linkRenamedFolder($submissionId, $folderName)
    {
        $db = \Yii::$app->db;
        $db->createCommand()->insert('folders', ['name' => $this->prefix . 'folder-before-rename'])->execute();
        $db->createCommand()->insert('submission_folders', [
            'submission_id' => $submissionId, 'folder_name' => $this->prefix . 'folder-before-rename',
            'course_folder_id' => (int)$db->getLastInsertID(), 'display_order' => 3,
        ])->execute();
        $db->createCommand()->update('submission_folders', ['folder_name' => $folderName], [
            'folder_id' => (int)$db->getLastInsertID(),
        ])->execute();
    }

    private function assertAbsentFromLists(array $item)
    {
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'assigned_group_id' => $this->groupId, 'claimed_by' => null, 'claimed_at' => null,
        ], ['id' => $item['id']])->execute();
        $this->assertListHas('group', $item, false);
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'assigned_group_id' => null, 'claimed_by' => $this->prefix . 'staff', 'claimed_at' => date('Y-m-d H:i:s'),
        ], ['id' => $item['id']])->execute();
        $this->assertListHas('my', $item, false);
        \Yii::$app->db->createCommand()->update('submission_new_resources', [
            'claimed_by' => null, 'claimed_at' => null,
        ], ['id' => $item['id']])->execute();
        $this->assertListHas('open', $item, false);
    }

    private function assertListHas($list, array $item, $expected)
    {
        $repository = new \app\services\ItemClaimListRepository();
        if ($list === 'open') {
            $rows = $repository->queuePage(null, 'new', 1, 20);
        } elseif ($list === 'group') {
            $rows = $repository->groupQueue($this->groupId);
        } else {
            $rows = $repository->myItems($this->prefix . 'staff');
        }
        $ids = array_map('intval', array_column($rows, 'id'));
        Assert::assertSame($expected, in_array((int)$item['id'], $ids, true), $list . ' list');
    }

    private function publicRowCounts()
    {
        $db = \Yii::$app->db;
        return [
            'resources' => (int)$db->createCommand('SELECT COUNT(*) FROM resources')->queryScalar(),
            'course_resources' => (int)$db->createCommand('SELECT COUNT(*) FROM course_resources')->queryScalar(),
            'links' => (int)$db->createCommand('SELECT COUNT(*) FROM resource_links')->queryScalar(),
            'metadata' => (int)$db->createCommand('SELECT COUNT(*) FROM resource_metadata')->queryScalar(),
            'physical' => (int)$db->createCommand('SELECT COUNT(*) FROM physical_resource_references')->queryScalar(),
            'destinations' => (int)$db->createCommand('SELECT COUNT(*) FROM publication_destinations')->queryScalar(),
            'publication_states' => (int)$db->createCommand(
                'SELECT COUNT(*) FROM submission_publication_state'
            )->queryScalar(),
            'folder_order' => (int)$db->createCommand('SELECT COUNT(*) FROM course_folder_order')->queryScalar(),
        ];
    }

    private function publishedCounts()
    {
        return $this->publicRowCounts();
    }

    private function itemPublishedEvents(array $item)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM workflow_events WHERE item_kind = :kind AND item_id = :id '
            . 'AND event_type = "item_published"', [':kind' => $item['kind'], ':id' => $item['id']]
        )->queryScalar();
    }

    private function cleanupPublishedRows()
    {
        $db = \Yii::$app->db;
        if (!$this->offeringId) {
            return;
        }
        $destinationIds = $db->createCommand(
            'SELECT id FROM publication_destinations WHERE offering_id = :offering',
            [':offering' => $this->offeringId]
        )->queryColumn();
        if ($destinationIds) {
            $db->createCommand()->delete('publication_attachments', ['destination_id' => $destinationIds])->execute();
            $db->createCommand()->delete('publication_destinations', ['id' => $destinationIds])->execute();
        }
        $resourceIds = $db->createCommand(
            'SELECT resource_id FROM course_resources WHERE offering_id = :offering',
            [':offering' => $this->offeringId]
        )->queryColumn();
        $db->createCommand()->delete('course_resources', ['offering_id' => $this->offeringId])->execute();
        $db->createCommand()->delete('physical_resource_references', ['offering_id' => $this->offeringId])->execute();
        if ($resourceIds) {
            $db->createCommand()->delete('resource_links', ['resource_id' => $resourceIds])->execute();
            $db->createCommand()->delete('resource_metadata', ['resource_id' => $resourceIds])->execute();
            $db->createCommand()->delete('resources', ['resource_id' => $resourceIds])->execute();
        }
        $folderIds = $db->createCommand(
            'SELECT folder_id FROM folders WHERE name LIKE :prefix', [':prefix' => $this->prefix . '%']
        )->queryColumn();
        if ($folderIds) {
            $db->createCommand()->delete('course_folder_order', ['folder_id' => $folderIds])->execute();
            $db->createCommand()->delete('folders', ['folder_id' => $folderIds])->execute();
        }
    }

    private function assertFailedInsertRolledBack(FunctionalTester $I, array $item)
    {
        $db = \Yii::$app->db;
        $I->seeResponseCodeIs(500);
        Assert::assertSame('publication_failed', $this->response($I)['error_code']);
        Assert::assertNotEmpty($this->response($I)['reference']);
        Assert::assertSame(0, (int)$db->createCommand(
            'SELECT COUNT(*) FROM resources WHERE name = :name', [':name' => 'Synthetic API-110 rolled back title']
        )->queryScalar());
        Assert::assertSame(0, (int)$db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE offering_id = :offering', [':offering' => $this->offeringId]
        )->queryScalar());
        Assert::assertSame(0, $this->itemPublishedEvents($item));
        Assert::assertSame($this->prefix . 'staff', $db->createCommand(
            'SELECT claimed_by FROM submission_new_resources WHERE id = :id', [':id' => $item['id']]
        )->queryScalar());
    }

    private function insertOtherStaff()
    {
        \Yii::$app->db->createCommand()->insert('users', [
            'username' => $this->prefix . 'other', 'full_name' => 'Synthetic API-110 Other',
            'email' => $this->prefix . 'other@example.test', 'role' => 'staff',
            'institution' => 'SM', 'approved' => 1,
        ])->execute();
    }

    private function tokenFor($name)
    {
        $username = $this->prefix . $name;
        return \Firebase\JWT\JWT::encode([
            'iat' => time() - 1, 'exp' => time() + 3600, 'username' => $username,
            'role' => 'staff', 'id' => $username, 'internal_id' => '999110002',
            'full_name' => 'Synthetic API-110 Other', 'email' => $username . '@example.test',
            'institution' => 'SM',
        ], getenv('JWT_SECRET_KEY'), 'HS256');
    }

    private function requestAs(FunctionalTester $I, $method, $route, array $payload, $token, array $params)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $token);
        $I->sendJsonRequest($method, $route, $payload, $params);
    }

    private function accession($instanceId)
    {
        return 'scf.oai.edge.fivecolleges.folio.ebsco.com.fs00001006.' . str_replace('-', '.', $instanceId);
    }}
