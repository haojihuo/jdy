<?php

namespace Tests\Feature\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * W2：会话 42 的 4 句报表要求走方案卡。以前每一条都被写成「这条同意后也不会生效（没有对应的改动）」。
 * 模型（假）给的就是 set_report + 用户原话；会话没挂专家，原版式从随系统发的知识包里找。
 */
class W2ReportProposalTest extends TestCase
{
    use PlanWorld;
    use RefreshDatabase;

    private const ITEMS = [
        'hazard_level_monthly' => '隐患统计按等级和部门都看得到',
        'cert_expiry_alert' => '证书到期预警按作业类别分开看',
        'incident_monthly_stats' => '事故统计把等级和损失一起算进去',
        'training_coverage_stats' => '培训统计按部门和类型分开看',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPlanWorld();
        Http::preventStrayRequests();
        Http::fake(static fn (ClientRequest $r) => Http::response([], 404));
    }

    public function test_report_items_are_not_disclosed_as_without_effect(): void
    {
        $s = $this->session42();
        $ops = [];
        $items = [];

        foreach (self::ITEMS as $code => $said) {
            $ops[] = ['op' => 'set_report', 'flowCode' => $code, 'say' => $said];
            $items[] = ['title' => $said, 'detail' => '在原来的统计上加上对应的分组和数'];
        }

        $plan = ['summary' => '把四张统计报表按您说的口径加上分组和数', 'items' => $items];
        $this->llm->pushJson(['analysis' => '我理解您的意思是：'.$plan['summary'], 'assumptions' => [], 'questions' => [], 'plan' => $plan, 'ops' => $ops]);

        $p = app(ProposalService::class)->propose($s, implode('；', self::ITEMS), [], 42);
        $analysis = (string) $p->analysis_json['analysis'];

        $this->assertStringNotContainsString('不会生效', $analysis);
        $this->assertStringNotContainsString('没有对应的改动', $analysis);

        $preview = $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk()->json('data');
        $this->assertSame([], $preview['invalid']);
        $this->assertTrue($preview['plan']['can_accept']);
        $this->assertSame([], $preview['unmet']);
        $this->assertSame(['add' => 2, 'change' => 3], array_intersect_key($preview['counts'], ['add' => 1, 'change' => 1]), '改三张报表，新加一张按作业类别的汇总和培训记录上的部门');
        $this->assertStringContainsString('特种作业证书到期预警（按作业类别汇总）', (string) $preview['headline']);
    }

    private function session42(): AiGenSession
    {
        $bp = json_decode((string) file_get_contents(base_path('tests/Fixtures/dashboard/session42-blueprint574.json')), true, 512, JSON_THROW_ON_ERROR);
        $sessions = app(SessionService::class);
        $s = $sessions->create(7, 42, '化工安全生产管理', SessionMode::Studio);
        $outline = Blueprint::fromArray(['app' => $bp['app'], 'modules' => $bp['modules'], 'columns' => $bp['columns']]);

        foreach ([Stage::Clarify, Stage::Outline] as $stage) {
            $sessions->beginGeneration($s, $stage);
            $sessions->completeGeneration($s, $stage, $outline, 42);
            $sessions->confirmStage($s, 42);
        }

        $sessions->beginGeneration($s, Stage::Fields);
        $sessions->completeGeneration($s, Stage::Fields, Blueprint::fromArray($bp), 42);
        $s->refresh()->update(['phase' => SessionPhase::Published->value, 'target_system_app_id' => 900]);
        $s->refresh()->update(['published_blueprint_id' => (int) app(BlueprintRepository::class)->latestRecord($s)->id]);

        return $s->refresh();
    }
}
