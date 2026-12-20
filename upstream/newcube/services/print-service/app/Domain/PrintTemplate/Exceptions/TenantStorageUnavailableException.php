<?php

namespace App\Domain\PrintTemplate\Exceptions;

class TenantStorageUnavailableException extends \RuntimeException
{
    public function __construct(string $message = 'tenant storage unavailable')
    {
        parent::__construct($message);
    }
}
