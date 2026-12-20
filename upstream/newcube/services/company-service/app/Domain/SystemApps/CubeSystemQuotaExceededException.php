<?php

namespace App\Domain\SystemApps;

/**
 * Thrown when creating a CUBE system app would exceed plan quota max_cube_systems.
 */
class CubeSystemQuotaExceededException extends \RuntimeException
{
    public function __construct(
        public readonly int $used,
        public readonly int $limit,
        string $message
    ) {
        parent::__construct($message);
    }
}
