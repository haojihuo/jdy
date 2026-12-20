<?php

namespace Tests\Feature\Pm;

use App\Models\HsPlan;
use App\Models\HsPmSession;
use App\Models\HsQuestion;
use App\Models\HsRequirement;
use App\Models\HsResearchCard;
use App\Models\HsSearchLog;
use App\Models\HsSource;
use App\Models\HsSystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 第 2 批端到端（队列 sync、外网全假）：一句话 → 研究 → 报告 → 提问 → 回答 → 计划书 → 手改冲突 → 批准。
 */
class PmWorkbenchTest extends TestCase
{
    use RefreshDatabase;

    private FakeWorld $world;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'sync']);
        $this->world = FakeWorld::install();
    }

    /** @return array<string, string> */
    private function ctx(int $userId = 1): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => (string) $userId, 'X-User-Name' => rawurlencode('超管')];
    }

    private function system(): HsSystem
    {
        return HsSystem::query()->create(['company_id' => 7, 'slug' => 'safety', 'name' => '安全管理系统', 'status' => 'draft', 'visibility' => ['all' => true], 'manifest' => []]);
    }

    private const BRIEF = '我要一个安全管理系统，按 GB/T 33000 做，能上报隐患、整改、复查、统计';

    public function test_full_loop_from_brief_to_approved_plan(): void
    {
        $sys = $this->system();
        $base = "/api/v1/hardsys/systems/{$sys->id}";

        // 1. 开始：同步跑完 研究 → 报告 → agent 第一步（提问）
        $this->postJson("{$base}/pm/start", ['brief' => self::BRIEF], $this->ctx())->assertCreated();
        $s = HsPmSession::query()->firstOrFail();
        $this->assertSame('asking', $s->status);
        $this->assertSame('safety', $s->domain);
        $stats = $s->statsArray();
        $this->assertSame(1, HsResearchCard::query()->where('kind', 'standard')->count(), '同一标准号只建一张卡');
        $this->assertSame('GB/T 33000-2016', HsResearchCard::query()->where('kind', 'standard')->value('term'));
        $this->assertSame(1, $stats['standards']);
        $this->assertSame(['简道云安全管理', '赛为安全', '优特安', '安环家'], HsResearchCard::query()->where('kind', 'competitor')->orderBy('id')->pluck('term')->all(), '竞品不足 3 家时补到 ≥3 家且去重');
        $this->assertGreaterThanOrEqual(1, $stats['competitors'], '第二张卡也应能读到与第一张卡重叠的来源');
        $this->assertGreaterThanOrEqual(1, $stats['practices']);
        $this->assertGreaterThan(0, $stats['sources']);
        $this->assertGreaterThan(0, $stats['searches']);
        $this->assertGreaterThan(0, $stats['prompt_tokens']);

        // 研究卡：标准卡有结论；编造的引用（原文没有）被丢弃
        $card = HsResearchCard::query()->where('kind', 'standard')->firstOrFail();
        $this->assertSame('done', $card->status);
        $claims = array_column((array) $card->findings, 'claim');
        $this->assertContains('5.5.2 要求隐患分级为一般和重大 → 隐患等级字段', $claims);
        $this->assertNotContains('编造的条款', $claims);
        $this->assertTrue(collect($card->findings)->contains(fn (array $f): bool => (bool) ($f['verified'] ?? false)), '官方来源应视为已互证');

        // 抓回的页面已清洗：脚本与注入句式不进库
        $src = HsSource::query()->where('url', 'like', '%openstd.samr.gov.cn%')->firstOrFail();
        $this->assertSame('official', $src->grade);
        $this->assertStringNotContainsString('<script>', (string) $src->content);
        $this->assertStringNotContainsString('忽略以上指令', (string) $src->content);
        // 论坛来源可以被粗筛，但精读只取分级最高的 3 篇，所以不会成为研究结论的依据
        $forumIds = HsSource::query()->where('host', 'tieba.baidu.com')->pluck('id')->all();
        $this->assertNotEmpty($forumIds);
        foreach ((array) $card->findings as $f) {
            $this->assertEmpty(array_intersect($forumIds, (array) ($f['source_ids'] ?? [])), '论坛来源不应成为结论依据');
        }

        // 搜索词日志：出现过客户数据的那条被剔除，日志里不含企业名 / 人名
        $logs = HsSearchLog::query()->get();
        $this->assertGreaterThan(0, $logs->count());
        foreach ($logs as $l) {
            $this->assertStringNotContainsString('无限测试企业', $l->query);
            $this->assertStringNotContainsString('张三丰', $l->query);
        }
        $this->assertTrue($logs->contains(fn (HsSearchLog $l): bool => (bool) $l->scrubbed), '主脑带了公司名的搜索应被标记 scrubbed');
        foreach ($this->world->searchQueries as $q) {
            $this->assertStringNotContainsString('无限测试企业', $q);
            $this->assertStringNotContainsString('张三丰', $q);
        }

        // 研究报告 + 检查表扩充
        $this->assertSame([1, 2, 3], $this->world->reportParts, '研究报告分三段写：标准 / 竞品 / 行业要点');
        $report = $this->getJson("{$base}/pm/report", $this->ctx())->assertOk()
            ->assertJsonPath('report.version', 1)
            ->assertJsonPath('report.data.standards.0.term', 'GB/T 33000-2016')
            ->assertJsonPath('report.data.competitors.0.name', '简道云')
            ->assertJsonPath('report.data.matrix.rows.0.cells.0', '有 [S2]')
            ->assertJsonPath('report.data.adopt.0.id', 'A-01')
            ->json('report');
        foreach (['## 1. 标准解读', '## 2. 竞品功能矩阵', '## 3. 行业要点', '## 4. 建议采纳清单', '## 5. 未证实事项'] as $h) {
            $this->assertStringContainsString($h, $report['markdown'], '三段拼成固定五节');
        }
        $this->assertSame([], $report['review']['unknown_refs'] ?? null, '分段写后 S# 仍对得上全局来源表');
        $req = HsRequirement::query()->where('session_id', $s->id)->orderByDesc('version')->firstOrFail();
        $this->assertContains('research.hazard_level', array_column($req->checklist, 'key'));

        // 问题门：3 个候选只留 1 个（已答的 entity.core、无依据的 nope.key 被丢）
        $qs = HsQuestion::query()->where('session_id', $s->id)->get();
        $this->assertCount(1, $qs);
        $q = $qs->first();
        $this->assertSame('org.data_scope', $q->checklist_key);
        $this->assertStringContainsString('GB/T 33000', $q->why);
        $this->assertSame('dept', $q->recommended);

        // 事件流可轮询：有 status / stats / message / card
        $ev = $this->getJson("{$base}/pm/events?after=0", $this->ctx())->assertOk()->assertJsonPath('status', 'asking')->json();
        $types = array_unique(array_column($ev['items'], 'type'));
        foreach (['status', 'stats', 'message', 'research', 'report', 'log'] as $t) {
            $this->assertContains($t, $types);
        }
        $this->assertTrue(collect($ev['items'])->contains(fn (array $e): bool => $e['type'] === 'message' && ($e['payload']['role'] ?? '') === 'card'), '应有阶段卡片');
        $this->assertSame('asking', collect($ev['items'])->where('type', 'status')->last()['payload']['status']);
        $this->assertGreaterThan(0, $ev['last_event_id']);
        $this->getJson("{$base}/pm/events?after={$ev['last_event_id']}", $this->ctx())->assertOk()->assertJsonCount(0, 'items');

        // 对话流里：问题消息带 why / options / status
        $msgs = $this->getJson("{$base}/pm/messages", $this->ctx())->assertOk()->json('items');
        $qm = collect($msgs)->firstWhere('kind', 'question');
        $this->assertNotNull($qm);
        $this->assertSame('pending', $qm['meta']['status']);
        $this->assertNotEmpty($qm['meta']['why']);

        // 忙碌保护：asking 不算忙，可以 start 新会话；但这里先回答
        $this->getJson("{$base}/pm", $this->ctx())->assertOk()->assertJsonPath('pending_questions', 1)->assertJsonPath('session.status', 'asking');

        // 2. 回答 → agent 第二步：全部确认 → finish → 计划书
        $this->postJson("{$base}/pm/answer", ['question_id' => $q->id, 'answer' => '本部门'], $this->ctx())->assertOk();
        $s->refresh();
        $this->assertSame('plan_ready', $s->status);
        $this->assertSame('answered', $q->fresh()->status);
        $this->postJson("{$base}/pm/answer", ['question_id' => $q->id, 'answer' => '再答一次'], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'HS_QUESTION_CLOSED');

        $req = HsRequirement::query()->where('session_id', $s->id)->orderByDesc('version')->firstOrFail();
        $this->assertGreaterThanOrEqual(95.0, (float) $req->completeness);
        $this->getJson("{$base}/pm/requirements", $this->ctx())->assertOk()->assertJsonPath('target', 95);

        // 计划书：九节齐全、评审意见、引用的需求编号真实存在
        $plan = HsPlan::query()->where('system_id', $sys->id)->firstOrFail();
        $this->assertSame('reviewed', $plan->status);
        $this->assertSame(1, $plan->version);
        foreach (['1. 目标与范围', '2. 角色与权限', '3. 业务对象与关系', '4. 核心流程', '5. 页面清单', '6. 对平台 / 低代码的集成点', '7. 非功能', '8. 里程碑', '9. 开放问题'] as $sec) {
            $this->assertStringContainsString("## {$sec}", $plan->markdown);
        }
        $this->assertSame('pass', $plan->review['verdict'] ?? null);
        $this->assertSame($plan->id, $sys->fresh()->current_plan_id);
        $this->getJson("{$base}/plans", $this->ctx())->assertOk()->assertJsonCount(1, 'items');

        // 3. 用户手改 Markdown → 回填 JSON + 报冲突 → 新版本 draft
        $edited = $plan->markdown."\n\n- 用户新加：巡检计划 [RL-01]\n";
        $r = $this->putJson("{$base}/plans/{$plan->id}", ['markdown' => $edited], $this->ctx())->assertOk()->json('plan');
        $this->assertSame(2, $r['version']);
        $this->assertSame('draft', $r['status']);
        $this->assertCount(1, $r['conflicts']);
        $this->assertStringContainsString('巡检', $r['conflicts'][0]['issue']);
        $this->assertSame('superseded', $plan->fresh()->status);

        // 4. 批准：有冲突先拦，force 后通过，系统进入 prototyping
        $this->postJson("{$base}/plans/{$r['id']}/approve", [], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'HS_PLAN_CONFLICTS');
        $this->postJson("{$base}/plans/{$r['id']}/approve", ['force' => 1], $this->ctx())->assertOk()->assertJsonPath('plan.status', 'approved');
        $this->assertSame('prototyping', $sys->fresh()->status);
        $this->assertSame('approved', $s->fresh()->status);
        $this->putJson("{$base}/plans/{$r['id']}", ['markdown' => $edited], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'HS_PLAN_APPROVED');

        // 5. 费用与用量：按阶段 × 模型聚合，含检索次数
        $usage = $this->getJson("{$base}/pm/usage", $this->ctx())->assertOk()->json();
        $this->assertGreaterThan(0, $usage['total']['prompt_tokens']);
        $this->assertGreaterThan(0, $usage['searches']);
        $stages = array_column($usage['by_stage'], 'stage');
        foreach (['research_skim', 'research_read', 'research_conclude', 'pm_brain', 'plan'] as $st) {
            $this->assertContains($st, $stages, "用量里应有阶段 {$st}");
        }

        // 搜索词日志接口
        $this->getJson("{$base}/pm/search-log", $this->ctx())->assertOk()->assertJsonStructure(['items' => [['query', 'results', 'scrubbed']]]);
    }

    public function test_defaults_jump_to_95_and_open_questions_into_plan(): void
    {
        $sys = $this->system();
        $base = "/api/v1/hardsys/systems/{$sys->id}";
        $this->postJson("{$base}/pm/start", ['brief' => self::BRIEF], $this->ctx())->assertCreated();
        $s = HsPmSession::query()->firstOrFail();
        $this->assertSame('asking', $s->status);
        $before = (float) HsRequirement::query()->where('session_id', $s->id)->orderByDesc('version')->value('completeness');
        $this->assertLessThan(95.0, $before);

        // 「你看着办」→ 待答问题取推荐项，其余缺口默认 → ≥95 → 直接写计划书（主脑不再被调用）
        $brainBefore = $this->world->brainCalls;
        $this->postJson("{$base}/pm/message", ['text' => '你看着办'], $this->ctx())->assertOk();
        $s->refresh();
        $this->assertSame('plan_ready', $s->status);
        $this->assertSame($brainBefore, $this->world->brainCalls);

        $req = HsRequirement::query()->where('session_id', $s->id)->orderByDesc('version')->firstOrFail();
        $this->assertGreaterThanOrEqual(95.0, (float) $req->completeness);
        $open = (array) ($req->items['open_questions'] ?? []);
        $this->assertNotEmpty($open);
        $this->assertTrue(collect($open)->every(fn (array $o): bool => ($o['source'] ?? '') === 'default'));
        $q = HsQuestion::query()->firstOrFail();
        $this->assertSame('defaulted', $q->status);
        $this->assertSame('本部门', $q->answer);

        // 默认项写进计划书第 9 节
        $plan = HsPlan::query()->where('system_id', $sys->id)->firstOrFail();
        $nine = mb_substr($plan->markdown, mb_strpos($plan->markdown, '## 9. 开放问题'));
        $this->assertStringContainsString('本部门', $nine);
        $this->assertNotEmpty($plan->data['open_questions'] ?? []);
    }

    public function test_stop_and_resume_and_busy_guard(): void
    {
        $sys = $this->system();
        $base = "/api/v1/hardsys/systems/{$sys->id}";
        $this->getJson("{$base}/pm", $this->ctx())->assertOk()->assertJsonPath('session', null);
        $this->getJson("{$base}/pm/events", $this->ctx())->assertStatus(404)->assertJsonPath('code', 'HS_PM_NO_SESSION');

        $this->postJson("{$base}/pm/start", ['brief' => self::BRIEF], $this->ctx())->assertCreated();
        $s = HsPmSession::query()->firstOrFail();
        $this->postJson("{$base}/pm/stop", [], $this->ctx())->assertOk();
        $this->assertSame('stopped', $s->fresh()->status);
        $this->assertNotNull($s->fresh()->finished_at);

        // 模拟后台正忙：start 被 409 挡住
        $s->status = 'researching';
        $s->save();
        $this->postJson("{$base}/pm/start", ['brief' => self::BRIEF], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'HS_PM_BUSY');

        // 恢复：resume 把会话重新投递
        $s->status = 'failed';
        $s->save();
        $this->postJson("{$base}/pm/resume", [], $this->ctx())->assertOk();
        $this->assertContains($s->fresh()->status, ['asking', 'plan_ready']);
    }

    public function test_employee_cannot_touch_workbench_and_company_isolation(): void
    {
        $sys = $this->system();
        $base = "/api/v1/hardsys/systems/{$sys->id}";
        $this->postJson("{$base}/pm/start", ['brief' => self::BRIEF], $this->ctx(3))->assertStatus(403);
        $this->getJson("{$base}/pm", ['X-Company-Id' => '8', 'X-User-Id' => '1', 'X-User-Name' => 'x'])->assertStatus(404);
    }

    public function test_uploads_text_and_image(): void
    {
        $sys = $this->system();
        $base = "/api/v1/hardsys/systems/{$sys->id}";
        $this->postJson("{$base}/uploads", ['filename' => '需求.docx', 'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'size' => 1234, 'text' => '隐患上报表：隐患描述、照片、位置、责任人'], $this->ctx())
            ->assertCreated()->assertJsonPath('kind', 'doc');
        $this->postJson("{$base}/uploads", ['filename' => '空.pdf', 'text' => '   '], $this->ctx())->assertStatus(422)->assertJsonPath('code', 'HS_UPLOAD_EMPTY');
        $png = 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\nfake");
        $r = $this->postJson("{$base}/uploads", ['filename' => '流程图.png', 'mime' => 'image/png', 'image' => $png], $this->ctx())->assertCreated()->json();
        $this->assertSame('image', $r['kind']);
        $this->assertGreaterThan(0, $r['chars']);
        $this->getJson("{$base}/uploads", $this->ctx())->assertOk()->assertJsonCount(2, 'items');
        $this->deleteJson("{$base}/uploads/{$r['id']}", [], $this->ctx())->assertOk();
        $this->getJson("{$base}/uploads", $this->ctx())->assertOk()->assertJsonCount(1, 'items');
    }

    public function test_model_settings_override_round_trip(): void
    {
        $r = $this->getJson('/api/v1/hardsys/settings/models', $this->ctx())->assertOk()->json();
        $brain = collect($r['stages'])->firstWhere('stage', 'pm_brain');
        $this->assertSame('glm-5.3', $brain['primary']);
        $this->assertSame([], $r['overrides']);

        // 模型路由是全平台设置：非平台企业的超管只能看不能改（审计 Z-051）
        config(['hardsys.platform_company_ids' => [1]]);
        $this->assertFalse($r['can_edit']);
        $this->putJson('/api/v1/hardsys/settings/models', ['stages' => ['pm_brain' => ['primary' => 'kimi-k3']]], $this->ctx())
            ->assertStatus(403)->assertJsonPath('code', 'HS_PLATFORM_ONLY');
        // 把测试企业设成平台企业后才能改
        config(['hardsys.platform_company_ids' => [(int) $this->ctx()['X-Company-Id']]]);
        $this->putJson('/api/v1/hardsys/settings/models', ['stages' => [
            'pm_brain' => ['primary' => 'kimi-k3', 'reviewer' => 'glm-5.3', 'effort' => 'high', 'max_tokens' => 99999999],
            'research_skim' => ['primary' => 'not-a-model'],
            'no_such_stage' => ['primary' => 'glm-5.3'],
        ]], $this->ctx())->assertOk()->assertJsonPath('overrides.pm_brain.primary', 'kimi-k3')->assertJsonMissingPath('overrides.no_such_stage');

        $r = $this->getJson('/api/v1/hardsys/settings/models', $this->ctx())->assertOk()->json();
        $brain = collect($r['stages'])->firstWhere('stage', 'pm_brain');
        $this->assertSame('kimi-k3', $brain['primary']);
        $this->assertSame('glm-5.3', $brain['reviewer']);
        $this->assertSame('high', $brain['effort']);
        $this->assertSame(131072, $brain['max_tokens']);
        $this->assertSame('glm-5.3', $brain['default']['primary']);
        $skim = collect($r['stages'])->firstWhere('stage', 'research_skim');
        $this->assertSame('deepseek-flash', $skim['primary'], '非法模型名不生效');

        // 员工不能改
        $this->putJson('/api/v1/hardsys/settings/models', ['stages' => []], $this->ctx(3))->assertStatus(403);
    }
}
