<?php

namespace Tests\Feature;

use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\OutlinePhase;
use App\Domain\Expert\UserWish;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 狠测 K2 / P1（product/cube-ai-design/聪明化狠测-20261218.md）：目录规模要听客户的原话。
 * 用两份真实专家包（刀具质量 mfg_quality、项目管理 project_management），原话取自会话 57 / 59。
 */
class HarshOutline18Test extends TestCase
{
    use RefreshDatabase;

    private const K2 = "我们是个小厂，做钻头、丝锥和立铣刀那些，想要一套质量管理的东西\n\n补充说明：涂层都是外面做的，设备就一个影像仪加硬度计，ERP 没有，认证就 ISO9001，客户一般要每批给个检验报告就行。别搞太复杂哈\n\n补充说明：哎这些我也说不太清，你们按常规的来吧，别再问了，直接往下走";

    private const P1 = "我们是做软件实施的，二十来人，要管项目\n\n补充说明：主要就是立项、拆任务派给同事干、记工时、客户验收完收钱。测试我们就记记缺陷。别搞太复杂，就按这个做吧";

    private const OTHER_TOOLS = ['铰刀检验记录', '可转位刀片检验记录', '镗刀检验记录', '拉刀检验记录', '齿轮滚刀检验记录', '超硬刀具检验记录'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(DeepSeekClient::class, new FakeDeepSeekClient);
    }

    public function test_small_and_simple_words_mean_the_lite_size(): void
    {
        foreach ([self::K2, self::P1, '十来个人的小公司，要一套进销存', '我们 30 人左右，要个项目管理系统'] as $said) {
            $wish = new UserWish([$said]);
            $this->assertTrue($wish->small, $said);
            $this->assertSame('lite', $wish->size, $said);
        }

        foreach (['帮我搭建一套安全生产管理系统', '审批要三个人签', '这套系统不复杂的审批也要有', '要一套完整的质量系统，我们小厂'] as $said) {
            $wish = new UserWish([$said]);
            $this->assertNotSame('lite', $wish->size, $said);
        }
    }

    public function test_test_only_defects_narrows_the_testing_module(): void
    {
        $wish = new UserWish([self::P1]);

        $this->assertSame([['测试', '缺陷']], $wish->narrow);
        $this->assertTrue($wish->narrowedOut('测试用例', '测试与检查'));
        $this->assertTrue($wish->narrowedOut('用例执行', '测试与检查'));
        $this->assertFalse($wish->narrowedOut('缺陷', '缺陷与复测'));
        $this->assertFalse($wish->narrowedOut('缺陷复测', '缺陷与复测'));
        $this->assertFalse($wish->narrowedOut('任务', '任务与派活'));
    }

    /** K2：说了钻头、丝锥、立铣刀，追问卡没点：只建这三类检验记录（规划和模型给回来的目录都裁） */
    public function test_named_tool_categories_are_the_only_ones_built(): void
    {
        $session = $this->ready('mfg_quality', self::K2, ['tool_inspection' => true]);
        $plan = $this->planOf($session);
        $picked = array_column($this->pickedOf($session, $plan), 'name');

        $this->assertSame('lite', $plan->size);
        $this->assertLessThanOrEqual(15, count($picked));
        $this->assertSame([], array_values(array_intersect(self::OTHER_TOOLS, $picked)), implode('、', $picked));

        $spoken = OutlinePhase::spokenAnswers(ExpertTeam::pack($session), new UserWish([self::K2]));
        $this->assertContains('铰刀', $spoken['out']);
        $this->assertContains('滚刀', $spoken['out']);
        $this->assertContains('钻头', $spoken['said']);
        $this->assertNotContains('立铣刀', $spoken['out']);

        // 模型照蓝本把九类都给回来：没说的六类裁掉，并告诉客户
        $columns = [['key' => 'grp_tool', 'name' => '刀具分品类检验', 'node_type' => 'group', 'module' => 'tool_inspection']];
        foreach (['钻头检验记录', '丝锥检验记录', '立铣刀检验记录', ...self::OTHER_TOOLS] as $i => $name) {
            $columns[] = ['key' => 'frm_t'.$i, 'name' => $name, 'node_type' => 'form', 'module' => 'tool_inspection', 'parent_key' => 'grp_tool'];
        }
        $settled = $plan->settle($columns);
        $names = array_column($settled['columns'], 'name');

        $this->assertContains('钻头检验记录', $names);
        $this->assertContains('丝锥检验记录', $names);
        $this->assertContains('立铣刀检验记录', $names);
        $this->assertSame([], array_values(array_intersect(self::OTHER_TOOLS, $names)));
        $this->assertStringContainsString('铰刀检验记录', $plan->note());
        $this->assertStringContainsString('没有建', $plan->note());
    }

    /** 「做铣刀、铰刀、钻头和丝锥」：「铣刀」说的就是立铣刀，不能因为没念全名就不建 */
    public function test_short_category_names_count_as_said(): void
    {
        $session = $this->ready('mfg_quality', '我们是一家刀具厂，做铣刀、铰刀、钻头和丝锥，涂层和热处理外协，要一套质量管理系统', ['tool_inspection' => true]);
        $spoken = OutlinePhase::spokenAnswers(ExpertTeam::pack($session), new UserWish(['我们是一家刀具厂，做铣刀、铰刀、钻头和丝锥，涂层和热处理外协，要一套质量管理系统']));

        $this->assertContains('立铣刀', $spoken['said']);
        $this->assertContains('铰刀', $spoken['said']);
        $this->assertNotContains('铣刀', $spoken['out']);
        $this->assertContains('镗刀', $spoken['out']);
    }

    /** 卡上亲手点过品类的，照卡上的来，不按原话再裁 */
    public function test_picked_on_the_card_wins_over_spoken_words(): void
    {
        $session = $this->ready('mfg_quality', self::K2, ['tool_inspection' => true]);
        $spoken = OutlinePhase::spokenAnswers(ExpertTeam::pack($session), new UserWish([self::K2]), ['钻头', '铰刀']);

        $this->assertSame(['out' => [], 'said' => []], $spoken);
    }

    /** P1：二十来人、别搞太复杂、测试就记缺陷 → 精简档，不建测试用例 / 测试计划，任务、工时、缺陷不挂审批 */
    public function test_small_software_team_gets_a_light_outline(): void
    {
        $session = $this->ready('project_management', self::P1);
        $plan = $this->planOf($session);
        $picked = array_column($this->pickedOf($session, $plan), 'name');

        $this->assertSame('lite', $plan->size);
        $this->assertLessThanOrEqual(15, count($picked));
        $this->assertSame([], array_values(array_intersect(['测试用例', '测试计划', '用例执行', '测试报告'], $picked)), implode('、', $picked));
        foreach (['立项申请', '任务', '工时', '缺陷'] as $must) {
            $this->assertContains($must, $picked, implode('、', $picked));
        }

        $columns = [['key' => 'grp_a', 'name' => '项目', 'node_type' => 'group', 'module' => 'project_setup']];
        foreach ([['立项申请', 'flow_form'], ['任务', 'flow_form'], ['工时', 'flow_form'], ['缺陷', 'flow_form'], ['验收单', 'flow_form'], ['测试用例', 'form'], ['迭代', 'form']] as $i => [$name, $type]) {
            $columns[] = ['key' => 'frm_p'.$i, 'name' => $name, 'node_type' => $type, 'module' => 'project_setup', 'parent_key' => 'grp_a'];
        }
        $settled = $plan->settle($columns);
        $types = array_column($settled['columns'], 'node_type', 'name');

        $this->assertSame('flow_form', $types['立项申请']);
        $this->assertSame('flow_form', $types['验收单']);
        $this->assertSame('form', $types['任务']);
        $this->assertSame('form', $types['工时']);
        $this->assertSame('form', $types['缺陷']);
        $this->assertArrayNotHasKey('测试用例', $types);
        $this->assertStringContainsString('先不挂审批', $plan->note());
        $this->assertTrue($plan->keptSmall());
    }

    /** 没说小、没说只做哪几类：照旧按标准档、九类全建 */
    public function test_a_plain_system_request_is_unchanged(): void
    {
        $session = $this->ready('mfg_quality', '帮我们刀具厂搭一套质量管理系统', ['tool_inspection' => true]);
        $plan = $this->planOf($session);
        $picked = array_column($this->pickedOf($session, $plan), 'name');

        $this->assertSame('standard', $plan->size);
        $this->assertContains('铰刀检验记录', $picked);
        $this->assertSame('', $plan->note());
    }

    // ---------- 工具（同 OutlinePhaseTest） ----------

    private function ready(string $code, string $intent, array $selected = []): AiGenSession
    {
        $expert = AiExpert::query()->create(['company_id' => null, 'code' => $code, 'name' => $code.' 专家', 'persona' => 'x', 'status' => 'active']);
        $expert->packs()->create(['version' => 1, 'is_current' => true, 'pack_json' => json_decode((string) file_get_contents(resource_path("experts/{$code}.json")), true)]);

        $session = $this->app->make(SessionService::class)->create(7, 42, $intent, SessionMode::Studio);
        $session->update(['expert_id' => $expert->id, 'expert_pack_version' => 1, 'routing_json' => ['team' => [
            'lead' => ['expert_id' => $expert->id, 'name' => $expert->name, 'version' => 1], 'members' => [],
        ]]]);
        $session->refresh();

        $modules = array_map(static fn (array $m): array => [
            'key' => $m['key'], 'name' => $m['name'], 'expert_id' => $m['expert_id'] ?? $expert->id,
            'recommended' => $m['priority'] !== 'optional', 'selected' => $selected[$m['key']] ?? $m['priority'] !== 'optional',
        ], ExpertTeam::clarifyPack($session)->modules());

        $repo = $this->app->make(BlueprintRepository::class);
        $repo->confirm($repo->save($session, Stage::Clarify, $repo->latest($session)->with('modules', $modules)->with('app', ['name' => '测试']), 'human', 42));
        $session->forceFill(['stage' => Stage::Outline->value])->save();

        return $session->refresh();
    }

    private function planOf(AiGenSession $session): OutlinePhase
    {
        $blueprint = $this->app->make(BlueprintRepository::class)->latest($session);

        return OutlinePhase::plan($session, $blueprint, ExpertTeam::pack($session, $blueprint));
    }

    private function pickedOf(AiGenSession $session, OutlinePhase $plan): array
    {
        return array_merge(...array_map(static fn (array $m): array => $plan->forms($m['key']), ExpertTeam::pack($session)->modules()));
    }
}
