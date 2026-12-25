<?php

use PHPUnit\Framework\Assert;
use app\services\CourseEntrySources;
use app\services\PublicationDestinationLock;
use app\services\Transactional;
use yii\db\IntegrityException;

require_once __DIR__ . '/../_support/Api116AFixture.php';

class Api117a1CourseEntrySourcesCest extends BaseFunctionalCest
{
    private $fixtures;
    private $offering;
    private $otherOffering;
    private $externalOffering;

    public function _before(FunctionalTester $I)
    {
        parent::_before($I);
        $this->fixtures = new Api116AFixture('test-api117a1-');
        $this->offering = $this->fixtures->createOffering('one');
        $this->otherOffering = $this->fixtures->createOffering('two');
        $this->externalOffering = $this->fixtures->createOffering('external');
    }

    public function _after(FunctionalTester $I)
    {
        $this->fixtures->cleanup();
        \Yii::$app->db->schema->refresh();
    }

    public function testUniqueKeyScopesSourcesToOneEntryPerOffering(FunctionalTester $I)
    {
        $firstEntry = $this->fixtures->createElectronicDestination($this->offering, 'unique-first-entry');
        $secondEntry = $this->fixtures->createElectronicDestination($this->offering, 'unique-second-entry');
        $otherEntry = $this->fixtures->createElectronicDestination($this->otherOffering, 'unique-other-entry');
        $source = $this->fixtures->createElectronicDestination($this->externalOffering, 'unique-source');
        $db = \Yii::$app->db;

        $db->createCommand()->insert('course_resource_sources', [
            'offering_id' => $this->offering,
            'source_resource_id' => $source['resource_id'],
            'course_resource_id' => $firstEntry['course_resource_id'],
        ])->execute();
        try {
            $db->createCommand()->insert('course_resource_sources', [
                'offering_id' => $this->offering,
                'source_resource_id' => $source['resource_id'],
                'course_resource_id' => $secondEntry['course_resource_id'],
            ])->execute();
            Assert::fail('The unique offering/source key must reject a second entry.');
        } catch (IntegrityException $exception) {
            Assert::assertSame(1, (int)$db->createCommand(
                'SELECT COUNT(*) FROM course_resource_sources '
                . 'WHERE offering_id = :offering AND source_resource_id = :source',
                [':offering' => $this->offering, ':source' => $source['resource_id']]
            )->queryScalar());
        }

        $db->createCommand()->insert('course_resource_sources', [
            'offering_id' => $this->otherOffering,
            'source_resource_id' => $source['resource_id'],
            'course_resource_id' => $otherEntry['course_resource_id'],
        ])->execute();
        Assert::assertSame(2, (int)$db->createCommand(
            'SELECT COUNT(*) FROM course_resource_sources WHERE source_resource_id = :source',
            [':source' => $source['resource_id']]
        )->queryScalar());
    }

    public function testRecordIsIdempotentAndRejectsConflictsMissingEntriesAndInvalidSources(FunctionalTester $I)
    {
        $entry = $this->fixtures->createElectronicDestination($this->offering, 'record-entry');
        $otherEntry = $this->fixtures->createElectronicDestination($this->offering, 'record-other-entry');
        $source = $this->fixtures->createElectronicDestination($this->externalOffering, 'record-source');
        $db = \Yii::$app->db;

        $this->record($this->offering, $entry['course_resource_id'], $source['resource_id']);
        $createdAt = '2002-03-04 05:06:07';
        $db->createCommand()->update('course_resource_sources', ['created_at' => $createdAt], [
            'offering_id' => $this->offering,
            'source_resource_id' => $source['resource_id'],
        ])->execute();
        $this->record($this->offering, $entry['course_resource_id'], $source['resource_id']);
        Assert::assertSame($createdAt, $db->createCommand(
            'SELECT created_at FROM course_resource_sources '
            . 'WHERE offering_id = :offering AND source_resource_id = :source',
            [':offering' => $this->offering, ':source' => $source['resource_id']]
        )->queryScalar());

        try {
            $this->record($this->offering, $otherEntry['course_resource_id'], $source['resource_id']);
            Assert::fail('A source recorded for another entry must propagate the unique-key error.');
        } catch (IntegrityException $exception) {
            Assert::assertSame((int)$entry['course_resource_id'], (int)$db->createCommand(
                'SELECT course_resource_id FROM course_resource_sources '
                . 'WHERE offering_id = :offering AND source_resource_id = :source',
                [':offering' => $this->offering, ':source' => $source['resource_id']]
            )->queryScalar());
        }

        $missingEntryId = (int)$db->createCommand(
            'SELECT COALESCE(MAX(course_resource_id), 0) + 1 FROM course_resources'
        )->queryScalar();
        try {
            $this->record($this->offering, $missingEntryId, $source['resource_id']);
            Assert::fail('A missing course entry must throw LogicException.');
        } catch (\LogicException $exception) {
            Assert::assertSame(1, (int)$db->createCommand(
                'SELECT COUNT(*) FROM course_resource_sources WHERE offering_id = :offering',
                [':offering' => $this->offering]
            )->queryScalar());
        }

        $before = (int)$db->createCommand(
            'SELECT COUNT(*) FROM course_resource_sources WHERE offering_id = :offering',
            [':offering' => $this->offering]
        )->queryScalar();
        try {
            $this->record($this->offering, $entry['course_resource_id'], $source['resource_id'] . 'abc');
            Assert::fail('A noncanonical source id must throw InvalidArgumentException.');
        } catch (\InvalidArgumentException $exception) {
            Assert::assertSame($before, (int)$db->createCommand(
                'SELECT COUNT(*) FROM course_resource_sources WHERE offering_id = :offering',
                [':offering' => $this->offering]
            )->queryScalar());
        }
    }

    public function testFindIsExactFirstRecordedAndOfferingScoped(FunctionalTester $I)
    {
        $recordedEntry = $this->fixtures->createElectronicDestination($this->offering, 'find-recorded-entry');
        $recordedEntryB = $this->fixtures->createElectronicDestination($this->offering, 'find-recorded-entry-b');
        $sourceA = $this->fixtures->createElectronicDestination($this->externalOffering, 'find-source-a');
        $sourceB = $this->fixtures->createElectronicDestination($this->externalOffering, 'find-source-b');
        $sourceNone = $this->fixtures->createElectronicDestination($this->externalOffering, 'find-source-none');
        $exact = $this->fixtures->createElectronicDestination($this->offering, 'find-exact');

        $this->record($this->offering, $recordedEntry['course_resource_id'], $sourceA['resource_id']);
        $this->record($this->offering, $recordedEntryB['course_resource_id'], $sourceB['resource_id']);

        Assert::assertSame($exact['course_resource_id'], $this->find($this->offering, $exact['resource_id']));
        Assert::assertSame($recordedEntry['course_resource_id'], $this->find($this->offering, $sourceA['resource_id']));

        $exactForRecordedSource = $this->fixtures->createElectronicDestination(
            $this->offering,
            'find-exact-for-recorded-source'
        );
        $this->repoint(
            $this->offering,
            $exactForRecordedSource['course_resource_id'],
            $exactForRecordedSource['resource_id'],
            $sourceA['resource_id']
        );
        Assert::assertSame(
            $exactForRecordedSource['course_resource_id'],
            $this->find($this->offering, $sourceA['resource_id'])
        );
        Assert::assertNull($this->find($this->otherOffering, $sourceA['resource_id']));
        Assert::assertNull($this->find($this->offering, $sourceNone['resource_id']));
        Assert::assertNull($this->find($this->offering, $sourceB['resource_id'] . 'abc'));
    }

    public function testRecordedSourcesFollowRepointedEntryAndCascadeOnDelete(FunctionalTester $I)
    {
        $sourceA = $this->fixtures->createElectronicDestination($this->externalOffering, 'sequence-a');
        $sourceB = $this->fixtures->createElectronicDestination($this->externalOffering, 'sequence-b');
        $sourceC = $this->fixtures->createElectronicDestination($this->externalOffering, 'sequence-c');
        $sourceD = $this->fixtures->createElectronicDestination($this->externalOffering, 'sequence-d');
        $entry = $this->fixtures->createElectronicDestination($this->offering, 'sequence-entry');

        $this->repoint(
            $this->offering,
            $entry['course_resource_id'],
            $entry['resource_id'],
            $sourceA['resource_id']
        );
        $this->record($this->offering, $entry['course_resource_id'], $sourceA['resource_id']);
        $this->repoint(
            $this->offering,
            $entry['course_resource_id'],
            $sourceA['resource_id'],
            $sourceB['resource_id']
        );
        $this->record($this->offering, $entry['course_resource_id'], $sourceB['resource_id']);
        $this->repoint(
            $this->offering,
            $entry['course_resource_id'],
            $sourceB['resource_id'],
            $sourceC['resource_id']
        );

        Assert::assertSame($entry['course_resource_id'], $this->find($this->offering, $sourceA['resource_id']));
        Assert::assertSame($entry['course_resource_id'], $this->find($this->offering, $sourceB['resource_id']));

        \Yii::$app->db->createCommand()->delete('resources', ['resource_id' => $sourceB['resource_id']])->execute();
        Assert::assertSame($entry['course_resource_id'], $this->find($this->offering, $sourceA['resource_id']));
        Assert::assertNull($this->find($this->offering, $sourceB['resource_id']));

        $this->record($this->offering, $entry['course_resource_id'], $sourceD['resource_id']);
        \Yii::$app->db->createCommand()->delete('resources', ['resource_id' => $sourceA['resource_id']])->execute();
        Assert::assertNull($this->find($this->offering, $sourceA['resource_id']));
        Assert::assertSame($entry['course_resource_id'], $this->find($this->offering, $sourceD['resource_id']));
        Assert::assertSame(1, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE course_resource_id = :entry',
            [':entry' => $entry['course_resource_id']]
        )->queryScalar());

        \Yii::$app->db->createCommand()->delete('resources', ['resource_id' => $sourceC['resource_id']])->execute();
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resources WHERE course_resource_id = :entry',
            [':entry' => $entry['course_resource_id']]
        )->queryScalar());
        Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resource_sources WHERE course_resource_id = :entry',
            [':entry' => $entry['course_resource_id']]
        )->queryScalar());
        Assert::assertNull($this->find($this->offering, $sourceD['resource_id']));
    }

    public function testBothMethodsRequireTheCallerTransaction(FunctionalTester $I)
    {
        $entry = $this->fixtures->createElectronicDestination($this->offering, 'transaction-entry');
        $source = $this->fixtures->createElectronicDestination($this->externalOffering, 'transaction-source');
        $service = new CourseEntrySources();
        $outer = \Yii::$app->db->getTransaction();
        if ($outer !== null && $outer->isActive) {
            $outer->commit();
        }

        try {
            $service->record($entry['course_resource_id'], $source['resource_id']);
            Assert::fail('record must require the caller transaction.');
        } catch (\LogicException $exception) {
            Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM course_resource_sources WHERE offering_id = :offering',
                [':offering' => $this->offering]
            )->queryScalar());
        }
        try {
            $service->find($this->offering, $source['resource_id']);
            Assert::fail('find must require the caller transaction.');
        } catch (\LogicException $exception) {
            Assert::assertSame(0, (int)\Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM course_resource_sources WHERE offering_id = :offering',
                [':offering' => $this->offering]
            )->queryScalar());
        }
    }

    private function record($offeringId, $courseResourceId, $sourceResourceId)
    {
        return Transactional::run(function () use ($offeringId, $courseResourceId, $sourceResourceId) {
            (new PublicationDestinationLock())->lock([
                'offering_ids' => [$offeringId],
                'resource_ids' => [$sourceResourceId],
            ]);
            return (new CourseEntrySources())->record($courseResourceId, $sourceResourceId);
        });
    }

    private function find($offeringId, $sourceResourceId)
    {
        return Transactional::run(function () use ($offeringId, $sourceResourceId) {
            (new PublicationDestinationLock())->lock([
                'offering_ids' => [$offeringId],
                'resource_ids' => [$sourceResourceId],
            ]);
            return (new CourseEntrySources())->find($offeringId, $sourceResourceId);
        });
    }

    private function repoint($offeringId, $courseResourceId, $oldResourceId, $newResourceId)
    {
        Transactional::run(function () use ($offeringId, $courseResourceId, $oldResourceId, $newResourceId) {
            (new PublicationDestinationLock())->lock([
                'offering_ids' => [$offeringId],
                'resource_ids' => [$oldResourceId, $newResourceId],
                'course_resource_ids' => [$courseResourceId],
            ]);
            \Yii::$app->db->createCommand()->update('course_resources', [
                'resource_id' => $newResourceId,
            ], ['course_resource_id' => $courseResourceId])->execute();
        });
    }
}
