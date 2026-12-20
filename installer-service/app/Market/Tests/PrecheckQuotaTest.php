<?php

namespace App\Market\Tests;

use App\Market\Support\PlanLimits;

/** 预检数系统要直接数企业库：计费那边没有人上报系统数，它的 used 一直是 0，客户付完钱才发现装不下 */
final class PrecheckQuotaTest extends MarketTestBase
{
    public function test_precheck_counts_the_systems_the_company_really_has(): void
    {
        [, $signed] = $this->release();
        $now = (int) $this->tenants->db(self::TGT)->select('SELECT COUNT(*) AS n FROM system_apps')[0]['n'];
        $this->assertGreaterThan(0, $now);
        $keys = function (int $limit, string $kind) use ($signed): array {
            $this->app->instance(PlanLimits::class, $this->planLimits($limit));
            $r = $this->postJson('/api/v1/internal/installer/market/precheck', ['company_id' => self::TGT, 'package_sha256' => $signed, 'target' => ['kind' => $kind]], $this->h())->assertOk()->json('data');

            return array_column($r['items'], 'msg', 'key');
        };
        $full = $keys($now, 'new_system');
        $this->assertArrayHasKey('quota:max_cube_systems', $full, '名额用完，装之前就要拦');
        $this->assertStringContainsString('现在已有 '.$now.' 个', $full['quota:max_cube_systems']);
        $this->assertArrayNotHasKey('quota:max_cube_systems', $keys($now + 1, 'new_system'), '还剩一个名额，能装');
        $this->assertArrayNotHasKey('quota:max_cube_systems', $keys(-1, 'new_system'), '不限');
    }

    private function planLimits(int $limit): PlanLimits
    {
        $p = new PlanLimits();
        $ent = ['edition_name' => '基础版', 'meters' => ['max_cube_systems' => ['limit' => $limit, 'used' => 0, 'enforce' => true]]];
        (new \ReflectionProperty($p, 'memo'))->setValue($p, [self::TGT => $ent]);

        return $p;
    }
}
