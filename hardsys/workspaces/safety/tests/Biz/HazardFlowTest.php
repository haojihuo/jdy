<?php

namespace Tests\Biz;

use App\Hs\Identity;
use App\Models\Hazard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 安全管理系统业务测试：上报 → 整改 → 复查闭环；数据范围与越权；并发（乐观锁）；幂等。
 * 角色：1 超管；2 管理员；3 安全员（部门 30）；4 车间工（部门 40）；5 车间主任（部门 40）
 */
class HazardFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // 模拟控制面「角色映射」：管理员 all；员工 view/rectify/stats 按部门、report 自己
        $employee = ['hazard.view' => 'dept', 'hazard.report' => 'self', 'hazard.rectify' => 'dept', 'hazard.stats' => 'dept'];
        $this->grant(2, ['hazard.view' => 'all', 'hazard.report' => 'all', 'hazard.rectify' => 'all', 'hazard.review' => 'all', 'hazard.stats' => 'all']);
        $this->grant(3, $employee);
        $this->grant(4, $employee);
        $this->grant(5, $employee);
    }

    private function report(int $by, array $deptIds, array $extra = []): array
    {
        $this->actingAsHs($by, Identity::LEVEL_EMPLOYEE, $deptIds, "用户{$by}");

        return $this->postJson('/api/hazards', ['title' => '配电箱未上锁', 'level' => 'high', 'location' => '一车间东侧'] + $extra)->assertCreated()->json();
    }

    public function test_full_lifecycle_report_rectify_review(): void
    {
        $h = $this->report(4, [40], ['rectifier_id' => 5, 'rectifier_name' => '车间主任', 'rectify_deadline' => now()->addDays(3)->toDateString()]);
        $this->assertMatchesRegularExpression('/^YH\d{8}-0001$/', $h['no']);
        $this->assertSame('reported', $h['status']);
        $this->assertSame(40, $h['dept_id'], '默认落在上报人主部门');
        $this->assertSame('report', $h['logs'][0]['action']);

        // 车间主任看到自己的整改任务
        $this->actingAsHs(5, Identity::LEVEL_EMPLOYEE, [40]);
        $this->getJson('/api/hazards/mine')->assertOk()->assertJsonPath('total', 1);
        $r = $this->postJson("/api/hazards/{$h['id']}/rectify", ['version' => $h['version'], 'rectify_measure' => '已加锁并贴警示标识'])->assertOk();
        $this->assertSame('rectified', $r->json('status'));
        $this->assertSame(2, $r->json('version'));

        // 员工不能复查
        $this->postJson("/api/hazards/{$h['id']}/review", ['version' => 2, 'result' => 'pass'])->assertStatus(403)->assertJsonPath('code', 'HS_PERMISSION_DENIED');

        // 管理员复查不通过 → 退回
        $this->actingAsHs(2, Identity::LEVEL_ADMIN, [10], '管理员');
        $this->getJson('/api/hazards/pending-review')->assertOk()->assertJsonPath('total', 1);
        $r = $this->postJson("/api/hazards/{$h['id']}/review", ['version' => 2, 'result' => 'reject', 'comment' => '标识不清'])->assertOk();
        $this->assertSame('rejected', $r->json('status'));

        // 再整改 → 复查通过 → 闭环
        $this->actingAsHs(5, Identity::LEVEL_EMPLOYEE, [40]);
        $r = $this->postJson("/api/hazards/{$h['id']}/rectify", ['version' => 3, 'rectify_measure' => '重新贴标识'])->assertOk();
        $this->actingAsHs(1, Identity::LEVEL_SUPER, [], '超管');
        $r = $this->postJson("/api/hazards/{$h['id']}/review", ['version' => $r->json('version'), 'result' => 'pass'])->assertOk();
        $this->assertSame('reviewed', $r->json('status'));
        $this->assertSame(['report', 'rectify', 'review_reject', 'rectify', 'review_pass'], array_column($r->json('logs'), 'action'));

        // 闭环后不能再改
        $this->actingAsHs(4, Identity::LEVEL_EMPLOYEE, [40]);
        $this->putJson("/api/hazards/{$h['id']}", ['version' => 5, 'title' => 'x'])->assertStatus(422);

        $this->assertSame(['hazard.report', 'hazard.rectify', 'hazard.review', 'hazard.rectify', 'hazard.review'], DB::table('hs_audit_logs')->orderBy('id')->pluck('action')->all());
    }

    public function test_data_scope_isolates_departments_and_blocks_cross_dept_access(): void
    {
        $a = $this->report(4, [40]);           // 一车间
        $b = $this->report(3, [30]);           // 安环部

        $this->actingAsHs(4, Identity::LEVEL_EMPLOYEE, [40]);
        $this->getJson('/api/hazards')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $a['id']);
        $this->getJson("/api/hazards/{$b['id']}")->assertStatus(403);
        $this->postJson("/api/hazards/{$b['id']}/rectify", ['version' => 1, 'rectify_measure' => 'x'])->assertStatus(403);
        $this->putJson("/api/hazards/{$b['id']}", ['version' => 1, 'title' => 'hack'])->assertStatus(403);

        // 同部门同事可见、可整改（rectify 范围 dept），但不能改别人上报的内容（report 范围 self）
        $this->actingAsHs(5, Identity::LEVEL_EMPLOYEE, [40]);
        $this->getJson("/api/hazards/{$a['id']}")->assertOk();
        $this->putJson("/api/hazards/{$a['id']}", ['version' => 1, 'title' => 'hack'])->assertStatus(403);

        // 管理员全可见
        $this->actingAsHs(2, Identity::LEVEL_ADMIN, [10]);
        $this->getJson('/api/hazards')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/api/hazards?dept_id=30')->assertOk()->assertJsonPath('total', 1);

        // 没有任何映射的人：403，且不泄露数据
        $this->actingAsHs(9, Identity::LEVEL_EMPLOYEE, [40]);
        $this->getJson('/api/hazards')->assertStatus(403);
        $this->getJson("/api/hazards/{$a['id']}")->assertStatus(403);
    }

    public function test_concurrent_edit_and_double_submit_are_safe(): void
    {
        $h = $this->report(4, [40], ['rectifier_id' => 4]);
        $this->actingAsHs(4, Identity::LEVEL_EMPLOYEE, [40]);

        // 两个人（同一人两个标签页）基于 version=1 同时改
        $this->putJson("/api/hazards/{$h['id']}", ['version' => 1, 'title' => '甲改的'])->assertOk();
        $this->putJson("/api/hazards/{$h['id']}", ['version' => 1, 'title' => '乙改的'])->assertStatus(409)->assertJsonPath('code', 'HS_CONFLICT');
        $this->assertSame('甲改的', Hazard::query()->find($h['id'])->title);

        // 整改双击：幂等键一样 → 回放，不产生两条日志
        $k = ['Idempotency-Key' => 'rect-1'];
        $this->withHeaders($k)->postJson("/api/hazards/{$h['id']}/rectify", ['version' => 2, 'rectify_measure' => '完成'])->assertOk();
        $this->withHeaders($k)->postJson("/api/hazards/{$h['id']}/rectify", ['version' => 2, 'rectify_measure' => '完成'])->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(1, DB::table('hazard_logs')->where('action', 'rectify')->count());

        // 上报双击
        $k2 = ['Idempotency-Key' => 'rep-1'];
        $this->withHeaders($k2)->postJson('/api/hazards', ['title' => 'A', 'level' => 'low'])->assertCreated();
        $this->withHeaders($k2)->postJson('/api/hazards', ['title' => 'A', 'level' => 'low'])->assertCreated();
        $this->assertSame(2, Hazard::query()->count());
    }

    public function test_validation_and_stats(): void
    {
        $this->actingAsHs(4, Identity::LEVEL_EMPLOYEE, [40]);
        $this->postJson('/api/hazards', ['title' => '', 'level' => 'extreme'])->assertStatus(422)->assertJsonPath('code', 'HS_INVALID')->assertJsonStructure(['errors' => ['title', 'level']]);

        $this->report(4, [40], ['rectify_deadline' => now()->subDay()->toDateString()]);   // 过期
        $this->report(4, [40], ['level' => 'low']);
        $this->report(3, [30]);

        $this->actingAsHs(4, Identity::LEVEL_EMPLOYEE, [40]);
        $s = $this->getJson('/api/stats/overview')->assertOk()->json();
        $this->assertSame(2, $s['total'], '员工只统计本部门');
        $this->assertSame(1, $s['overdue']);
        $this->assertSame('dept', $s['scope']);
        $this->getJson('/api/hazards?overdue=1')->assertOk()->assertJsonPath('total', 1);

        $this->actingAsHs(2, Identity::LEVEL_ADMIN, [10]);
        $s = $this->getJson('/api/stats/overview')->assertOk()->json();
        $this->assertSame(3, $s['total']);
        $this->assertSame(2, count($s['by_dept']));
        $this->assertSame(0.0, (float) $s['close_rate']);
    }
}
