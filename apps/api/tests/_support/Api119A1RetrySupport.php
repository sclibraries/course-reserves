<?php

use PHPUnit\Framework\Assert;
use app\services\ItemContention;
use app\services\PublicationDestinationTransaction;
use app\services\Transactional;

trait Api119A1RetrySupport
{
    private function assertRegistryDuplicateRetry($levels, $exhausted)
    {
        $attempts = 0;
        try {
            $result = Transactional::retrying(function () use (&$attempts, $levels, $exhausted) {
                $attempt = ++$attempts;
                $write = function () use ($attempt, $exhausted) {
                    $this->insertCourse('-registry-' . $attempt);
                    return PublicationDestinationTransaction::run(function () use ($attempt, $exhausted) {
                        if ($exhausted || $attempt === 1) {
                            throw $this->failure(1062);
                        }
                        return 'committed';
                    });
                };
                if ($levels === 2) {
                    return Transactional::run(function () use ($write) {
                        return $write();
                    });
                }
                return $write();
            });
        } catch (ItemContention $exception) {
            $result = $exception;
        }

        Assert::assertSame($exhausted ? 3 : 2, $attempts);
        Assert::assertSame(0, Api116B1CommittedConnection::level());
        if ($exhausted) {
            Assert::assertInstanceOf(ItemContention::class, $result);
            Assert::assertSame([], $this->courseNames());
        } else {
            Assert::assertSame('committed', $result);
            Assert::assertSame([$this->prefix . '-registry-2'], $this->courseNames());
        }
    }
}
