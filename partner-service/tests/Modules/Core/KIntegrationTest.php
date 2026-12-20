<?php

namespace Tests\Modules\Core;

use App\Modules\Score\Services\RelationSignals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * K 包（集成修复）：J 要的身份字段、违约账单与 E 对齐、活跃打点转关联信号。
 */
class KIntegrationTest extends CoreTestCase
{
    public function test_me_and_memberships_carry_pending_order_and_current_flow_instance(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $m = $this->getJson('/api/v1/partner/me', $this->gw(100))->assertOk()->json('data.memberships.0');
        $this->assertArrayHasKey('pending_order_no', $m);
        $this->assertNull($m['pending_order_no']);
        $this->assertNull($m['current_flow_instance_no']);

        // 自动续费扣款失败时系统建的续费单（PENDING）+ 进行中的续费流程
        DB::table('pt_billing_orders')->insert(['request_no' => 'PTR-K-1', 'order_no' => 'BO900001', 'company_id' => 100, 'type' => 'PARTNER_FEE', 'sub_type' => 'RENEW',
            'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => (string) $mid, 'amount_cents' => 980000, 'status' => 'PENDING', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pt_billing_orders')->insert(['request_no' => 'PTR-K-0', 'order_no' => 'BO900000', 'company_id' => 100, 'type' => 'PARTNER_FEE', 'sub_type' => 'RENEW',
            'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => (string) $mid, 'amount_cents' => 980000, 'status' => 'CLOSED', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pf_instances')->insert(['instance_no' => 'PF-K-1', 'company_id' => 100, 'membership_id' => $mid, 'role_type_code' => 'SW_SP', 'purpose' => 'renew',
            'flow_code' => 'RENEW_DEFAULT', 'flow_version' => 1, 'compiled_snapshot' => '{}', 'status' => 'running', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pf_instances')->insert(['instance_no' => 'PF-K-0', 'company_id' => 100, 'membership_id' => $mid, 'role_type_code' => 'SW_SP', 'purpose' => 'onboard',
            'flow_code' => 'SW_CERT_JOIN', 'flow_version' => 1, 'compiled_snapshot' => '{}', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);

        $m = $this->getJson('/api/v1/partner/me', $this->gw(100))->assertOk()->json('data.memberships.0');
        $this->assertSame('BO900001', $m['pending_order_no']);
        $this->assertSame('PF-K-1', $m['current_flow_instance_no']);
        $this->getJson('/api/v1/partner/memberships', $this->gw(100))->assertOk()->assertJsonPath('data.items.0.pending_order_no', 'BO900001');
        $this->getJson('/api/v1/partner/memberships/'.$mid, $this->gw(100))->assertOk()->assertJsonPath('data.membership.current_flow_instance_no', 'PF-K-1');
        // 别家企业看不到
        $this->getJson('/api/v1/partner/memberships/'.$mid, $this->gw(200))->assertStatus(404);
    }

    public function test_penalties_use_e_bill_no_and_merge_billing_receivable(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $sid = $this->subjectId($mid);
        DB::table('ps_penalty_bills')->insert([
            ['bill_no' => 'PB20261208001', 'subject_id' => $sid, 'membership_id' => $mid, 'company_id' => 100, 'amount_cents' => 50000, 'violation_type' => 'SLA',
                'description' => '超期交付', 'status' => 'FROZEN', 'billing_no' => 'PN0001', 'frozen_cents' => 50000, 'appeal_due_at' => now()->addDays(7), 'created_by' => 900, 'created_at' => now(), 'updated_at' => now()],
            ['bill_no' => 'PB20261208002', 'subject_id' => $sid, 'membership_id' => $mid, 'company_id' => 100, 'amount_cents' => 1000, 'violation_type' => 'X',
                'description' => '待复核的不给伙伴看', 'status' => 'PENDING_REVIEW', 'billing_no' => null, 'frozen_cents' => 0, 'appeal_due_at' => null, 'created_by' => 900, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->billingHook = function (string $method, string $path) {
            if ($method === 'GET' && str_ends_with($path, '/receivables')) {
                return Http::response(['code' => 'OK', 'data' => ['items' => [
                    ['order_no' => 'PN0001', 'type' => 'PENALTY', 'status' => 'FROZEN', 'title' => '违约金', 'amount_cents' => 50000, 'due_cents' => 0],
                    ['order_no' => 'PN0099', 'type' => 'PENALTY', 'status' => 'EXECUTED', 'title' => '历史违约金', 'amount_cents' => 2000, 'due_cents' => 2000],
                    ['order_no' => 'BO1', 'type' => 'PARTNER_FEE', 'status' => 'PENDING', 'amount_cents' => 1],
                ]]]);
            }

            return null;
        };
        $items = $this->getJson('/api/v1/partner/wallets/penalties', $this->gw(100))->assertOk()->json('data.items');
        $this->assertCount(2, $items);
        $this->assertSame('PB20261208001', $items[0]['bill_no']);
        $this->assertSame('PB20261208001', $items[0]['penalty_no']);
        $this->assertSame('PN0001', $items[0]['order_no']);
        $this->assertSame('FROZEN', $items[0]['billing_status']);
        $this->assertSame('超期交付', $items[0]['reason']);
        $this->assertStringContainsString('penalty=PB20261208001', $items[0]['appeal_link']);
        $this->assertNull($items[1]['bill_no'], 'billing 有、E 没有的违约单原样给出，无申诉入口');
        $this->assertSame(2000, $items[1]['unpaid_cents']);

        // 平台伙伴详情同一视图
        $d = $this->getJson('/api/v1/partner/admin/subjects/'.$sid, $this->admin())->assertOk()->json('data.penalties');
        $this->assertSame('PB20261208001', $d[0]['bill_no']);
    }

    public function test_activity_forwards_hashed_signals_to_score_relations(): void
    {
        $h = hash('sha256', 'x');
        $this->postJson('/api/v1/internal/partner/activity', ['company_id' => 100, 'user_id' => 5, 'ip_hash' => $h, 'ua_hash' => hash('sha256', 'y')], $this->internal(100, 'gateway'))
            ->assertOk()->assertJsonPath('data.signals', 2);
        $this->assertSame(['DEVICE', 'IP'], DB::table('ps_fingerprints')->where('company_id', 100)->orderBy('kind')->pluck('kind')->all());
        // 重放幂等（同企业同种同哈希同天只一条）
        $this->postJson('/api/v1/internal/partner/activity', ['company_id' => 100, 'user_id' => 6, 'ip_hash' => $h], $this->internal(100, 'gateway'))->assertOk();
        $this->assertSame(2, DB::table('ps_fingerprints')->where('company_id', 100)->count());
        // 明文不收
        $this->postJson('/api/v1/internal/partner/activity', ['company_id' => 100, 'user_id' => 5, 'ip_hash' => '203.0.113.9'], $this->internal(100, 'gateway'))->assertStatus(422);
        // 没有口令 403
        $this->postJson('/api/v1/internal/partner/activity', ['company_id' => 100, 'user_id' => 5, 'ip_hash' => $h])->assertStatus(403);
    }

    public function test_relation_signals_from_cert_profile_are_salted_hashes(): void
    {
        config(['partner.signal_salt' => 's1']);
        $svc = app(RelationSignals::class);
        $sig = $svc->signalsOf((object) ['credit_code' => ' 91110000abcdefgh1x ', 'legal_representative' => '张 三', 'legal_phone' => '+86 138-0013-8000'], '联系人李四 13900139000');
        $kinds = array_column($sig, 0);
        $this->assertSame(['CREDIT_CODE', 'LEGAL_PERSON', 'PHONE', 'PHONE'], $kinds);
        $this->assertSame('91110000ABCDEFGH1X', $sig[0][1]);
        $this->assertSame('张三|13800138000', $sig[1][1]);
        // 只有姓名没有手机号不算法人信号
        $this->assertSame([], array_filter($svc->signalsOf((object) ['credit_code' => '', 'legal_representative' => '张三', 'legal_phone' => ''], null), fn ($x) => $x[0] === 'LEGAL_PERSON'));
        $this->assertSame(hash('sha256', 's1|PHONE|13800138000'), $svc->hash('PHONE', '13800138000'));
        // 只读库没配：跳过
        config(['partner.ro_enabled' => false]);
        $this->assertSame('ro_not_configured', $svc->collect()['skipped']);
    }
}
