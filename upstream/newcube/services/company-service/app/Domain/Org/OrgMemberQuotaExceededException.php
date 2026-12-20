<?php

namespace App\Domain\Org;

/**
 * Thrown when assigning a permission_level would exceed the company's plan seat quota.
 */
class OrgMemberQuotaExceededException extends \RuntimeException
{
    public function __construct(
        public readonly string $role,
        public readonly int $used,
        public readonly int $limit,
        string $message
    ) {
        parent::__construct($message);
    }
}
