<?php

namespace Tests\Modules\Flow;

use App\Modules\Core\Services\PartnerOrders;
use App\Modules\Eligibility\Services\MetricService;
use App\Modules\Flow\Runtime\Engine;
use App\Modules\Flow\Runtime\TickService;
use Database\Seeders\EligibilitySeeder;
use Database\Seeders\FlowSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Modules\Core\CoreTestCase;

/**
 * B 包测试基类：在 A 的 Core 测试基类上（真 PartnerLifecycle + Http::fake 的 billing）灌门槛 / 流程种子，
 * 审核岗配两名成员（901、902），指标换成 FakeMetrics。
 */
abstract class FlowTestCase extends CoreTestCase
{
    protected const CO = 1001;

    protected const OTHER = 1002;

    protected FakeMetrics $metrics;

    protected function setUp(): void
    {
        parent::setUp();
        $this->metrics = new FakeMetrics();
        $this->app->instance(MetricService::class, $this->metrics);
        $this->seed(EligibilitySeeder::class);
        $this->seed(FlowSeeder::class);
        // V2（N1）：旧门槛组与 SW_*_JOIN 流程只在测试夹具里（Tests\Fixtures\LegacyFlowSeeder）
        $this->seed(\Tests\Fixtures\LegacyFlowSeeder::class);
        $post = (int) DB::table('pf_review_posts')->where('code', FlowSeeder::REVIEW_POST)->value('id');
        foreach ([901, 902] as $u) {
            DB::table('pf_review_post_members')->insert(['post_id' => $post, 'user_id' => $u, 'user_name' => '审核'.$u, 'created_at' => now(), 'updated_at' => now()]);
        }
        // 认证服务商门槛全部满足
        foreach ([self::CO, self::OTHER] as $c) {
            $this->metrics->set($c, ['cert_passed' => true, 'login_days_streak' => 40, 'cube_systems' => 3, 'admin_realname' => true]);
        }
    }

    /** 种子里的协议只有名称没有正文（等平台填）；走完整流程的用例当作平台已经填好 */
    protected function fillAgreements(string $content = '<p>测试协议正文</p>'): void
    {
        foreach (DB::table('pf_flow_versions')->get() as $v) {
            $upd = [];
            foreach (['graph_json', 'compiled_json'] as $col) {
                $g = json_decode((string) $v->{$col}, true);
                if (! is_array($g)) {
                    continue;
                }
                foreach ($g['nodes'] ?? [] as $k => $n) {
                    if (! empty($n['config']['agreement'])) {
                        $g['nodes'][$k]['config']['agreement']['content'] = $content;
                    }
                }
                $upd[$col] = json_encode($g, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            DB::table('pf_flow_versions')->where('id', $v->id)->update($upd);
        }
    }

    /** 企业端请求（A 的网关头） */
    protected function co(string $method, string $uri, array $body = [], int $company = self::CO, int $user = 10, string $role = 'super_admin', array $headers = []): TestResponse
    {
        return $this->json($method, '/api/v1/partner/'.ltrim($uri, '/'), $body, $this->gw($company, $user, $role) + $headers);
    }

    protected function adm(string $method, string $uri, array $body = [], int $user = 901, array $headers = []): TestResponse
    {
        return $this->json($method, '/api/v1/partner/admin/flow/'.ltrim($uri, '/'), $body, $this->admin($user) + $headers);
    }

    /** 走 A 的申请入口，返回 [membershipId, 流程实例] */
    protected function apply(string $plan = 'SW_CERT', int $company = self::CO): array
    {
        $r = $this->co('POST', 'memberships', ['role_type_code' => 'SW_SP', 'plan_code' => $plan], $company);
        $r->assertStatus(201);
        $mid = (int) $r->json('data.membership.id');

        return [$mid, DB::table('pf_instances')->where('membership_id', $mid)->first()];
    }

    protected function inst(string $no): object
    {
        return DB::table('pf_instances')->where('instance_no', $no)->first();
    }

    protected function currentRun(string $no): object
    {
        return DB::table('pf_node_runs')->where('id', $this->inst($no)->current_run_id)->first();
    }

    protected function submitCurrent(string $no, array $data, array $headers = []): TestResponse
    {
        $run = $this->currentRun($no);

        return $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/submit", ['data' => $data, 'rev' => (int) $run->rev], self::CO, 10, 'super_admin', $headers);
    }

    protected function profileData(): array
    {
        return ['values' => ['industries' => ['制造业'], 'regions' => '杭州', 'team_size' => 12, 'cases' => '某工厂 MES']];
    }

    protected function filesData(int $v = 1): array
    {
        return ['slots' => ['license' => [['id' => 'f'.$v, 'name' => '执照.pdf']], 'agreement' => [['id' => 'a'.$v, 'name' => '协议.pdf']]]];
    }

    /** 审核：认领当前审核节点的任务并办理 */
    protected function review(string $no, string $action = 'approve', array $extra = [], int $user = 901): TestResponse
    {
        $run = $this->currentRun($no);
        $task = DB::table('pf_tasks')->where('node_run_id', $run->id)->where('status', 'pending')->orderBy('id')->first();
        $this->adm('POST', "tasks/{$task->id}/claim", [], $user)->assertOk();

        return $this->adm('POST', "tasks/{$task->id}/actions", ['action' => $action, 'comment' => $extra['comment'] ?? '意见', 'rev' => (int) $run->rev] + $extra, $user);
    }

    /** 模拟 billing 回调到账（A 转成 billing.order_paid 事件） */
    protected function pay(string $orderNo): void
    {
        app(PartnerOrders::class)->handleCallback(['order_no' => $orderNo, 'status' => 'PAID', 'paid_at' => now()->toDateTimeString()]);
    }

    /** 走完认证入驻到缴费节点，返回实例号 */
    protected function toPayment(): array
    {
        [$mid, $i] = $this->apply();
        $this->submitCurrent($i->instance_no, $this->profileData())->assertOk();
        $this->submitCurrent($i->instance_no, $this->filesData())->assertOk();
        $this->review($i->instance_no)->assertOk();

        return [$mid, $i->instance_no];
    }

    /** 恢复流程：表单 → 自建缴费单（保证金 10000）→ 审核 → 通过 */
    protected function startCustomPayment(): string
    {
        $this->adm('POST', 'flows', ['flow_code' => 'T_LOST', 'name' => '测试丢单号', 'purpose' => 'reactivate'])->assertStatus(201);
        $graph = ['nodes' => [
            ['id' => 'start', 'type' => 'start', 'name' => '开始'],
            ['id' => 'f', 'type' => 'form', 'name' => '原因', 'config' => ['fields' => [['id' => 'r', 'code' => 'r', 'label' => '原因', 'type' => 'input_text', 'required' => true]]]],
            ['id' => 'pay', 'type' => 'payment', 'name' => '缴费', 'config' => ['fee_source' => 'custom', 'items' => [
                ['fee_kind' => 'deposit', 'name' => '保证金', 'wallet_type' => 'DEPOSIT', 'amount' => ['source' => 'fixed', 'cents' => 10000]],
            ]]],
            ['id' => 'rv', 'type' => 'review', 'name' => '审核', 'config' => ['post_code' => 'PARTNER_REVIEW', 'mode' => 'any']],
            ['id' => 'end', 'type' => 'end_pass', 'name' => '通过'],
        ], 'edges' => [
            ['source' => 'start', 'target' => 'f'], ['source' => 'f', 'target' => 'pay'], ['source' => 'pay', 'target' => 'rv', 'port' => 'paid'],
            ['source' => 'rv', 'target' => 'end', 'port' => 'pass'],
        ]];
        $this->adm('PUT', 'flows/T_LOST/draft', ['graph' => $graph])->assertOk();
        $this->adm('POST', 'flows/T_LOST/publish')->assertOk();
        $this->adm('PUT', 'bindings', ['items' => [['role_type_code' => 'SW_SP', 'purpose' => 'reactivate', 'flow_code' => 'T_LOST']]])->assertOk();
        $mid = $this->activeMembership(self::CO);
        DB::table('pt_memberships')->where('id', $mid)->update(['status' => 'SUSPENDED']);
        $no = (string) $this->co('POST', 'flow/applications', ['purpose' => 'reactivate', 'role_type_code' => 'SW_SP', 'membership_id' => $mid])->assertStatus(201)->json('data.instance_no');
        $this->submitCurrent($no, ['values' => ['r' => '恢复']])->assertOk();

        return $no;
    }

    protected function tick(): array
    {
        return app(TickService::class)->tick();
    }

    protected function mstatus(int $mid): string
    {
        return (string) DB::table('pt_memberships')->where('id', $mid)->value('status');
    }

    protected function engine(): Engine
    {
        return app(Engine::class);
    }
}
