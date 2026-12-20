<?php

namespace Tests\Feature;

use App\Docgen\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\FakePlatform;
use Tests\TestCase;

/**
 * XL：没成的自动生成、回写、跟随更新的「重试」也是改动，和改规则同一个口径（BuildGate）。
 * 旧代码只看是不是企业管理员：只管系统 4、或者没有维护权限的管理员，也能按编号重试牵涉系统 5 的规则。
 * 人和 BuildScopeTest 一样：1 超级管理员；5 维护权 + 只管 4；6 管 4 但没有维护权；7 维护权 + 管 4、5。
 */
class RetryScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $p = new FakePlatform;
        $p->systems = [4, 5];
        $p->levels[1] += [5 => 'admin', 6 => 'admin', 7 => 'admin'];
        $p->maintain[1] = [5 => 'edit', 6 => 'none', 7 => 'edit'];
        $p->designable[1] = [5 => [4], 6 => [4], 7 => [4, 5]];
        $p->install();
    }

    private function api(string $uri, int $user): TestResponse
    {
        return $this->json('POST', '/api/v1/docgen'.$uri, [], [
            'X-Docgen-Gateway-Token' => FakePlatform::TOKEN, 'X-Company-Id' => '1', 'X-User-Id' => (string) $user,
        ]);
    }

    /** @return array{0: int, 1: int, 2: int} 三条没成的记录 */
    private function failed(): array
    {
        $rule = (int) $this->json('POST', '/api/v1/docgen/rules', FakePlatform::ruleInput(['target_system_id' => 5]), [
            'X-Docgen-Gateway-Token' => FakePlatform::TOKEN, 'X-Company-Id' => '1', 'X-User-Id' => '1',
        ])->assertCreated()->json('rule.id');
        $now = now();
        $base = ['company_id' => 1, 'rule_id' => $rule, 'status' => 'failed', 'reason' => 'x', 'created_at' => $now, 'updated_at' => $now];

        return [
            (int) DB::table('dg_triggers')->insertGetId($base + ['source_system_id' => 4, 'source_column_id' => 188, 'instance_id' => 9, 'source_record_id' => str_repeat('a', 24), 'flow_status' => 'approved']),
            (int) DB::table('dg_writebacks')->insertGetId($base + ['wb_key' => 'w1', 'event' => 'generated', 'dst_system_id' => 5, 'dst_column_id' => 185, 'dst_record_id' => str_repeat('b', 24)]),
            (int) DB::table('dg_follows')->insertGetId($base + ['dst_system_id' => 5, 'dst_column_id' => 185, 'dst_record_id' => str_repeat('b', 24)]),
        ];
    }

    private function statuses(array $ids): array
    {
        return [DB::table('dg_triggers')->where('id', $ids[0])->value('status'), DB::table('dg_writebacks')->where('id', $ids[1])->value('status'), DB::table('dg_follows')->where('id', $ids[2])->value('status')];
    }

    public function test_retry_needs_maintain_and_every_system_in_scope(): void
    {
        $ids = $this->failed();
        $paths = ["/triggers/{$ids[0]}/retry", "/writebacks/{$ids[1]}/retry", "/follows/{$ids[2]}/retry"];
        foreach ([5 => 'DOCGEN_OUT_OF_SCOPE', 6 => 'DOCGEN_NO_MAINTAIN', 2 => 'DOCGEN_ADMIN_ONLY'] as $user => $code) {
            foreach ($paths as $p) {
                $this->api($p, $user)->assertStatus(403)->assertJsonPath('code', $code);
            }
        }
        $this->assertSame(['failed', 'failed', 'failed'], $this->statuses($ids));
        foreach ($paths as $p) {
            $this->api($p, 7)->assertOk();
        }
        $this->assertSame(['pending', 'pending', 'pending'], $this->statuses($ids));
    }

    public function test_retry_of_another_companys_record_is_not_found(): void
    {
        $ids = $this->failed();
        DB::table('dg_triggers')->where('id', $ids[0])->update(['company_id' => 2]);
        app(CompanyContext::class)->set(1);
        $this->api("/triggers/{$ids[0]}/retry", 1)->assertStatus(404);
    }
}
