<?php

namespace Tests\Feature;

use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\PlatformContent\PatternValidator;
use App\Models\AiExpert;
use App\Models\AiPattern;
use Database\Seeders\AiPatternSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * 平台后台 X4（契约 23）：模式库（审批 / 打印骨架）平台增删改 + 与 seeder 同一份校验；专家用量统计。
 */
class PlatformContentPatternsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/ai/platform-content/patterns';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy_log.token' => '']);
    }

    private function admin(bool $platform = true): array
    {
        return ['Accept' => 'application/json', 'X-Company-Id' => '1', 'X-User-Id' => '900'] + ($platform ? ['X-Platform-Company' => '1'] : []);
    }

    private function approval(array $steps): array
    {
        return ['kind' => 'approval_flow', 'code' => 'three_level', 'name' => '三级审批', 'category' => 'approval',
            'skeleton_json' => ['settings' => ['revokeRule' => 'before_approve'], 'steps' => $steps], 'keywords' => '三级, 逐级', 'reason' => '客户要求'];
    }

    public function test_builtins_pass_the_shared_validator_and_seeder_uses_it(): void
    {
        foreach ([AiPattern::KIND_APPROVAL_FLOW => PatternCatalog::builtinApproval(), AiPattern::KIND_PRINT_TEMPLATE => PatternCatalog::builtinPrint()] as $kind => $all) {
            foreach ($all as $code => $p) {
                $row = AiPatternSeeder::row($kind, $code, $p, AiPatternSeeder::builtinMeta()[$kind], 10);
                $this->assertSame([], PatternValidator::errors($row), $code);
            }
        }
        $this->seed(AiPatternSeeder::class);
        $this->assertSame(14, AiPattern::query()->count());

        $this->expectException(InvalidArgumentException::class);
        PatternValidator::assertValid(['kind' => 'approval_flow', 'code' => 'x_bad', 'name' => 'x', 'skeleton_json' => ['steps' => [['type' => 'approval', 'name' => 'a', 'approver' => 'member:3']]]]);
    }

    public function test_crud_with_validation_reason_and_audit(): void
    {
        $this->getJson(self::BASE, $this->admin(false))->assertStatus(403);
        $list = $this->getJson(self::BASE, $this->admin())->assertOk();
        // 库是空的：内置骨架照样列出来（in_db=false）
        $this->assertCount(9, $list->json('data.kinds.approval_flow'));
        $this->assertFalse($list->json('data.kinds.approval_flow.0.in_db'));
        $this->assertContains('grid', $list->json('data.vocab.print_template.block_types'));

        // 校验：审批人词汇表外 / 分支里再嵌分支 / 打印区块未知 / JSON 文本坏
        $bad = $this->postJson(self::BASE.'/validate', $this->approval([
            ['type' => 'approval', 'name' => '经理', 'approver' => 'member:12'],
            ['type' => 'threshold', 'name' => '金额', 'branches' => [['name' => '大', 'operator' => 'gte', 'thresholdIndex' => 0, 'steps' => [['type' => 'threshold', 'name' => 'x']]]]],
        ]), $this->admin())->assertOk();
        $this->assertFalse($bad->json('data.ok'));
        $this->assertCount(2, $bad->json('data.errors'));
        $this->postJson(self::BASE, ['kind' => 'print_template', 'code' => 'p_bad', 'name' => 'x', 'reason' => 'r', 'skeleton_json' => ['cols' => [100], 'blocks' => [['type' => 'chart']]]], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'PATTERN_INVALID');
        $this->postJson(self::BASE, ['kind' => 'print_template', 'code' => 'p_bad', 'name' => 'x', 'reason' => 'r', 'skeleton_json' => '{"cols": [100], '], $this->admin())->assertStatus(422);

        // 写操作必须写原因
        $ok = $this->approval([
            ['type' => 'approval', 'name' => '主管', 'approver' => 'dept_leader:1', 'strategy' => 'all'],
            ['type' => 'approval', 'name' => '经理', 'approver' => 'dept_leader:2'],
            ['type' => 'approval', 'name' => '总经理', 'approver' => 'dept_leader:3'],
        ]);
        $this->postJson(self::BASE, ['reason' => ''] + $ok, $this->admin())->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $created = $this->postJson(self::BASE, $ok, $this->admin())->assertStatus(201);
        $id = $created->json('data.id');
        $this->assertSame(['三级', '逐级'], $created->json('data.keywords'));
        $this->postJson(self::BASE, $ok, $this->admin())->assertStatus(409)->assertJsonPath('code', 'PATTERN_CODE_TAKEN');

        // 生成侧（PatternCatalog，不改）直接能选到新骨架
        $this->assertStringContainsString('three_level：三级审批', (new PatternCatalog)->menuFor(AiPattern::KIND_APPROVAL_FLOW));

        // 改：kind / code 不可改；停用后生成侧看不到
        $this->putJson(self::BASE."/{$id}", ['name' => '三级逐级审批', 'code' => 'hijack', 'is_active' => false, 'reason' => '先停用'], $this->admin())->assertOk()
            ->assertJsonPath('data.code', 'three_level')->assertJsonPath('data.is_active', false);
        $this->assertStringNotContainsString('three_level', (new PatternCatalog)->menuFor(AiPattern::KIND_APPROVAL_FLOW));
        $this->putJson(self::BASE."/{$id}", ['skeleton_json' => ['steps' => []], 'reason' => 'x'], $this->admin())->assertStatus(422);

        // 内置骨架：在库里覆盖后可「恢复内置」，不能删
        $this->seed(AiPatternSeeder::class);
        $two = AiPattern::query()->where('code', 'two_level')->first();
        $this->putJson(self::BASE."/{$two->id}", ['name' => '两级（改）', 'reason' => '措辞'], $this->admin())->assertOk()->assertJsonPath('data.differs_from_builtin', true);
        $this->deleteJson(self::BASE."/{$two->id}", ['reason' => 'x'], $this->admin())->assertStatus(422)->assertJsonPath('code', 'BUILTIN_NOT_DELETABLE');
        $this->postJson(self::BASE."/{$two->id}/reset-builtin", ['reason' => '还原'], $this->admin())->assertOk()
            ->assertJsonPath('data.name', '两级审批')->assertJsonPath('data.differs_from_builtin', false);

        // 自建的可删
        $this->deleteJson(self::BASE."/{$id}", [], $this->admin())->assertStatus(422);
        $this->deleteJson(self::BASE."/{$id}", ['reason' => '不用了'], $this->admin())->assertOk();
        $this->assertNull(AiPattern::query()->find($id));

        $actions = DB::table('jdy_log_outbox')->pluck('payload')->map(fn ($p) => json_decode((string) $p, true)['action'] ?? null)->all();
        foreach (['ai.pattern.create', 'ai.pattern.update', 'ai.pattern.reset_builtin', 'ai.pattern.delete'] as $a) {
            $this->assertContains($a, $actions);
        }
    }

    public function test_expert_usage_counts_sessions_per_pack_version(): void
    {
        $expert = AiExpert::query()->create(['company_id' => null, 'code' => 'mfg', 'name' => '制造业专家', 'status' => 'active', 'sort_order' => 1]);
        $own = AiExpert::query()->create(['company_id' => 5, 'code' => 'own', 'name' => '企业自建', 'status' => 'active', 'sort_order' => 1]);
        $row = static fn (int $company, int $expertId, ?int $v): array => [
            'company_id' => $company, 'user_id' => 1, 'mode' => 'studio', 'stage' => 'intent', 'status' => 'active', 'intent_text' => 'x',
            'expert_id' => $expertId, 'expert_pack_version' => $v, 'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('ai_gen_sessions')->insert([$row(5, $expert->id, 1), $row(5, $expert->id, 2), $row(6, $expert->id, 2), $row(5, $own->id, 1)]);

        $this->getJson('/api/v1/ai/platform-content/experts/usage', $this->admin(false))->assertStatus(403);
        $res = $this->getJson('/api/v1/ai/platform-content/experts/usage', $this->admin())->assertOk();
        $this->assertCount(1, $res->json('data.experts')); // 只统计内置专家
        $this->assertSame(3, $res->json('data.experts.0.sessions'));
        $this->assertSame(2, $res->json('data.experts.0.companies'));
        $this->assertSame([['version' => 2, 'sessions' => 2, 'companies' => 2], ['version' => 1, 'sessions' => 1, 'companies' => 1]], $res->json('data.experts.0.by_version'));
    }

    public function test_platform_writes_to_builtin_experts_are_audited(): void
    {
        $expert = AiExpert::query()->create(['company_id' => null, 'code' => 'mfg', 'name' => '制造业专家', 'status' => 'active', 'sort_order' => 1]);
        $this->putJson("/api/v1/ai/experts/{$expert->id}", ['name' => '制造业专家 2'], $this->admin())->assertOk();
        $payloads = DB::table('jdy_log_outbox')->pluck('payload')->map(fn ($p) => json_decode((string) $p, true));
        $hit = $payloads->firstWhere('action', 'ai.expert.update');
        $this->assertNotNull($hit);
        $this->assertSame('ai_expert', $hit['target_type']);
        $this->assertSame((string) $expert->id, $hit['target_id']);
    }
}
