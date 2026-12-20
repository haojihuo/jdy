<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Database\Seeders\AiExpertSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * H1（会话 120 同类场景，自己造的系统）：对话里加报表时
 *  - 版式默认表单名对不上 → 自动按槽位挑「特种作业操作证台账」；
 *  - 挂错表 → 修正轮看得到缺哪几项和字段清单，两次都卡住时给用户的话里写清缺哪几项，不出现「栏目」。
 */
class H1DataFlowModifyTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private static function f(int $n, string $code, string $label, string $type = 'input_text'): array
    {
        return ['id' => 'fld_'.$n, 'code' => $code, 'label' => $label, 'type' => $type, 'parentId' => null, 'order' => $n, 'required' => false, 'specialSettings' => []];
    }

    private function makeSession(): AiGenSession
    {
        $this->seed(AiExpertSeeder::class);
        $expert = AiExpert::query()->whereNull('company_id')->where('code', 'safety_production')->firstOrFail();

        $session = $this->app->make(SessionService::class)->create(7, 42, '特种作业人员持证管理', SessionMode::Studio);
        $session->forceFill(['expert_id' => $expert->id, 'expert_pack_version' => $expert->currentPack()->version])->save();

        $repo = $this->app->make(BlueprintRepository::class);
        $blueprint = $repo->latest($session)->withMerge([
            'domain' => 'other',
            'app' => ['name' => '特种作业人员管理'],
            'modules' => [['key' => 'cert', 'name' => '持证管理', 'selected' => true]],
            'columns' => [
                ['key' => 'frm_cert_ledger', 'name' => '特种作业操作证台账', 'node_type' => 'form', 'parent_key' => null, 'module' => 'cert', 'purpose' => '', 'needs_print' => false, 'depth' => 0],
                ['key' => 'frm_renewal_ledger', 'name' => '复审换证办理台账', 'node_type' => 'form', 'parent_key' => null, 'module' => 'cert', 'purpose' => '', 'needs_print' => false, 'depth' => 0],
            ],
            'forms' => [
                'frm_cert_ledger' => ['title' => '特种作业操作证台账', 'fieldSchema' => [
                    self::f(1, 'cert_no', '证书编号'), self::f(2, 'holder_name', '持证人员姓名'), self::f(3, 'holder_dept', '所属部门', 'department_picker'),
                    self::f(4, 'work_category', '作业类别', 'select'), self::f(5, 'valid_until', '有效期至', 'date_time'), self::f(6, 'cert_status', '证书状态', 'radio'),
                ]],
                'frm_renewal_ledger' => ['title' => '复审换证办理台账', 'fieldSchema' => [
                    self::f(1, 'ledger_no', '台账编号', 'serial_number'), self::f(2, 'holder_name', '持证人姓名'), self::f(3, 'due_date', '应办复审日期', 'date_time'),
                    self::f(4, 'handle_status', '办理状态', 'select'),
                ]],
            ],
        ]);

        foreach (Stage::ordered() as $candidate) {
            if (! $candidate->isBefore(Stage::Done)) {
                break;
            }
            $repo->confirm($repo->save($session, $candidate, $blueprint, 'human', 42));
        }

        $session->forceFill(['stage' => Stage::Done->value, 'phase' => SessionPhase::Published->value, 'status' => 'active'])->save();

        return $session->refresh();
    }

    private function blueprintOf(AiGenSession $session): Blueprint
    {
        return $this->app->make(BlueprintRepository::class)->latest($session);
    }

    public function test_report_with_renamed_default_form_is_built_on_best_match(): void
    {
        $session = $this->makeSession();
        $this->deepseek->pushJson([
            'reply' => '已加上证书到期预警。',
            'needs_clarification' => false,
            'ops' => [['op' => 'regenerate_data_flow', 'flowCode' => 'cert_expiry_alert', 'name' => '证书到期预警']],
        ]);

        $result = $this->app->make(ModifyService::class)->modify($session, '加一张证书到期预警的报表', [], 42);

        $this->assertFalse($result['needs_clarification'], (string) ($result['reply'] ?? ''));
        $flows = $this->blueprintOf($session)->dataFlows();
        $this->assertCount(1, $flows);
        $this->assertSame('frm_cert_ledger', $flows[0]['__columnKey']);
        $this->assertNotEmpty($flows[0]['data']['nodes']);
    }

    public function test_stuck_report_reply_names_missing_items_without_column_word(): void
    {
        $session = $this->makeSession();
        $bad = [
            'reply' => '已加上。',
            'needs_clarification' => false,
            'ops' => [['op' => 'regenerate_data_flow', 'flowCode' => 'hazard_overdue_alert', 'formKey' => 'frm_renewal_ledger', 'name' => '隐患整改超期预警']],
        ];
        $this->deepseek->pushJson($bad)->pushJson($bad)->pushJson($bad)->pushJson($bad);

        $result = $this->app->make(ModifyService::class)->modify($session, '再加一个隐患整改超期预警', [], 42);

        $reply = (string) $result['reply'];
        $this->assertStringContainsString('隐患整改超期预警', $reply);
        $this->assertStringContainsString('「隐患编号」', $reply);
        $this->assertStringContainsString('复审换证办理台账', $reply);
        $this->assertStringNotContainsString('栏目', $reply);
        $this->assertStringNotContainsString('展开不出图', $reply);
        $this->assertSame([], $this->blueprintOf($session)->dataFlows());

        // 修正轮看得到缺哪几项和字段清单
        $repairs = array_values(array_filter(array_map(static function (array $call): string {
            $tail = $call['messages'][count($call['messages']) - 1] ?? [];

            return is_string($tail['content'] ?? null) ? $tail['content'] : '';
        }, $this->deepseek->calls), static fn (string $c): bool => str_contains($c, '修正')));
        $this->assertNotEmpty($repairs);
        $this->assertStringContainsString('「隐患编号」', $repairs[0]);
        $this->assertStringContainsString('fld_1', $repairs[0]);
    }
}
