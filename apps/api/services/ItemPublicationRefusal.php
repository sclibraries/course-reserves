<?php

namespace app\services;

class ItemPublicationRefusal extends \RuntimeException
{
    public $status;
    public $body;

    public function __construct($status, array $body)
    {
        $this->status = (int)$status;
        $this->body = $body;
        parent::__construct($body['error_code'] ?? 'publication_refused');
    }
}
