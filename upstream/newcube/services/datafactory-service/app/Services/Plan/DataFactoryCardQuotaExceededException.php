<?php

namespace App\Services\Plan;

/**
 * Thrown when creating/copying a data factory flow would exceed data_factory_cards.
 */
class DataFactoryCardQuotaExceededException extends \RuntimeException
{
    public function __construct(
        public readonly int $used,
        public readonly int $limit,
        string $message
    ) {
        parent::__construct($message);
    }
}
