<?php

namespace Tests\Feature;

use App\Domain\Generation\Prompt\PromptLibrary;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ClarifyService;
use App\Domain\PlatformContent\PromptSlots;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiPromptChange;
use App\Models\AiPromptTemplate;
use App\Models\AiUsageLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 平台后台 X4（契约 23）：提示词库——草稿、双审设为生效、灰度命中、一键回滚、试跑扣平台企业点数、审计走 jdy-log-client。
 */
class PlatformContentPromptsTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    private const BASE = '/api/v1/ai/platform-content/prompts';

    protected function setUp(): void
    {
        parent::setUp();
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
        config(['jdy_log.token' => '']); // 只进 outbox，不投递
    }

    /** 平台企业 1 的管理员（acl 关着时认 X-Platform-Company） */
    private function admin(int $userId = 900, bool $platform = true): array
    {
        return ['Accept' => 'application/json', 'X-Company-Id' => '1', 'X-User-Id' => (string) $userId, 'X-User-Name' => rawurlencode('管理员'.$userId)]
            + ($platform ? ['X-Platform-Company' => '1'] : []);
    }

    private function draft(string $slot, string $system, array $extra = [], int $user = 900): int
    {
        return (int) $this->postJson(self::BASE."/{$slot}/versions", ['name' => mb_substr('调优 '.$system, 0, 60)] + $extra + ['system_prompt' => $system], $this->admin($user))
            ->assertStatus(201)->json('data.version.id');
    }

    private function publish(string $slot, int $id, ?array $companyIds = null, int $user = 900): int
    {
        return (int) $this->postJson(self::BASE."/{$slot}/versions/{$id}/publish", ['company_ids' => $companyIds, 'note' => '试跑过，效果更好'], $this->admin($user))
            ->assertStatus(201)->json('data.id');
    }

    private function approve(int $change, int $user = 901): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::BASE."/changes/{$change}/approve", ['note' => 'ok'], $this->admin($user));
    }

    private function systemFor(Stage $stage, int $companyId, string $variant = ''): string
    {
        return app(PromptLibrary::class)->build($stage, ['company_id' => $companyId, 'variant' => $variant, 'intent' => '做一套 CRM'])['system'];
    }

    public function test_slots_match_the_prompt_library_registry(): void
    {
        $lib = new PromptLibrary;
        $prop = (new \ReflectionClass($lib))->getProperty('prompts');
        $prop->setAccessible(true);
        $registered = array_keys($prop->getValue($lib));
        sort($registered);
        $slots = array_map(fn (string $s): string => PromptSlots::libraryKey($s), PromptSlots::keys());
        sort($slots);
        $this->assertSame($registered, $slots);

        foreach (PromptSlots::keys() as $slot) {
            $b = PromptSlots::builtin($slot);
            $this->assertNull($b['error'], $slot);
            $this->assertNotSame('', trim($b['system']), $slot);
            // 内置版用占位上下文渲染：出现的占位符都在登记表里
            $unknown = array_diff(\App\Domain\PlatformContent\PromptContentService::placeholders($b['system'].$b['user']), PromptSlots::meta($slot)['placeholders']);
            $this->assertSame([], array_values($unknown), $slot);
        }
    }

    public function test_only_platform_admins(): void
    {
        $this->getJson(self::BASE, $this->admin(900, false))->assertStatus(403)->assertJsonPath('code', 'AI_FORBIDDEN');
        $this->postJson(self::BASE.'/clarify/versions', ['name' => 'x', 'system_prompt' => 'y'], $this->admin(900, false))->assertStatus(403);
        $this->getJson('/api/v1/ai/platform-content/patterns', $this->admin(900, false))->assertStatus(403);
        $this->getJson('/api/v1/ai/platform-content/experts/usage', $this->admin(900, false))->assertStatus(403);

        // ACL 打开：平台企业超管放行；非平台企业的超管 403
        config(['atomic.acl_enabled' => true]);
        Cache::put('ai_acl:level:9:5', 'super_admin', 600);
        Cache::put('ai_acl:platform:9', 0, 600);
        $this->getJson(self::BASE, ['X-Company-Id' => '9', 'X-User-Id' => '5'])->assertStatus(403);
        Cache::put('ai_acl:platform:9', 1, 600);
        // FD4：ACL 打开时必须带对网关口令（本服务没配口令也拒绝）
        $this->getJson(self::BASE, ['X-Company-Id' => '9', 'X-User-Id' => '5', 'X-Platform-Company' => '0'])->assertStatus(403);
        config(['atomic.gateway_token' => 'fd4-gw-test-token']);
        $this->getJson(self::BASE, ['X-Company-Id' => '9', 'X-User-Id' => '5', 'X-Gateway-Internal-Token' => 'wrong'])->assertStatus(403);
        $this->getJson(self::BASE, ['X-Company-Id' => '9', 'X-User-Id' => '5', 'X-Platform-Company' => '0', 'X-Gateway-Internal-Token' => 'fd4-gw-test-token'])->assertOk()->assertJsonCount(6, 'data.slots');
    }

    public function test_draft_dual_review_and_generation_reads_library_version(): void
    {
        $builtin = $this->systemFor(Stage::Clarify, 7);
        $detail = $this->getJson(self::BASE.'/clarify', $this->admin())->assertOk();
        $this->assertSame([], $detail->json('data.versions'));
        $this->assertStringContainsString('需求澄清', $detail->json('data.builtin.system'));

        // 占位符必须是本阶段登记过的
        $this->postJson(self::BASE.'/clarify/versions', ['name' => 'bad', 'system_prompt' => '看 {{session.company_id}}'], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'UNKNOWN_PLACEHOLDER');
        $this->postJson(self::BASE.'/clarify/versions', ['name' => 'empty'], $this->admin())->assertStatus(422)->assertJsonPath('code', 'EMPTY_TEMPLATE');

        $v1 = $this->draft('clarify', '库版本 A：需求是 {{intent}}');
        $this->putJson(self::BASE."/clarify/versions/{$v1}", ['system_prompt' => '库版本 B：需求是 {{intent}}，{{unknown_kept}}'], $this->admin())->assertStatus(422);
        $this->putJson(self::BASE."/clarify/versions/{$v1}", ['system_prompt' => '库版本 B：需求是 {{intent}}'], $this->admin())->assertOk();
        // 草稿不影响生成
        $this->assertSame($builtin, $this->systemFor(Stage::Clarify, 7));

        $change = $this->publish('clarify', $v1);
        // 待审期间：草稿锁定、再提 409、生成仍是内置
        $this->putJson(self::BASE."/clarify/versions/{$v1}", ['name' => 'x'], $this->admin())->assertStatus(409)->assertJsonPath('code', 'VERSION_LOCKED');
        $this->postJson(self::BASE."/clarify/versions/{$v1}/publish", ['note' => 'again'], $this->admin())->assertStatus(409)->assertJsonPath('code', 'CHANGE_PENDING');
        $this->assertSame($builtin, $this->systemFor(Stage::Clarify, 7));

        $list = $this->getJson(self::BASE.'/changes?status=pending', $this->admin())->assertOk();
        $this->assertSame(1, $list->json('data.pending_count'));
        $item = $list->json('data.items.0');
        $this->assertTrue($item['requested_by_me']);
        $this->assertSame('管理员900', $item['requested_by_name']);
        $this->assertSame(['approve' => false, 'reject' => false, 'withdraw' => true], $item['actions']);
        $this->assertContains('system_prompt', array_column($item['diff'], 'key'));
        $this->assertSame(['approve' => true, 'reject' => true, 'withdraw' => false], $this->getJson(self::BASE.'/changes?status=pending', $this->admin(901))->json('data.items.0.actions'));

        // 不能复核自己的
        $this->approve($change, 900)->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->assertSame($builtin, $this->systemFor(Stage::Clarify, 7));

        $this->approve($change)->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.reviewed_by', 901);
        $this->approve($change)->assertStatus(409)->assertJsonPath('code', 'CHANGE_NOT_PENDING');

        // 生成侧：所有企业的「通用澄清」改用库版本（{{intent}} 已替换）；专家变体不受影响
        $this->assertSame('库版本 B：需求是 做一套 CRM', $this->systemFor(Stage::Clarify, 7));
        $this->assertSame('库版本 B：需求是 做一套 CRM', $this->systemFor(Stage::Clarify, 8));
        $this->assertNotSame('库版本 B：需求是 做一套 CRM', $this->systemFor(Stage::Clarify, 7, 'expert'));

        // 生效过的版本不可改、不可删
        $this->putJson(self::BASE."/clarify/versions/{$v1}", ['name' => 'x'], $this->admin())->assertStatus(409);
        $this->deleteJson(self::BASE."/clarify/versions/{$v1}", [], $this->admin())->assertStatus(409);

        // 真实的澄清阶段：模型收到的系统提示词就是库版本
        $this->deepseek->pushJson(['domain' => 'crm', 'app' => ['name' => 'S'], 'modules' => [
            ['key' => 'a', 'name' => 'A', 'recommended' => true], ['key' => 'b', 'name' => 'B', 'recommended' => true],
            ['key' => 'c', 'name' => 'C', 'recommended' => true],
        ], 'questions' => []]);
        $session = app(SessionService::class)->create(7, 42, '一套销售系统');
        try {
            app(ClarifyService::class)->generate($session);
        } catch (\Throwable) {
            // 只关心发给模型的提示词；输出是否合格与本包无关
        }
        $systems = array_map(static fn (array $c): string => (string) ($c['messages'][0]['content'] ?? ''), $this->deepseek->calls);
        $hit = array_values(array_filter($systems, static fn (string $s): bool => str_starts_with($s, '库版本 B：需求是 一套销售系统')));
        $this->assertNotEmpty($hit, '澄清阶段发给模型的系统提示词应以库版本开头（其后可能追加生成规则 / 通用模式段）');

        // 审计进了 jdy-log-client 的 outbox，且不含提示词正文
        $rows = DB::table('jdy_log_outbox')->pluck('payload')->map(fn ($p) => json_decode((string) $p, true));
        $actions = $rows->pluck('action')->all();
        foreach (['ai.prompt.draft_create', 'ai.prompt.draft_update', 'ai.prompt.change_submit', 'ai.prompt.change_approve'] as $a) {
            $this->assertContains($a, $actions);
        }
        $approved = $rows->firstWhere('action', 'ai.prompt.change_approve');
        $this->assertSame('platform', $approved['side']);
        $this->assertSame('ai_content', $approved['module']);
        $this->assertSame((string) $change, $approved['approval_id']);
        $this->assertStringNotContainsString('库版本 B', $rows->toJson(JSON_UNESCAPED_UNICODE));
    }

    public function test_gray_list_hits_first_then_full_then_builtin_and_rollback(): void
    {
        $builtin = $this->systemFor(Stage::Fields, 12);
        $full = $this->draft('fields', 'FULL v1');
        $this->approve($this->publish('fields', $full))->assertOk();
        $gray = $this->draft('fields', 'GRAY v2');
        $this->postJson(self::BASE."/fields/versions/{$gray}/publish", ['company_ids' => [], 'note' => 'x'], $this->admin())->assertStatus(422)->assertJsonPath('code', 'COMPANY_IDS_INVALID');
        $this->postJson(self::BASE."/fields/versions/{$gray}/publish", ['company_ids' => [0], 'note' => 'x'], $this->admin())->assertStatus(422);
        $c = $this->publish('fields', $gray, [15, 12, 12]);
        $this->assertSame([12, 15], AiPromptChange::query()->find($c)->company_ids);
        $this->approve($c)->assertOk();

        $this->assertSame('FULL v1', $this->systemFor(Stage::Fields, 7));
        $this->assertSame('GRAY v2', $this->systemFor(Stage::Fields, 12));
        $this->assertSame('GRAY v2', $this->systemFor(Stage::Fields, 15));
        $this->getJson(self::BASE.'/fields/effective?company_id=12', $this->admin())->assertOk()
            ->assertJsonPath('data.source', 'library')->assertJsonPath('data.version', 2)->assertJsonPath('data.gray_hit', true);
        $this->getJson(self::BASE.'/fields/effective?company_id=7', $this->admin())->assertJsonPath('data.version', 1)->assertJsonPath('data.gray_hit', false);
        $over = $this->getJson(self::BASE, $this->admin())->json('data.slots');
        $fields = collect($over)->firstWhere('slot', 'fields');
        $this->assertSame(1, $fields['effective']['full']['version']);
        $this->assertSame([12, 15], $fields['effective']['gray']['company_ids']);

        // 新灰度顶掉旧灰度，全量不动
        $gray2 = $this->draft('fields', 'GRAY v3');
        $this->approve($this->publish('fields', $gray2, [15]))->assertOk();
        $this->assertSame('FULL v1', $this->systemFor(Stage::Fields, 12));
        $this->assertSame('GRAY v3', $this->systemFor(Stage::Fields, 15));

        // 只停灰度 → 都回全量；回滚到内置 → 都回内置（立即生效，必须写原因）
        $this->postJson(self::BASE.'/fields/rollback', ['scope' => 'gray'], $this->admin())->assertStatus(422);
        $this->postJson(self::BASE.'/fields/rollback', ['scope' => 'gray', 'reason' => '灰度企业反馈字段太多'], $this->admin())->assertOk()
            ->assertJsonPath('data.deactivated_versions', [3]);
        $this->assertSame('FULL v1', $this->systemFor(Stage::Fields, 15));
        $this->postJson(self::BASE.'/fields/rollback', ['reason' => '线上生成质量下降'], $this->admin())->assertOk();
        $this->assertSame($builtin, $this->systemFor(Stage::Fields, 15));
        $this->assertSame($builtin, $this->systemFor(Stage::Fields, 7));
        $this->postJson(self::BASE.'/fields/rollback', ['reason' => 'again'], $this->admin())->assertStatus(422)->assertJsonPath('code', 'NOTHING_TO_ROLLBACK');
        $this->assertContains('ai.prompt.rollback_builtin', DB::table('jdy_log_outbox')->pluck('payload')->map(fn ($p) => json_decode((string) $p, true)['action'] ?? null)->all());
    }

    public function test_reject_withdraw_and_stale_rules(): void
    {
        $v = $this->draft('outline', '目录 v1');
        $c = $this->publish('outline', $v);

        // 拒绝：自己不能拒（请撤回），别人拒必须写原因
        $this->postJson(self::BASE."/changes/{$c}/reject", ['reason' => 'x'], $this->admin(900))->assertStatus(403)->assertJsonPath('code', 'USE_WITHDRAW');
        $this->postJson(self::BASE."/changes/{$c}/reject", ['reason' => '  '], $this->admin(901))->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->postJson(self::BASE."/changes/{$c}/withdraw", [], $this->admin(901))->assertStatus(403)->assertJsonPath('code', 'NOT_REQUESTER');
        $this->postJson(self::BASE."/changes/{$c}/reject", ['reason' => '说明不够'], $this->admin(901))->assertOk()
            ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.review_note', '说明不够');
        $this->assertFalse(AiPromptTemplate::query()->find($v)->is_active);

        // 重提后本人撤回
        $c2 = $this->publish('outline', $v);
        $this->postJson(self::BASE."/changes/{$c2}/withdraw", ['reason' => '再改改'], $this->admin(900))->assertOk()->assertJsonPath('data.status', 'withdrawn');
        // 撤回后草稿可以再改；提交过复核的版本不能删
        $this->putJson(self::BASE."/outline/versions/{$v}", ['name' => '改名'], $this->admin())->assertOk();
        $this->deleteJson(self::BASE."/outline/versions/{$v}", [], $this->admin())->assertStatus(409);

        // 提交后有人回滚 / 另一份生效 → 复核 409 STALE_VERSION，单子保持 pending
        $live = $this->draft('outline', '目录 v2');
        $this->approve($this->publish('outline', $live))->assertOk();
        $c3 = $this->publish('outline', $v);
        $this->postJson(self::BASE.'/outline/rollback', ['reason' => '止损'], $this->admin(902))->assertOk();
        $this->approve($c3)->assertStatus(409)->assertJsonPath('code', 'STALE_VERSION');
        $this->assertSame(AiPromptChange::PENDING, AiPromptChange::query()->find($c3)->status);

        // 从没提交过的草稿可删；不存在的单 404
        $tmp = $this->draft('outline', '临时');
        $this->deleteJson(self::BASE."/outline/versions/{$tmp}", [], $this->admin())->assertOk();
        $this->postJson(self::BASE.'/changes/99999/approve', [], $this->admin(901))->assertStatus(404)->assertJsonPath('code', 'CHANGE_NOT_FOUND');
        // 版本不属于这个槽位 → 404
        $this->putJson(self::BASE."/fields/versions/{$live}", ['name' => 'x'], $this->admin())->assertStatus(404);

        // 历史列表
        $hist = $this->getJson(self::BASE.'/changes?status=history', $this->admin())->assertOk();
        $this->assertSame(['approved', 'withdrawn', 'rejected'], array_column($hist->json('data.items'), 'status'));
    }

    public function test_try_run_charges_platform_company_and_is_rate_limited(): void
    {
        // 真客户端每次调用经 onUsage 落账；假客户端不触发，这里补上同样的落账
        $this->deepseek = new class extends FakeDeepSeekClient
        {
            public function chatJson(array $messages, array $options = []): \App\Infrastructure\DeepSeek\ChatResult
            {
                $r = parent::chatJson($messages, $options);
                app(\App\Billing\UsageRecorder::class)->record($r);

                return $r;
            }
        };
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
        $v = $this->draft('clarify', '试跑系统：{{intent}}', ['user_prompt_tpl' => '需求：{{intent}}；补充：{{supplement}}', 'model' => 'deepseek-chat']);
        $this->deepseek->pushJson(['domain' => 'crm', 'modules' => []], 3000);

        $r = $this->postJson(self::BASE.'/clarify/try-run', ['version_id' => $v, 'vars' => ['intent' => '一套 CRM', 'not_a_key' => 'x']], $this->admin())->assertOk();
        $this->assertTrue($r->json('data.json_ok'));
        $this->assertSame(3000, $r->json('data.usage.total_tokens'));
        $call = $this->deepseek->calls[0];
        $this->assertSame('试跑系统：一套 CRM', $call['messages'][0]['content']);
        $this->assertSame('需求：一套 CRM；补充：', $call['messages'][1]['content']);
        $this->assertSame('deepseek-chat', $call['options']['model'] ?? null);

        $ledger = AiUsageLedger::query()->latest('id')->first();
        $this->assertNotNull($ledger);
        $this->assertSame(1, (int) $ledger->company_id);
        $this->assertSame('ai_prompt_trial', $ledger->ref_type);
        $this->assertSame($v, (int) $ledger->ref_id);

        // 内置版也能试跑（不传 version_id）
        $this->deepseek->pushJson(['ok' => true]);
        $this->postJson(self::BASE.'/clarify/try-run', ['vars' => ['intent' => '做个请假审批']], $this->admin())->assertOk()->assertJsonPath('data.version', null);
        $this->assertStringContainsString('需求澄清', $this->deepseek->calls[1]['messages'][0]['content']);

        for ($i = 0; $i < 4; $i++) {
            $this->deepseek->pushJson(['ok' => true]);
            $this->postJson(self::BASE.'/clarify/try-run', [], $this->admin())->assertOk();
        }
        $this->postJson(self::BASE.'/clarify/try-run', [], $this->admin())->assertStatus(429)->assertJsonPath('code', 'AI_RATE_LIMITED');
        $this->assertContains('ai.prompt.trial_run', DB::table('jdy_log_outbox')->pluck('payload')->map(fn ($p) => json_decode((string) $p, true)['action'] ?? null)->all());
    }

    public function test_copy_from_version_and_builtin_text_round_trips(): void
    {
        // 从内置版复制出来的模板（带占位符）设为生效后，生成结果与内置版一致
        $b = PromptSlots::builtin('outline.module');
        $v = $this->draft('outline.module', $b['system'], ['user_prompt_tpl' => $b['user']]);
        $copy = $this->postJson(self::BASE.'/outline.module/versions', ['name' => '副本', 'from_version' => $v], $this->admin())->assertStatus(201);
        $this->assertSame($b['system'], $copy->json('data.version.system_prompt'));
        $this->approve($this->publish('outline.module', $v))->assertOk();

        $ctx = ['company_id' => 3, 'variant' => 'module', 'persona' => '资深工厂顾问', 'intent' => '工厂', 'app_name' => '生产', 'module_key' => 'm', 'module_name' => '工单', 'module_purpose' => '派工',
            'baseline_text' => '基线', 'answers_text' => '要审批', 'sibling_modules_text' => '仓库'];
        $lib = app(PromptLibrary::class)->build(Stage::Outline, $ctx);
        AiPromptTemplate::query()->update(['is_active' => false]);
        $orig = app(PromptLibrary::class)->build(Stage::Outline, $ctx);
        $this->assertSame($orig['user'], $lib['user']);
        $this->assertSame($orig['system'], $lib['system']);
    }

    /** RT1：认不出人一律拒绝；查不到提交人的旧单子可以驳回 */
    public function test_unregistered_people_cannot_review(): void
    {
        $id = $this->draft('clarify', '新版');
        $pub = fn () => $this->postJson(self::BASE."/clarify/versions/{$id}/publish", ['company_ids' => null, 'note' => '试跑过，效果更好'], $this->admin(900));
        $this->eachBadStaffMap(0, 900, fn (string $why) => $this->assertStaffRefused($pub(), '提交：'.$why));
        $c = $this->publish('clarify', $id);
        $this->eachBadStaffMap(900, 901, fn (string $why) => $this->assertStaffRefused($this->approve($c), '复核：'.$why));
        $this->assertFalse((bool) AiPromptTemplate::query()->find($id)->is_active);
        \Jdy2\OpsClient\SameStaff::useMap([901 => 1]);
        $this->postJson(self::BASE."/changes/{$c}/reject", ['reason' => '提交人没登记'], $this->admin(901))->assertOk();
    }

    /** 库里有一行不认识的阶段值：列表、详情、版本、生成都照常，那一行跳过；写入时直接拒绝 */
    public function test_unknown_stage_row_does_not_break_pages_and_cannot_be_written(): void
    {
        $good = $this->draft('clarify', '好的');
        $bad = DB::table('ai_prompt_templates')->insertGetId(['code' => 'old_stage', 'stage' => 'no_such_stage', 'variant' => '', 'version' => 7, 'name' => '旧的', 'system_prompt' => 'x', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson(self::BASE, $this->admin())->assertOk()->assertJsonCount(6, 'data.slots');
        $this->getJson(self::BASE.'/clarify', $this->admin())->assertOk();
        $this->getJson(self::BASE.'/changes?status=all', $this->admin())->assertOk();
        $this->postJson(self::BASE."/clarify/versions/{$bad}/publish", ['company_ids' => null, 'note' => '试跑过，效果更好'], $this->admin())->assertStatus(404);
        $this->assertNull(AiPromptTemplate::query()->find($bad)->stage);
        $this->assertSame(Stage::Clarify, AiPromptTemplate::query()->find($good)->stage);
        $this->assertIsArray(AiPromptTemplate::query()->get()->toArray());
        foreach (['no_such_stage', '', null, 5] as $v) {
            try {
                AiPromptTemplate::query()->create(['code' => 'x', 'stage' => $v, 'version' => 1, 'name' => 'x', 'system_prompt' => 'x']);
                $this->fail('不认识的阶段不应该写得进去');
            } catch (\InvalidArgumentException|\ValueError|\TypeError $e) {
                $this->assertStringContainsString('阶段不对', $e->getMessage());
            }
        }
        $this->assertSame('outline', AiPromptTemplate::query()->create(['code' => 'x', 'stage' => 'outline', 'version' => 1, 'name' => 'x', 'system_prompt' => 'x'])->refresh()->stage->value);
    }
}
