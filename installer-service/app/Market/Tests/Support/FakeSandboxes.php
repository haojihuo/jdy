<?php

namespace App\Market\Tests\Support;

use App\Market\Support\SandboxRegistry;

/** 沙箱登记表替身 */
final class FakeSandboxes extends SandboxRegistry
{
    /** @var array<int, true> */
    public array $registered = [];

    public int $next = 9000;

    /** @var list<int> */
    public array $destroyed = [];

    public function isSandbox(int $companyId): bool
    {
        return isset($this->registered[$companyId]);
    }

    public function create(int $originCompanyId, int $reviewRef): int
    {
        $id = ++$this->next;
        $this->registered[$id] = true;

        return $id;
    }

    public function destroy(int $sandboxCompanyId): void
    {
        unset($this->registered[$sandboxCompanyId]);
        $this->destroyed[] = $sandboxCompanyId;
    }
}
