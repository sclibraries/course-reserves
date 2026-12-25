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
            Assert::assertSame(1, $this->mappingCount($this->offering));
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
        $missingSource = $this->fixtures->createElectronicDestination($this->externalOffering, 'record-missing-source');
        $invalidSource = $this->fixtures->createElectronicDestination($this->externalOffering, 'record-invalid-source');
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

        $this->withLocks($this->offering, [$source['resource_id']], [], function () use ($otherEntry, $source, $entry, $createdAt) {
            try {
                (new CourseEntrySources())->record($otherEntry['course_resource_id'], $source['resource_id']);
                Assert::fail('A source recorded for another entry must propagate the unique-key error.');
            } catch (IntegrityException $exception) {
                Assert::assertSame(1062, (int)$exception->errorInfo[1]);
                Assert::assertStringContainsString(
                    'uq_course_resource_sources_offering_source',
                    $exception->errorInfo[2]
                );
                $row = \Yii::$app->db->createCommand(
                    'SELECT course_resource_id, created_at FROM course_resource_sources '
                    . 'WHERE offering_id = :offering AND source_resource_id = :source FOR UPDATE',
                    [':offering' => $this->offering, ':source' => $source['resource_id']]
                )->queryOne();
                Assert::assertSame((int)$entry['course_resource_id'], (int)$row['course_resource_id']);
                Assert::assertSame($createdAt, $row['created_at']);
            }
        });
        $missingEntryId = (int)$db->createCommand(
            'SELECT COALESCE(MAX(course_resource_id), 0) + 1 FROM course_resources'
        )->queryScalar();
        $this->withLocks($this->offering, [$missingSource['resource_id']], [], function () use ($missingEntryId, $missingSource) {
            try {
                (new CourseEntrySources())->record($missingEntryId, $missingSource['resource_id']);
                Assert::fail('A missing course entry must throw LogicException.');
            } catch (\LogicException $exception) {
                Assert::assertSame(1, $this->mappingCount($this->offering));
            }
        });
        $this->withLocks($this->offering, [], [], function () use ($entry, $invalidSource) {
            try {
                (new CourseEntrySources())->record(
                    $entry['course_resource_id'],
                    $invalidSource['resource_id'] . 'abc'
                );
                Assert::fail('A noncanonical source id must throw InvalidArgumentException.');
            } catch (\InvalidArgumentException $exception) {
                Assert::assertSame(1, $this->mappingCount($this->offering));
            }
        });
    }

    /** @dataProvider _findCases */
    public function testFindIsExactFirstRecordedAndOfferingScoped(FunctionalTester $I, \Codeception\Example $example)
    {
        list($case) = $example[0];
        $source = $this->fixtures->createElectronicDestination($this->externalOffering, 'find-' . $case);
        $entry = $this->fixtures->createElectronicDestination($this->offering, 'find-entry-' . $case);
        $lookupId = $source['resource_id'];
        $expected = null;

        if ($case === 'exact') {
            $this->repoint($entry['course_resource_id'], $entry['resource_id'], $source['resource_id']);
            $lookupId = (string)$source['resource_id'];
            $expected = $entry['course_resource_id'];
        } elseif ($case === 'recorded') {
            $this->record($this->offering, $entry['course_resource_id'], $source['resource_id']);
            $expected = $entry['course_resource_id'];
        } elseif ($case === 'exact_beats_recorded') {
            $this->record($this->offering, $entry['course_resource_id'], $source['resource_id']);
            $exactEntry = $this->fixtures->createElectronicDestination($this->offering, 'find-exact-' . $case);
            $this->repoint($exactEntry['course_resource_id'], $exactEntry['resource_id'], $source['resource_id']);
            $expected = $exactEntry['course_resource_id'];
        } elseif ($case === 'other_offering') {
            $otherEntry = $this->fixtures->createElectronicDestination($this->otherOffering, 'find-other-entry');
            $this->record($this->otherOffering, $otherEntry['course_resource_id'], $source['resource_id']);
        } elseif ($case === 'noncanonical') {
            $this->repoint($entry['course_resource_id'], $entry['resource_id'], $source['resource_id']);
            $lookupId .= 'abc';
        } elseif ($case === 'noncanonical_recorded') {
            $this->record($this->offering, $entry['course_resource_id'], $source['resource_id']);
            $lookupId .= 'abc';
        }

        Assert::assertSame($expected, $this->find($this->offering, $lookupId), $case);
    }

    private function _findCases()
    {
        return [
            'exact' => [['exact']],
            'recorded' => [['recorded']],
            'exact beats recorded' => [['exact_beats_recorded']],
            'other offering' => [['other_offering']],
            'none' => [['none']],
            'noncanonical exact prefix' => [['noncanonical']],
            'noncanonical recorded prefix' => [['noncanonical_recorded']],
        ];
    }

    public function testRecordedSourcesFollowRepointedEntryAndCascadeOnDelete(FunctionalTester $I)
    {
        $sourceA = $this->fixtures->createElectronicDestination($this->externalOffering, 'sequence-a');
        $sourceB = $this->fixtures->createElectronicDestination($this->externalOffering, 'sequence-b');
        $sourceC = $this->fixtures->createElectronicDestination($this->externalOffering, 'sequence-c');
        $sourceD = $this->fixtures->createElectronicDestination($this->externalOffering, 'sequence-d');
        $entry = $this->fixtures->createElectronicDestination($this->offering, 'sequence-entry');

        $this->repoint(
            $entry['course_resource_id'],
            $entry['resource_id'],
            $sourceA['resource_id']
        );
        $this->record($this->offering, $entry['course_resource_id'], $sourceA['resource_id']);
        $this->repoint(
            $entry['course_resource_id'],
            $sourceA['resource_id'],
            $sourceB['resource_id']
        );
        $this->record($this->offering, $entry['course_resource_id'], $sourceB['resource_id']);
        $this->repoint(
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

        foreach (['record', 'find'] as $method) {
            try {
                if ($method === 'record') {
                    $service->record($entry['course_resource_id'], $source['resource_id']);
                } else {
                    $service->find($this->offering, $source['resource_id']);
                }
                Assert::fail($method . ' must require the caller transaction.');
            } catch (\LogicException $exception) {
                Assert::assertSame(0, $this->mappingCount($this->offering));
            }
        }
    }

    private function record($offeringId, $courseResourceId, $sourceResourceId)
    {
        return $this->withLocks($offeringId, [$sourceResourceId], [], function () use ($courseResourceId, $sourceResourceId) {
            return (new CourseEntrySources())->record($courseResourceId, $sourceResourceId);
        });
    }

    private function find($offeringId, $sourceResourceId)
    {
        return $this->withLocks($offeringId, [$sourceResourceId], [], function () use ($offeringId, $sourceResourceId) {
            return (new CourseEntrySources())->find($offeringId, $sourceResourceId);
        });
    }

    private function repoint($courseResourceId, $oldResourceId, $newResourceId)
    {
        $this->withLocks($this->offering, [$oldResourceId, $newResourceId], [$courseResourceId], function () use ($courseResourceId, $newResourceId) {
            \Yii::$app->db->createCommand()->update('course_resources', [
                'resource_id' => $newResourceId,
            ], ['course_resource_id' => $courseResourceId])->execute();
        });
    }

    private function withLocks($offeringId, array $resourceIds, array $courseResourceIds, callable $callback)
    {
        return Transactional::run(function () use ($offeringId, $resourceIds, $courseResourceIds, $callback) {
            (new PublicationDestinationLock())->lock([
                'offering_ids' => [$offeringId],
                'resource_ids' => $resourceIds,
                'course_resource_ids' => $courseResourceIds,
            ]);
            return call_user_func($callback);
        });
    }

    private function mappingCount($offeringId)
    {
        return (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM course_resource_sources WHERE offering_id = :offering',
            [':offering' => $offeringId]
        )->queryScalar();
    }
}
