<?php

namespace Tests\Feature\Pm;

use App\Models\HsPmSession;
use App\Models\HsQuestion;
use App\Models\HsRequirement;
use App\Pm\Agent\QuestionGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuestionGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakeWorld::install();   // 审稿人（第二意见）全 keep
    }

    public function test_same_checklist_key_is_asked_only_once(): void
    {
        $s = HsPmSession::query()->create(['system_id' => 1, 'company_id' => 1, 'status' => 'thinking', 'phase' => 'requirements', 'brief' => '安全管理系统', 'stats' => [], 'budget' => [], 'started_at' => now()]);
        $req = HsRequirement::query()->create(['session_id' => $s->id, 'version' => 1, 'items' => [], 'completeness' => 0, 'checklist' => [
            ['key' => 'goal.scope', 'label' => '范围', 'category' => 'goal', 'weight' => 5, 'confidence' => 0.2],
            ['key' => 'org.roles', 'label' => '角色', 'category' => 'roles', 'weight' => 4, 'confidence' => 0.3],
            ['key' => 'org.data_scope', 'label' => '数据范围', 'category' => 'roles', 'weight' => 3, 'confidence' => 0.1],
            ['key' => 'nfr.done', 'label' => '已确认', 'category' => 'nfr', 'weight' => 3, 'confidence' => 0.97],
        ]]);
        // 第 1 轮已经问了 goal.scope（还没答）、org.roles（被跳过）
        HsQuestion::query()->create(['session_id' => $s->id, 'checklist_key' => 'goal.scope', 'question' => '第一版先做哪些功能？边界划到哪里？', 'why' => 'x', 'status' => 'pending', 'round' => 1]);
        HsQuestion::query()->create(['session_id' => $s->id, 'checklist_key' => 'org.roles', 'question' => '要设哪几类角色？', 'why' => 'x', 'status' => 'skipped', 'round' => 1]);

        $r = app(QuestionGate::class)->filter($s, [
            ['checklist_key' => 'goal.scope', 'question' => '第一版的边界划到哪里？先上哪些功能，哪些放到二期？', 'why' => '范围决定工期'],   // 同 key、pending → 重复
            ['checklist_key' => 'org.roles', 'question' => '隐患流程里有哪些角色参与？', 'why' => '谁检查谁签字'],                      // 同 key 但上轮被 skipped → 允许再问
            ['checklist_key' => 'org.data_scope', 'question' => '各角色能看哪些数据？', 'why' => '数据敏感'],
            ['checklist_key' => 'org.data_scope', 'question' => '隐患受理集中在安全科还是各部门？', 'why' => '数据敏感'],              // 同批同 key → 只留第一个
            ['checklist_key' => 'nfr.done', 'question' => '并发多少？', 'why' => 'x'],                                                 // 已确认 ≥0.95 → 丢
            ['checklist_key' => 'org.roles', 'question' => '没有理由的问题', 'why' => ''],                                             // 没 why → 丢
        ], $req);

        $keys = array_column($r['kept'], 'checklist_key');
        $this->assertSame(['org.roles', 'org.data_scope'], $keys, '权重高置信低的在前；goal.scope 重复、data_scope 只留一个');
        $this->assertSame('各角色能看哪些数据？', $r['kept'][1]['question']);
        $reasons = array_column($r['dropped'], 'reason');
        $this->assertSame(2, count(array_filter($reasons, fn (string $x): bool => str_contains($x, '重复'))));
        $this->assertContains('该检查项已经确认过', $reasons);
        $this->assertContains('没有说明为什么问', $reasons);
    }
}
