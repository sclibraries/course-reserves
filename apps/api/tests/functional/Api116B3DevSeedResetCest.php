<?php

use PHPUnit\Framework\Assert;
use app\components\Environment;
use app\services\DevSeedService;

/** Keeps the dev-seed reset fixture guard from changing publication data in production. */
class Api116B3DevSeedResetCest extends BaseFunctionalCest
{
    private $currentPeriod = 'AP_209909';
    private $upcomingPeriod = 'AP_210002';

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->service()->reset();
    }

    public function _after(FunctionalTester $I)
    {
        $this->service()->reset();
    }

    public function resetRefusesProductionAndLeavesOwnedRowsUntouched(FunctionalTester $I)
    {
        $this->service()->seed($this->currentPeriod, $this->upcomingPeriod);
        $ownedRowsBefore = $this->ownedRows();
        $publicationRowsBefore = $this->publicationRows();
        $productionService = new DevSeedService(null, function () {
            return Environment::allowsTestFixturesFor('prod');
        });

        try {
            $productionService->reset();
            Assert::fail('Production environment should refuse test fixture reset.');
        } catch (\RuntimeException $exception) {
            Assert::assertSame('Refusing to seed test data outside dev/test.', $exception->getMessage());
        }

        Assert::assertSame($ownedRowsBefore, $this->ownedRows());
        Assert::assertSame($publicationRowsBefore, $this->publicationRows());
    }

    private function ownedRows()
    {
        $db = \Yii::$app->db;
        return [
            'assignments' => $db->createCommand(
                'SELECT academic_period, course_id, course_title, smith_id, role '
                . 'FROM course_assignments WHERE smith_id LIKE :prefix ORDER BY academic_period, course_id, smith_id',
                [':prefix' => '999078%']
            )->queryAll(),
            'people' => $db->createCommand(
                'SELECT username, full_name, email, role, approved FROM users '
                . 'WHERE username LIKE :prefix ORDER BY username',
                [':prefix' => 'test-api078-%']
            )->queryAll(),
            'group' => $db->createCommand(
                'SELECT id, name, description, created_by FROM staff_groups WHERE name = :name',
                [':name' => 'Acquisitions']
            )->queryAll(),
            'groupMembers' => $db->createCommand(
                'SELECT m.group_id, m.username, m.added_by FROM staff_group_members m '
                . 'INNER JOIN staff_groups g ON g.id = m.group_id WHERE g.name = :name ORDER BY m.username',
                [':name' => 'Acquisitions']
            )->queryAll(),
            'seededTypes' => $db->createCommand(
                'SELECT material_type_id, name, description FROM material_types '
                . 'WHERE description LIKE :description ORDER BY material_type_id',
                [':description' => 'Synthetic material type created by dev-seed/test-courses for the % flow.']
            )->queryAll(),
            'previousCourse' => $db->createCommand(
                'SELECT course_id, course_name, course_number, permanent_course_uuid '
                . 'FROM courses WHERE permanent_course_uuid = :uuid',
                [':uuid' => '00000000-0000-4000-8000-000000000229']
            )->queryAll(),
            'previousOffering' => $db->createCommand(
                'SELECT offering_id, course_id, folio_course_id, term_id, term_name, section_name, status '
                . 'FROM course_offerings WHERE folio_course_id = :id',
                [':id' => '00000000-0000-4000-8000-000000000209']
            )->queryAll(),
            'previousResources' => $db->createCommand(
                'SELECT resource_id, name, item_url, description, material_type_id FROM resources '
                . 'WHERE name LIKE :prefix ORDER BY resource_id',
                [':prefix' => 'test-cx029-%']
            )->queryAll(),
        ];
    }

    private function publicationRows()
    {
        $db = \Yii::$app->db;
        return [
            'destinations' => $db->createCommand(
                'SELECT * FROM publication_destinations ORDER BY id'
            )->queryAll(),
            'attachments' => $db->createCommand(
                'SELECT * FROM publication_attachments ORDER BY id'
            )->queryAll(),
            'states' => $db->createCommand(
                'SELECT * FROM submission_publication_state ORDER BY item_kind, item_id'
            )->queryAll(),
            'newItemState' => $db->createCommand(
                'SELECT id, submission_id, item_status, materialized_resource_id, '
                . 'materialized_course_resource_id, materialized_physical_reference_id, materialized_folder_id, '
                . 'materialized_at FROM submission_new_resources ORDER BY id'
            )->queryAll(),
            'reuseItemState' => $db->createCommand(
                'SELECT id, submission_id, item_status, materialized_resource_id, '
                . 'materialized_course_resource_id, materialized_physical_reference_id, materialized_folder_id, '
                . 'materialized_at FROM submission_reuse_resources ORDER BY id'
            )->queryAll(),
        ];
    }

    private function service()
    {
        return new DevSeedService();
    }
}
