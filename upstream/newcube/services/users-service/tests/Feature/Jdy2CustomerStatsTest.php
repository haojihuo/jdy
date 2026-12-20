<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（W3 客户统计）：users-service customer-stats（user_companies 只读计数、清单不带手机号 / 姓名）。
 */
class Jdy2CustomerStatsTest extends TestCase
{
    use RefreshDatabase;

    private const P = '/api/v1/internal/customer-stats';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2_customer_stats.stats_token' => 'stok', 'services.internal.token' => 'itok']);
    }

    private function h(): array
    {
        // X3 / E4：custops 带统计口令；另带服务间口令只为过本服务的全局「先带后验」守卫
        return ['X-Customer-Stats-Token' => 'stok', 'X-Internal-Service-Token' => 'itok'];
    }

    private function seedData(): void
    {
        $now = Carbon::now();
        foreach ([1, 2, 3, 4] as $id) {
            DB::table('users')->insert([
                'id' => $id, 'name' => '用户'.$id.'甲', 'email' => "u{$id}@example.test", 'password' => 'x', 'mobile' => '1380000000'.$id,
                'status' => 1, 'last_login_at' => $now->copy()->subDays($id)->toDateTimeString(),
            ]);
        }
        $row = fn (int $uid, int $cid, string $status, int $owner, string $level, ?string $entered) => [
            'user_id' => $uid, 'company_id' => $cid, 'member_status' => $status, 'is_owner' => $owner, 'permission_level' => $level,
            'joined_at' => '2026-11-01 10:00:00', 'last_entered_at' => $entered, 'frozen_reason' => $status === 'frozen' ? '违规外传资料' : null,
        ];
        DB::table('user_companies')->insert([
            $row(1, 7, 'active', 1, 'super_admin', $now->copy()->subDays(1)->toDateTimeString()),
            $row(2, 7, 'active', 0, 'admin', $now->copy()->subDays(40)->toDateTimeString()),
            $row(3, 7, 'frozen', 0, 'employee', null),
            $row(4, 7, 'active', 0, 'super_admin', $now->copy()->subDays(3)->toDateTimeString()),
            $row(1, 8, 'active', 0, 'employee', null),
        ]);
    }

    /** X3 / 契约 23 E4：只认独立统计口令；网关转发时会自动附带的服务间口令、网关口令一律不认 */
    public function test_x3_only_stats_token_is_accepted(): void
    {
        $this->getJson(self::P.'?company_ids=7', ['X-Internal-Service-Token' => 'itok', 'X-Gateway-Internal-Token' => 'itok'])
            ->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::P.'?company_ids=7', ['X-Customer-Stats-Token' => 'itok', 'X-Internal-Service-Token' => 'itok'])->assertStatus(403);
        // 统计口令对了才进到参数校验
        $this->getJson(self::P.'?company_ids=0', $this->h())->assertStatus(422);
        $this->getJson(self::P.'?company_ids=0', ['X-Customer-Stats-Token' => 'stok'])->assertStatus(422);
    }

    public function test_token_required(): void
    {
        $this->getJson(self::P.'?company_ids=7')->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::P.'/7/inventory', ['X-Internal-Service-Token' => 'bad'])->assertStatus(403);
        config(['jdy2_customer_stats.stats_token' => '']);
        $this->getJson(self::P.'?company_ids=7', ['X-Internal-Service-Token' => ''])->assertStatus(403);
    }

    public function test_company_ids_validation(): void
    {
        $this->getJson(self::P, $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::P.'?company_ids=7,x', $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::P.'?company_ids='.implode(',', range(1, 201)), $this->h())->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
    }

    public function test_batch_counts(): void
    {
        $this->seedData();
        $res = $this->getJson(self::P.'?company_ids=7,8,9', $this->h())->assertOk()->assertJsonPath('data.service', 'users');
        $a = $res->json('data.companies.7');
        $this->assertSame([4, 3, 1, 1, 2, 1, 1, [1], [1, 4], 2], [$a['memberships'], $a['members_active'], $a['members_frozen'], $a['owner_user_id'], $a['super_admins'], $a['admins'], $a['employees'], $a['owner_user_ids'], $a['super_admin_user_ids'], $a['entered_30d']]);
        $this->assertStringEndsWith('+08:00', $a['last_entered_at']);
        $this->assertNotNull($a['last_login_at']);
        $b = $res->json('data.companies.8');
        $this->assertSame([1, null, null], [$b['memberships'], $b['owner_user_id'], $b['last_entered_at']]);
        $this->assertSame([0, null, null], [$res->json('data.companies.9.memberships'), $res->json('data.companies.9.owner_user_id'), $res->json('data.companies.9.last_login_at')]);
        foreach (['13800000001', '用户1甲', 'example.test'] as $leak) {
            $this->assertStringNotContainsString($leak, $res->getContent());
        }
    }

    public function test_inventory_without_personal_fields(): void
    {
        $this->seedData();
        $res = $this->getJson(self::P.'/7/inventory', $this->h())->assertOk()->assertJsonCount(4, 'data.members')
            ->assertJsonPath('data.truncated', false)->assertJsonPath('data.summary.memberships', 4);
        $this->assertSame([1, true, 'super_admin', 'active', 1], [$res->json('data.members.0.user_id'), $res->json('data.members.0.is_owner'), $res->json('data.members.0.permission_level'), $res->json('data.members.0.member_status'), $res->json('data.members.0.user_status')]);
        $this->assertNotNull($res->json('data.members.0.last_login_at'));
        foreach (['13800000001', '用户1甲', 'example.test', '违规外传资料', 'mobile', 'email', 'frozen_reason'] as $leak) {
            $this->assertStringNotContainsString($leak, $res->getContent());
        }
        config(['jdy2_customer_stats.inventory_limit' => 2]);
        $this->getJson(self::P.'/7/inventory', $this->h())->assertOk()->assertJsonCount(2, 'data.members')->assertJsonPath('data.truncated', true);
    }
}
