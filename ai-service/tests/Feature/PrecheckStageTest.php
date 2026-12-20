<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\FieldsService;
use App\Domain\Generation\Stages\PrecheckService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WalksTheGenerator;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 阶段 7 的端到端行为：一份真正走完前六个阶段生成出来的蓝图必须能通过校验。
 *
 * 这是整条流水线唯一的「闭环」测试 —— 前面各阶段的单测都只保证自己那一段，
 * 只有这里能发现「阶段 4 生成的字段 id 格式让阶段 6 的审批条件对不上」这类跨阶段问题。
 */
class PrecheckStageTest extends TestCase
{
    use RefreshDatabase, WalksTheGenerator;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function precheck(): PrecheckService
    {
        return $this->app->make(PrecheckService::class);
    }

    /** 直接改最新版本的蓝图，用来模拟人工把蓝图改坏 */
    private function damage(AiGenSession $session, callable $mutate): void
    {
        $repository = $this->app->make(BlueprintRepository::class);
        $blueprint = $repository->latest($session);

        $repository->save($session, $session->stage, $mutate($blueprint), 'human', 42);
    }

    public function test_precheck_requires_confirmed_artifacts(): void
    {
        $session = $this->app->make(SessionService::class)->create(7, 42, 'A CRM with customers');

        $this->expectException(StageConflictException::class);

        $this->precheck()->run($session);
    }

    public function test_a_fully_generated_blueprint_passes_without_a_single_error(): void
    {
        $session = $this->walkToPrecheck();
        $callsBefore = count($this->deepseek->calls);

        $this->precheck()->run($session, 42);

        // 校验完全不调模型
        $this->assertCount($callsBefore, $this->deepseek->calls);

        $precheck = $this->blueprintOf($session)->get('precheck');

        $this->assertTrue(
            $precheck['passed'],
            'generated blueprint must be importable: '.json_encode(
                array_column($precheck['issues'], 'message'),
                JSON_UNESCAPED_UNICODE,
            ),
        );
        $this->assertSame(0, $precheck['summary']['errors']);
        $this->assertSame(SessionStatus::AwaitingConfirmation, $session->refresh()->status);
    }

    public function test_the_report_counts_everything_about_to_be_imported(): void
    {
        $session = $this->walkToPrecheck();
        $this->precheck()->run($session, 42);

        $stats = $this->blueprintOf($session)->get('precheck.stats');

        $this->assertSame(4, $stats['columns']);
        $this->assertSame(1, $stats['relations']);
        $this->assertSame(1, $stats['approval_flows']);
        $this->assertSame(2, $stats['print_templates']);
        $this->assertGreaterThan(10, $stats['fields']);
    }

    public function test_generated_artifacts_reference_only_fields_that_really_exist(): void
    {
        $session = $this->walkToPrecheck();
        $this->precheck()->run($session, 42);

        $codes = array_column($this->blueprintOf($session)->get('precheck.issues'), 'code');

        // 跨阶段引用是最容易悄悄断掉的地方，逐条点名
        foreach ([
            'approval.condition_field_missing',
            'approval.member_field_missing',
            'relation.mapping_source_missing',
            'relation.mapping_target_missing',
            'print.binding_missing',
            'print.subform_binding_missing',
            'print.subform_binding_unscoped',
        ] as $code) {
            $this->assertNotContains($code, $codes, $code.' must not fire on a generated blueprint');
        }
    }

    public function test_a_failed_precheck_marks_the_session_and_blocks_confirmation(): void
    {
        $session = $this->walkToPrecheck();

        $this->damage($session, static fn ($blueprint) => $blueprint->with('columns', []));

        $this->precheck()->run($session->refresh(), 42);
        $session->refresh();

        $this->assertFalse($this->blueprintOf($session)->precheckPassed());
        $this->assertSame(SessionStatus::Failed, $session->status);

        try {
            $this->precheck()->confirm($session, 42);
            $this->fail('a failed precheck must block the import');
        } catch (StageConflictException $e) {
            $this->assertSame(422, $e->status);
        }

        $this->assertSame(Stage::Precheck, $session->refresh()->stage);
    }

    public function test_warnings_alone_do_not_block_the_import(): void
    {
        $session = $this->walkToPrecheck();

        // 去掉审批流：流程表单没人审是警告，不是错误
        $this->damage($session, static fn ($blueprint) => $blueprint->with('approval_flows', []));

        $this->precheck()->run($session->refresh(), 42);

        $precheck = $this->blueprintOf($session)->get('precheck');

        $this->assertTrue($precheck['passed']);
        $this->assertGreaterThan(0, $precheck['summary']['warnings']);

        $this->precheck()->confirm($session->refresh(), 42);

        $this->assertSame(Stage::Import, $session->refresh()->stage);
    }

    public function test_rerunning_after_a_fix_clears_the_error(): void
    {
        $session = $this->walkToPrecheck();

        // 把一张表单的字段清空 → 报错
        $this->damage($session, static function ($blueprint) {
            $forms = $blueprint->forms();
            $forms['frm_ticket']['fieldSchema'] = [];

            return $blueprint->with('forms', $forms);
        });

        $this->precheck()->run($session->refresh(), 42);

        $this->assertContains(
            'field.form_empty',
            array_column($this->blueprintOf($session)->get('precheck.issues'), 'code'),
        );

        // 用户回到字段阶段补好，再校验一次
        $this->damage($session, static function ($blueprint) {
            $forms = $blueprint->forms();
            $forms['frm_ticket']['fieldSchema'] = $blueprint->fields('frm_customer');

            return $blueprint->with('forms', $forms);
        });

        $this->precheck()->run($session->refresh(), 42);

        $this->assertTrue($this->blueprintOf($session)->precheckPassed());
        $this->assertSame(SessionStatus::AwaitingConfirmation, $session->refresh()->status);
    }

    public function test_every_precheck_run_is_kept_as_its_own_version(): void
    {
        $session = $this->walkToPrecheck();

        $first = $this->precheck()->run($session->refresh(), 42);
        $second = $this->precheck()->run($session->refresh(), 42);

        // 两份报告的差异就是用户这轮改动的效果，所以不能原地覆盖
        $this->assertGreaterThan($first->version, $second->version);
    }

    public function test_a_field_level_fix_made_through_the_normal_stage_api_is_picked_up(): void
    {
        $session = $this->walkToPrecheck();

        // 回到字段阶段改字段，是用户真实的修复路径
        $session->update(['stage' => Stage::Fields->value, 'status' => SessionStatus::AwaitingConfirmation->value]);

        $fields = $this->app->make(FieldsService::class);
        $fields->updateForm($session->refresh(), 'frm_ticket', [
            ['key' => 'ticket_no', 'label' => '工单号', 'type' => 'serial_number', 'required' => true],
            ['key' => 'issue', 'label' => '问题描述', 'type' => 'textarea'],
            ['key' => 'handler', 'label' => '处理人', 'type' => 'member_picker'],
            ['key' => 'severity', 'label' => '紧急程度', 'type' => 'select', 'options' => ['高', '中', '低']],
        ], '售后工单', false, 42);

        $session->update(['stage' => Stage::Precheck->value, 'status' => SessionStatus::AwaitingConfirmation->value]);

        $this->precheck()->run($session->refresh(), 42);

        $this->assertTrue($this->blueprintOf($session)->precheckPassed());
        $this->assertSame(
            ['ticket_no', 'issue', 'handler', 'severity'],
            array_column($this->blueprintOf($session)->fields('frm_ticket'), 'code'),
        );
    }
}
