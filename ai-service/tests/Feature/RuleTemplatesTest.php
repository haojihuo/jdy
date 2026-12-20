<?php

namespace Tests\Feature;

use App\Domain\Actions\AiFlowGuard;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Generation\Turn\TurnStream;
use App\Domain\Rules\GenerationRule;
use App\Domain\Rules\RuleChecker;
use App\Domain\Rules\RulePrompt;
use App\Domain\Rules\RuleService;
use App\Domain\Rules\RuleTemplates;
use App\Domain\Rules\RuleTypes;
use App\Models\AiGenSession;
use App\Publish\AiRunClient;
use App\Publish\TenantWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\TestCase;

/** 契约 30 · 2.7：规则模板、批量添加、「程序会检查」不夸大。 */
class RuleTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['Accept' => 'application/json', 'X-Company-Id' => '7', 'X-User-Id' => '42'];

    public function test_templates_are_about_eighty_unique_and_grouped(): void
    {
        $data = $this->getJson('/api/v1/ai/rules/templates', self::H)->assertOk()->json('data');
        $items = $data['items'];
        $this->assertGreaterThanOrEqual(78, count($items));
        $this->assertLessThanOrEqual(90, count($items));
        foreach (['code', 'title', 'content'] as $k) {
            $this->assertCount(count($items), array_unique(array_column($items, $k)), $k.' 有重复');
        }
        $groups = array_column($data['groups'], 'key');
        $this->assertCount(8, $groups);
        $this->assertEqualsCanonicalizing($groups, array_values(array_unique(array_column($items, 'group'))));
        $titles = array_column($items, 'title');
        $this->assertContains('不要 AI 自动发布', $titles);
        $this->assertContains('发布前必须人工检查', $titles);
        foreach ($items as $i) {
            $this->assertFalse($i['added']);
            $this->assertTrue(RuleTypes::exists($i['type']));
            $this->assertLessThanOrEqual(30, mb_strlen($i['title']));
            $this->assertDoesNotMatchRegularExpression('/token|json|\bkey\b|\bid\b|提示词|机检|回合|params/iu', $i['title'].$i['content']);
        }
    }

    /** enforced 只能来自真实的检查：机检类的确实会报出违规，guard 类的确实有代码 */
    public function test_enforced_matches_what_the_program_really_checks(): void
    {
        foreach (RuleTemplates::all() as $t) {
            $rule = ['id' => 1, 'scope' => 'company', 'mandatory' => false] + $t;
            if ($t['guard'] !== null) {
                $this->assertArrayHasKey($t['guard'], RuleTemplates::GUARDS, $t['code']);
                $this->assertTrue(class_exists(RuleTemplates::GUARDS[$t['guard']]), $t['code']);
                $this->assertFalse(RuleTypes::checkable($rule));

                continue;
            }
            $this->assertSame(RuleTypes::checkable($rule), $t['enforced'], $t['code']);
            if (! $t['enforced']) {
                $this->assertSame('', RulePrompt::checkHint($rule), $t['code']);

                continue;
            }
            $this->assertNotSame([], $this->violate($rule), $t['code'].' 标了会检查，但违规时查不出来');
        }
    }

    /** 给每条机检模板造一份违规的系统 */
    private function violate(array $rule): array
    {
        $p = $rule['params'];
        $bad = match ($rule['type']) {
            RuleTypes::NAMING => str_repeat('长', 40).($p['forbid_chars'] ?? ''),
            RuleTypes::FORBIDDEN => $p['words'][0].'客户',
            default => '普通',
        };
        $formName = ($p['form_name_contains'] ?? '').$bad;
        $label = match ($rule['type']) {
            RuleTypes::FIELD_TYPE => $p['label_contains'],
            RuleTypes::FLOW => $p['field_label_contains'],
            default => $bad,
        };
        $field = ['id' => 'f1', 'code' => 'f1', 'label' => $label, 'type' => 'rich_text', 'parentId' => null];
        $blueprint = \App\Domain\Generation\Blueprint\Blueprint::fromArray([
            'app' => ['name' => $bad],
            'columns' => [['key' => 'frm_a', 'name' => $formName, 'node_type' => 'flow_form']],
            'forms' => ['frm_a' => ['fieldSchema' => [$field]]],
        ]);
        $out = RuleChecker::checkBlueprint([$rule], $blueprint, 9);
        array_push($out, ...RuleChecker::checkForm([$rule], 'frm_a', $formName, 'flow_form', [$field]));

        return $out;
    }

    public function test_batch_is_transactional_deduplicated_and_idempotent(): void
    {
        $codes = array_column(RuleTemplates::all(), 'code');
        app(RuleService::class)->create(7, ['type' => 'other', 'title' => '每张表单都带备注'], 42);

        // 夹着不认识的：一条都不加
        $this->postJson('/api/v1/ai/rules/batch', ['codes' => [$codes[0], 'nope']], self::H)->assertStatus(422);
        $this->assertSame(1, GenerationRule::query()->count());
        $this->postJson('/api/v1/ai/rules/batch', ['codes' => []], self::H)->assertStatus(422);
        $this->postJson('/api/v1/ai/rules/batch', ['codes' => array_fill(0, 101, $codes[0])], self::H)->assertStatus(422);

        // 同名的算已有；请求里重复的编号只算一次
        $all = count($codes);
        $this->postJson('/api/v1/ai/rules/batch', ['codes' => [...$codes, $codes[0]]], self::H)->assertOk()
            ->assertJsonPath('data.created', $all - 1)->assertJsonPath('data.skipped', 1);
        $this->postJson('/api/v1/ai/rules/batch', ['codes' => $codes], self::H)->assertOk()
            ->assertJsonPath('data.created', 0)->assertJsonPath('data.skipped', $all);
        $this->assertSame($all, GenerationRule::query()->where('company_id', 7)->count());
        $this->assertSame([true], array_values(array_unique(array_column($this->getJson('/api/v1/ai/rules/templates', self::H)->json('data.items'), 'added'))));

        // 唯一索引兜底：绕过去重直接插也插不进
        $this->assertSame(0, GenerationRule::query()->insertOrIgnore(['company_id' => 7, 'template_code' => $codes[0], 'type' => 'other', 'title' => 'x']));

        // 别的企业不受影响
        $this->assertFalse($this->getJson('/api/v1/ai/rules/templates', ['X-Company-Id' => '8'] + self::H)->json('data.items.0.added'));
        // 全部加上后提示词不会爆
        $this->assertLessThan(12000, mb_strlen(RulePrompt::text(app(RuleService::class)->forStage(7, 'fields'))));
    }

    public function test_guarded_rule_loses_the_mark_once_edited(): void
    {
        $this->postJson('/api/v1/ai/rules/batch', ['codes' => ['safe.no_auto_publish']], self::H)->assertOk();
        $rule = $this->getJson('/api/v1/ai/rules', self::H)->json('data.company.0');
        $this->assertTrue($rule['checkable']);

        $this->putJson('/api/v1/ai/rules/'.$rule['id'], ['enabled' => false], self::H)->assertOk()->assertJsonPath('data.checkable', true);
        $this->putJson('/api/v1/ai/rules/'.$rule['id'], ['content' => '可以自动发布'], self::H)->assertOk()->assertJsonPath('data.checkable', false);
    }

    public function test_batch_needs_ai_admin(): void
    {
        config(['atomic.acl_enabled' => true, 'atomic.company_url' => 'http://company.test']);
        Http::fake(['company.test/*' => Http::response(['permission_level' => 'employee'])]);
        \App\Models\AiAclGrant::query()->create(['company_id' => 7, 'user_id' => 42, 'role' => 'editor', 'granted_by' => 1]);

        $this->postJson('/api/v1/ai/rules/batch', ['codes' => ['safe.no_auto_publish']], self::H)->assertStatus(403);
        $this->getJson('/api/v1/ai/rules', self::H)->assertOk()->assertJsonPath('data.can_manage', false);
        $this->assertSame(0, GenerationRule::query()->count());
    }

    /** 「不要 AI 自动发布 / 同步 / 写数据」：回合里一碰就报错，请求发不出去 */
    public function test_ai_turn_can_never_publish_sync_or_write(): void
    {
        Http::fake();
        $session = AiGenSession::query()->create(['company_id' => 7, 'user_id' => 42, 'mode' => 'studio', 'stage' => 'import', 'status' => 'active', 'intent_text' => 'x']);
        $turn = TurnStream::begin($session, 'chat', []);

        foreach ([
            'publish' => static fn () => (new AiRunClient(7, 42))->claim(1),
            'sync' => static fn () => (new AiRunClient(7, 42))->claimSync(1),
            'demo' => static fn () => (new AiRunClient(7, 42))->claimDemo(1),
            'write' => static fn () => (new TenantWriter(7, 42))->createApp('x'),
            'guard' => static fn () => AiFlowGuard::assertHumanTriggered('x'),
        ] as $name => $fn) {
            try {
                TurnContext::run($turn, $fn);
                $this->fail($name.' 在 AI 回合里居然能调');
            } catch (LogicException $e) {
                $this->assertStringContainsString('需要人来点按钮', $e->getMessage());
            }
        }
        Http::assertNothingSent();
        AiFlowGuard::assertHumanTriggered('回合外不拦');
    }
}
