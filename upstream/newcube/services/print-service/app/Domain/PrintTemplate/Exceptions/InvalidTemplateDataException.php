<?php

namespace App\Domain\PrintTemplate\Exceptions;

class InvalidTemplateDataException extends \RuntimeException
{
    public function __construct(string $message = 'invalid template data')
    {
        parent::__construct($message);
    }
}
