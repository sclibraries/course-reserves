<?php

use app\commands\CourseImportController;
use app\services\CourseResourceImportService;

class Api116B3CourseImportCommand extends CourseImportController
{
    public $capturedOutput = '';
    public $capturedErrors = '';
    public $importService;

    public function stdout($string, $color = null)
    {
        $this->capturedOutput .= $string;
        return strlen($string);
    }

    public function stderr($string, $color = null)
    {
        $this->capturedErrors .= $string;
        return strlen($string);
    }

    protected function createResourceImportService()
    {
        return $this->importService ?: new CourseResourceImportService();
    }
}
