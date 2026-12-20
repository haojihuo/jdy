<?php

namespace Tests\Feature\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Plan\PlanPreview;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Models\AiGenBlueprint;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 计划模式修复复测 20261217（会话 40，企业 24）：真实蓝图 541 / 546、真实方案 #41 / #42 / #43 的 ops，
 * 模型用 FakeDeepSeekClient。N1 店名改成选、N2 撤回说法、N3 挪不算丢、N4 比上一版、N5 过期重画、N6 对账口径、
 * N9 技术词、N11 放弃的方案。
 */
class Session40RetestFlowTest extends TestCase
{
    use PlanWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPlanWorld();
        Http::preventStrayRequests();
        Http::fake(static fn (ClientRequest $r) => Http::response([], 404));
    }

    private static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/session40b/'.$name)), true, 512, JSON_THROW_ON_ERROR);
    }

    /** 已发布的会话 40；$history 里的蓝图先存（老版本），最后一份是当前 */
    private function session40(array $history = ['blueprint-541.json']): AiGenSession
    {
        $first = self::fixture($history[0]);
        $sessions = app(SessionService::class);
        $s = $sessions->create(7, 42, '门店巡检整改管理', SessionMode::Studio);
        $outline = Blueprint::fromArray(['app' => $first['app'], 'modules' => $first['modules'], 'columns' => $first['columns']]);
        foreach ([Stage::Clarify, Stage::Outline] as $stage) {
            $sessions->beginGeneration($s, $stage);
            $sessions->completeGeneration($s, $stage, $outline, 42);
            $sessions->confirmStage($s, 42);
        }
        $sessions->beginGeneration($s, Stage::Fields);
        $sessions->completeGeneration($s, Stage::Fields, Blueprint::fromArray($first), 42);
        foreach (array_slice($history, 1) as $file) {
            app(BlueprintRepository::class)->save($s->refresh(), Stage::Precheck, Blueprint::fromArray(self::fixture($file)), 'human', 42);
        }
        $s->refresh()->update(['phase' => SessionPhase::Published->value, 'target_system_app_id' => 900]);
        $s->refresh()->update(['published_blueprint_id' => (int) app(BlueprintRepository::class)->latestRecord($s)->id]);

        return $s->refresh();
    }

    private function modelSays(int $proposal): void
    {
        $p = self::fixture('proposal-'.$proposal.'.json');
        $this->llm->pushJson(['analysis' => $p['analysis'], 'assumptions' => $p['assumptions'], 'questions' => $p['questions'], 'plan' => $p['plan'], 'ops' => $p['ops']]);
    }

    private function propose(AiGenSession $s, int $proposal): AiGenProposal
    {
        $this->modelSays($proposal);

        return app(ProposalService::class)->propose($s, self::fixture('proposal-'.$proposal.'.json')['instruction'], [], 42);
    }

    private function preview(AiGenSession $s, AiGenProposal $p): array
    {
        return $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk()->json('data');
    }

    private static function item(array $preview, string $form, string $ref): array
    {
        foreach (PlanPreview::flatFields($preview['forms'][$form]['fields']) as $f) {
            if ($f['ref'] === $ref) {
                return $f;
            }
        }

        throw new \RuntimeException("{$form}:{$ref} 不在原型里");
    }

    /** P1 → 选「留着，改成手填」→ 第 2 版 */
    private function secondVersion(AiGenSession $s): array
    {
        $v1 = $this->propose($s, 41);
        $preview1 = $this->preview($s, $v1);
        $due = collect($preview1['invalid'])->firstWhere('item', 'frm_node_4:fld_5');
        $this->assertNotNull($due, '整改单「整改期限」会失效，要客户定');

        $this->modelSays(42);
        $r = $this->postJson($this->base($s->id, $v1->id).'/resolve?sync=1', ['item_id' => $due['id'], 'choice' => 'manual'], $this->headers())->assertOk();
        $v2 = AiGenProposal::query()->where('session_id', $s->id)->latest('id')->first();
        $this->assertNotSame($v1->id, $v2->id);

        return [$preview1, $r->json('data'), $v2, $this->preview($s, $v2)];
    }

    public function test_n1_store_name_from_archive_drops_the_carry_and_says_so(): void
    {
        $s = $this->session40();
        [$preview1, , $v2, $preview2] = $this->secondVersion($s);

        foreach ([$preview1, $preview2] as $preview) {
            $name = self::item($preview, 'frm_node_4', 'fld_3');
            $this->assertSame('change', $name['status']);
            $this->assertSame('从「门店档案」里选', $name['type']['plain'], '改后不再写成从巡检单带出');
            $this->assertStringContainsString('从「巡检单」自动带出，不用填 → 从「门店档案」里选', $name['text']);
        }

        $r = $this->postJson($this->base($s->id, $v2->id).'/accept', ['preview_hash' => $preview2['plan']['preview_hash']], $this->headers())->assertOk();
        $this->assertSame('accepted', $r->json('data.kind'));

        $after = app(BlueprintRepository::class)->latest($s->refresh());
        foreach ($after->fields('frm_node_4') as $f) {
            foreach ($f['specialSettings']['mappingRules'] ?? [] as $rule) {
                $this->assertNotSame('fld_3', $rule['targetFieldId'] ?? null, '整改单「门店名称」改成从门店档案选后，从关联巡检单带店名的规则要去掉');
            }
        }
        $this->assertStringContainsString('整改单：', (string) $r->json('data.reply'));
        $this->assertStringNotContainsString('没改成', (string) $r->json('data.reply'));
    }

    public function test_n3_n4_n9_second_version_card_and_summary(): void
    {
        $s = $this->session40();
        [, $resolved, $v2, $preview2] = $this->secondVersion($s);

        // N9：回复里的「表单」换成业务话
        $this->assertStringNotContainsString('表单', (string) $resolved['reply']);
        $this->assertStringContainsString('生成规则', (string) $resolved['reply']);

        // N3：挪走的不写成「删掉后不再显示」；卡上「会丢掉」和清单逐条一致
        $losses = $preview2['losses'];
        $this->assertNotContains('巡检单的「整改期限」：删掉后已填的内容不再显示', $losses);
        $this->assertContains('巡检单的「整改期限」：挪到整改单，老数据不会自动搬过去，留在巡检单的老记录里只能查看', $losses);
        $analysis = (string) $v2->refresh()->analysis_json['analysis'];
        $block = mb_substr($analysis, (int) mb_strpos($analysis, '注意，同意后会丢掉这些'));
        $block = explode("\n\n", $block)[0];
        $this->assertSame(count($losses), preg_match_all('/^\d+\. /mu', $block), $block);
        foreach ($losses as $l) {
            $this->assertStringContainsString($l, $block);
        }

        // N10：打印样式找不到的那一项写明是哪张单
        $this->assertContains('打印样式「巡检单打印模板」里的「整改期限」在巡检单里找不到', array_column($preview2['coverage']['unresolved'], 'what'));

        // N4：复查单只是改名、换顺序
        $summary = (string) $preview2['since_previous']['summary'];
        $this->assertStringContainsString('「复查单号」改名为「复查单编号」', $summary);
        $this->assertStringContainsString('调了填写项的顺序', $summary);
        $this->assertStringNotContainsString('加「复查人」', $summary);
        $this->assertStringNotContainsString('加「复查日期」', $summary);
        $this->assertStringNotContainsString('加「复查单编号」', $summary);
        $this->assertFalse(self::item($preview2, 'frm_recheck', 'fld_4')['changed_since_previous'] ?? false);
    }

    public function test_n6_reconcile_counts_items_like_the_preview(): void
    {
        $s = $this->session40();
        [, , $v2, $preview2] = $this->secondVersion($s);

        $r = $this->postJson($this->base($s->id, $v2->id).'/accept', ['preview_hash' => $preview2['plan']['preview_hash']], $this->headers())->assertOk();
        $reply = (string) $r->json('data.reply');
        // R2：方案按原话补上了「整改完了自动生成复查单」（单据生成规则），没有做不到的了，对账照原型的处数说都改好了
        $this->assertStringContainsString('原型里的 '.$preview2['counts']['items'].' 处都改好了 ✓', $reply);
        $this->assertStringContainsString('复查单：8 处 ✓', $reply);
        $this->assertStringContainsString('新增自动生成单据：整改单 → 复查单', $reply);
    }

    public function test_n2_revert_in_plan_mode_says_the_live_system_has_not_changed(): void
    {
        $s = $this->session40(['blueprint-541.json', 'blueprint-546.json']);
        $back = AiGenBlueprint::query()->where('session_id', $s->id)->orderBy('version')->get()->slice(-2, 1)->first();

        $this->postJson("/api/v1/ai/sessions/{$s->id}/revert", ['blueprint_id' => $back->id], $this->headers())->assertOk();
        $say = AiGenMessage::query()->where('session_id', $s->id)->where('role', 'system')->latest('id')->value('content');
        $this->assertSame('已撤回，工作台回到了第 '.$back->version.' 版的样子。正在用的系统还没变，点「同步到系统」才会生效。', $say);
    }

    public function test_n5_stale_preview_marks_only_real_changes_and_the_reply_counts_them(): void
    {
        // 方案 #43 出在 541 上；之后系统被改成 546 的样子（复查单建好、店名改成选），再拿老 hash 点「就这样做」
        $s = $this->session40(['blueprint-546.json', 'blueprint-541.json']);
        $p = $this->propose($s, 43);
        $old = $this->preview($s, $p);
        $first = AiGenBlueprint::query()->where('session_id', $s->id)->orderBy('version')->get()->slice(-2, 1)->first();
        app(SessionService::class)->revertTo($s->refresh(), $first, 42);

        $now = $this->preview($s, $p);
        $flagged = [];
        foreach ($now['forms'] as $key => $page) {
            foreach (PlanPreview::flatFields($page['fields']) as $f) {
                if ($f['changed_since_view'] ?? false) {
                    $flagged[] = $f['id'];
                    $this->assertTrue($f['status'] !== 'same' || isset($old['forms'][$key]), $f['id'].' 刚才没画出来、这次也不改，不该标');
                }
            }
        }
        $this->assertNotContains('frm_store_archive:fld_1', $flagged);
        $this->assertNotContains('frm_recheck:fld_1', $flagged);

        $r = $this->postJson($this->base($s->id, $p->id).'/accept', ['preview_hash' => $old['plan']['preview_hash']], $this->headers())->assertOk();
        $this->assertSame('plan.stale', $r->json('data.rejected.0.code'));
        $reply = (string) $r->json('data.reply');
        if ($flagged === []) {
            $this->assertStringContainsString('要改的地方没变', $reply);
        } else {
            $this->assertStringContainsString('有 '.count($flagged).' 处和原型不一样', $reply);
        }
    }

    public function test_n11_accepting_a_dropped_proposal_says_it_was_dropped(): void
    {
        $s = $this->session40();
        $p = $this->propose($s, 43);
        $this->postJson($this->base($s->id, $p->id).'/reject', [], $this->headers())->assertOk();

        $r = $this->postJson($this->base($s->id, $p->id).'/accept', [], $this->headers())->assertStatus(409);
        $this->assertSame('这份方案已经不要了，系统没有改。想改什么直接说。', $r->json('message'));
    }
}
