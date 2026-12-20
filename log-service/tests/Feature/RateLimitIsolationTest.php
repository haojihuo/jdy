<?php

namespace Tests\Feature;

use Tests\TestCase;

/** S06-7：写入口按来源服务、查询按平台员工各算各的。修之前全部共用一个计数（1200 / 120），这里会失败。 */
class RateLimitIsolationTest extends TestCase
{
    public function test_counts_are_separate(): void
    {
        $left = fn ($r): int => (int) $r->headers->get('X-RateLimit-Remaining');
        $row = [['bad' => 1]];
        $this->assertSame(1199, $left($this->ingest($row)));
        $this->assertSame(1199, $left($this->ingest($row, 'billing-service')));
        $this->assertSame(1198, $left($this->ingest($row)));

        $q = fn (int $user) => $left($this->getJson('/api/v1/log/admin/chain', $this->admin($user)));
        $this->assertSame(119, $q(900));
        $this->assertSame(119, $q(901));
        $this->assertSame(118, $q(900));
    }
}
