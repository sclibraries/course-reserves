<?php

require_once __DIR__ . '/Api119A3MutationCommand.php';
require_once __DIR__ . '/../../services/PublicationDestinationProbe.php'; // loaded with the Cest, before Yii's autoloader

class Api116B3CourseImportProbe implements \app\services\PublicationDestinationProbe
{
    private $onDiscovered;
    public $attempts = 0;
    public $events = [];
    public $attemptQueryOffsets = [];

    public function __construct(?callable $onDiscovered = null)
    {
        $this->onDiscovered = $onDiscovered;
    }

    public function checkpoint($phase, $attempt, array $context = [])
    {
        $this->events[] = ['phase' => $phase, 'attempt' => $attempt, 'context' => $context];
        if ($phase === 'attempt_started') {
            $this->attempts++;
            $this->attemptQueryOffsets[] = count(Api119A3MutationCommand::queries());
        }
        if ($phase === 'discovered' && $this->onDiscovered !== null) {
            $callback = $this->onDiscovered;
            $this->onDiscovered = null;
            call_user_func($callback, $attempt, $context);
        }
    }
}
