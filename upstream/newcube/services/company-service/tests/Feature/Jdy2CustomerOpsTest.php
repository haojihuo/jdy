<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（Y2 客户运维动作）：company-service customer-ops 内部接口（暂停 / 恢复企业）。
 * 主库走 phpunit 的 sqlite 内存库（RefreshDatabase）；users-service 的强制下线用 Http::fake。
 */
class Jdy2CustomerOpsTest extends TestCase
{
    use RefreshDatabase;

    private const P = '/api/v1/internal/customer-ops/companies';

    /** @var list<string> */
    private array $revoked = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jdy2_customer_ops.token' => 'ops-token-test',
            'services.internal.token' => 'itok',
            'services.users.base_url' => 'http://users.test',
            'services.rules.url' => '',
            'jdy2.org_guard' => false,
            'jdy2.company_write_guard' => 'off',
        ]);
        Http::fake(['users.test/*' => function ($r) {
            $this->revoked[] = (string) parse_url($r->url(), PHP_URL_PATH);

            return Http::response(['revoked_count' => 3]);
        }]);
        foreach ([[12, 'active'], [13, 'cancelled']] as [$id, $status]) {
            DB::table('companies')->insert([
                'id' => $id, 'name' => '企业'.$id, 'code' => 'C'.$id, 'status' => $status, 'creator_user_id' => 100 + $id,
                'registered_at' => '2026-11-01 08:00:00', 'provision_status' => 'ready', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function h(): array
    {
        // custops 带运维口令；另带服务间口令只为过本服务的全局「先带后验」守卫
        return ['X-Custops-Ops-Token' => 'ops-token-test', 'X-Internal-Service-Token' => 'itok', 'Idempotency-Key' => 'cs-ops-5'];
    }

    private function body(array $extra = []): array
    {
        return $extra + ['reason' => '客户书面申请', 'reason_type' => 'overdue', 'operator_user_id' => 901, 'ops_request_id' => 5];
    }

    public function test_token_required(): void
    {
        $this->postJson(self::P.'/12/suspend', $this->body())->assertStatus(403);
        $this->postJson(self::P.'/12/suspend', $this->body(), ['X-Internal-Service-Token' => 'itok'])->assertStatus(403);
        $this->postJson(self::P.'/12/suspend', $this->body(), ['X-Custops-Ops-Token' => 'wrong', 'X-Internal-Service-Token' => 'itok'])->assertStatus(403);
        config(['jdy2_customer_ops.token' => '']);
        $this->postJson(self::P.'/12/suspend', $this->body(), $this->h())->assertStatus(403);
        $this->assertSame('active', DB::table('companies')->where('id', 12)->value('status'));
        $this->postJson(self::P.'/12/delete', $this->body(), $this->h())->assertStatus(404);
    }

    public function test_suspend_and_restore_are_idempotent_and_logged(): void
    {
        $r = $this->postJson(self::P.'/12/suspend', $this->body(), $this->h())->assertOk()->json('data');
        $this->assertSame(['suspended', false, 3], [$r['company_status'], $r['already'], $r['logged_out_count']]);
        $this->assertSame('suspended', DB::table('companies')->where('id', 12)->value('status'));
        $this->assertSame(['/api/v1/internal/company-sessions/12'], $this->revoked, '强制下线全部成员');
        $log = DB::table('company_status_logs')->where('company_id', 12)->orderByDesc('id')->first();
        $this->assertSame(['active', 'suspended', 'overdue', 901, '平台运维单 #5'], [$log->from_status, $log->to_status, $log->reason_type, (int) $log->operator_id, $log->operator_name]);

        // 重放（上次结果未知）：已是暂停 = 成功，不再写日志
        $this->postJson(self::P.'/12/suspend', $this->body(), $this->h())->assertOk()->assertJsonPath('data.already', true);
        $this->assertSame(1, DB::table('company_status_logs')->where('company_id', 12)->count());

        $this->postJson(self::P.'/12/restore', $this->body(), $this->h())->assertOk()->assertJsonPath('data.company_status', 'active')->assertJsonPath('data.already', false);
        $this->assertSame('active', DB::table('companies')->where('id', 12)->value('status'));
        $this->postJson(self::P.'/12/restore', $this->body(), $this->h())->assertOk()->assertJsonPath('data.already', true);
        $this->assertSame(2, DB::table('company_status_logs')->where('company_id', 12)->count());
    }

    public function test_guards(): void
    {
        $this->postJson(self::P.'/999/suspend', $this->body(), $this->h())->assertStatus(404)->assertJsonPath('code', 'COMPANY_NOT_FOUND');
        // 已注销的企业：不能暂停，也不能在客户中心恢复
        $this->postJson(self::P.'/13/suspend', $this->body(), $this->h())->assertStatus(422)->assertJsonPath('code', 'OPS_COMPANY_CANCELLED');
        $this->postJson(self::P.'/13/restore', $this->body(), $this->h())->assertStatus(422)->assertJsonPath('code', 'OPS_COMPANY_CANCELLED');
        $this->assertSame('cancelled', DB::table('companies')->where('id', 13)->value('status'));
        $this->postJson(self::P.'/12/suspend', ['reason_type' => 'other'], $this->h())->assertStatus(422);
        $this->postJson(self::P.'/12/suspend', $this->body(['reason_type' => 'hack']), $this->h())->assertStatus(422);
    }
}
