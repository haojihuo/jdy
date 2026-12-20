<?php

namespace Tests\Unit;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use PHPUnit\Framework\TestCase;

class ApprovalRuntimeSchemaTest extends TestCase
{
    public function test_normalize_system_ids_merges_single_and_csv(): void
    {
        $this->assertSame(
            [1, 2, 6],
            ApprovalRuntimeSchema::normalizeSystemIds('6,2,2', 1)
        );
    }

    public function test_normalize_system_ids_accepts_array_and_drops_invalid(): void
    {
        $this->assertSame(
            [3, 8],
            ApprovalRuntimeSchema::normalizeSystemIds(['8', 0, '3', -1], 0)
        );
    }

    public function test_normalize_system_ids_empty_when_nothing_valid(): void
    {
        $this->assertSame([], ApprovalRuntimeSchema::normalizeSystemIds(null, 0));
        $this->assertSame([], ApprovalRuntimeSchema::normalizeSystemIds('', 0));
    }
}
