<?php

namespace App\Domain\PrintTemplate\Exceptions;

class PrintTemplateNotFoundException extends \RuntimeException
{
    public function __construct(string $message = 'template not found')
    {
        parent::__construct($message);
    }
}
