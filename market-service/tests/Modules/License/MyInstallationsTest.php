<?php

namespace Tests\Modules\License;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** MKI（MF1 §4）：my/installations 合并 installer 实例上的 bindings / upgraded_at / rollback_until；installer 挂了列表照常；只看本企业 */
class MyInstallationsTest extends TestCase
{
    private function row(string $iid, int $company): void
    {
        DB::table('lic_installations')->insert(['installation_id' => $iid, 'license_id' => 1, 'company_id' => $company, 'product_id' => 1, 'state' => 'ACTIVE',
            'system_ids' => '[3]', 'mode' => 'COPY', 'installed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_merges_installer_brief(): void
    {
        Http::fake(['*' => Http::response(['code' => 'OK', 'data' => ['items' => [
            ['installation_id' => '7', 'bindings' => ['role:a' => [['id' => 1, 'name' => '甲']], 'dept:d1' => [501]], 'upgraded_at' => '2026-12-01 10:00:00',
                'rollback_until' => '2026-12-08 10:00:00', 'todo' => [['kind' => 'dept', 'key' => 'dept:d2', 'title' => '补部门']]],
        ]]])]);
        $this->row('7', 5);
        $this->row('8', 5);
        $this->row('9', 6);

        $items = $this->getJson('/api/v1/market/my/installations', $this->gw(5))->assertOk()->json('data.items');
        $this->assertCount(2, $items);
        $by = array_column($items, null, 'installation_id');
        $this->assertSame([501], $by['7']['bindings']['dept:d1']);
        $this->assertSame('2026-12-08 10:00:00', $by['7']['rollback_until']);
        $this->assertSame('2026-12-01 10:00:00', $by['7']['upgraded_at']);
        $this->assertCount(1, $by['7']['todo']);
        $this->assertSame([], $by['8']['bindings']);
        $this->assertNull($by['8']['rollback_until']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/installations?company_id=5'));
    }

    public function test_installer_down_still_lists(): void
    {
        Http::fake(['*' => Http::response(['code' => 'UPSTREAM', 'message' => 'x'], 502)]);
        $this->row('7', 5);
        $items = $this->getJson('/api/v1/market/my/installations', $this->gw(5))->assertOk()->json('data.items');
        $this->assertCount(1, $items);
        $this->assertNull($items[0]['rollback_until']);
        $this->assertSame([], $items[0]['bindings']);
    }
}
