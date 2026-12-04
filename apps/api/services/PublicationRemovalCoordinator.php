<?php

namespace app\services;

/** Shares destination retirement and publication reset behavior across staff removal paths. */
class PublicationRemovalCoordinator
{
    private $registry;
    private $reset;

    public function __construct($registry = null, $reset = null)
    {
        $this->registry = $registry ?: new PublicationDestinationRegistry();
        $this->reset = $reset ?: new PublicationRemovalReset();
    }

    public function retireAndReset(array $destinationIds, array $actor, $failureMessage)
    {
        $items = $this->retireMany($destinationIds, $failureMessage);
        $this->reset->reset($items, $actor);
        return $items;
    }

    public function retireMany(array $destinationIds, $failureMessage)
    {
        $result = $this->registry->retireMany($destinationIds);
        if (($result['status'] ?? null) !== 200) {
            throw new \RuntimeException($failureMessage);
        }
        return $result['body']['items'];
    }
}
