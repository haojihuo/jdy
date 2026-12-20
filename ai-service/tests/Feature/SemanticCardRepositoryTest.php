<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Import\ImportRunService;
use App\Domain\Generation\ImportRunStatus;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Insight\Semantic\SemanticCardRepository;
use App\Models\AiFormSemantic;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 语义卡从蓝图 + id_map 生成；发布成功自动触发；从设计器刷新能保留模型补充并标记被删表单。
 */
class SemanticCardRepositoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(DeepSeekClient::class, new FakeDeepSeekClient);
        config(['atomic.forms_url' => 'http://forms.test']);
    }

    private function field(string $id, string $code, string $label, string $type, array $settings = [], ?string $parent = null): array
    {
        return ['id' => $id, 'parentId' => $parent, 'code' => $code, 'label' => $label, 'type' => $type, 'required' => false, 'specialSettings' => $settings];
    }

    private function blueprint(): Blueprint
    {
        return Blueprint::fromArray([
            'app' => ['name' => '生产管理'],
            'columns' => [
                ['key' => 'grp', 'name' => '生产', 'node_type' => 'group'],
                ['key' => 'frm_wo', 'name' => '工单', 'node_type' => 'form', 'parent_key' => 'grp', 'description' => '生产任务'],
                ['key' => 'frm_daily', 'name' => '生产日报', 'node_type' => 'flow_form', 'parent_key' => 'grp'],
                ['key' => 'dash', 'name' => '看板', 'node_type' => 'dashboard'],
            ],
            'forms' => [
                'frm_wo' => ['fieldSchema' => [
                    $this->field('f1', 'wo_no', '工单号', 'serial_number'),
                    $this->field('f2', 'plan_qty', '计划数量', 'number'),
                ]],
                'frm_daily' => ['fieldSchema' => [
                    $this->field('f1', 'report_date', '报工日期', 'date_time'),
                    $this->field('f2', 'work_order', '工单', 'select_data', ['__targetFormKey' => 'frm_wo']),
                    $this->field('f3', 'qty', '合格数量', 'number'),
                ]],
            ],
        ]);
    }

    private function publishedSession(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $session = $sessions->create(7, 42, '生产管理', SessionMode::Studio);
        $sessions->beginGeneration($session, Stage::Clarify);
        $sessions->completeGeneration($session, Stage::Clarify, $this->blueprint(), 42);
        $sessions->confirmStage($session, 42);

        $blueprintId = (int) app(BlueprintRepository::class)->latestRecord($session->refresh())->id;
        $session->update([
            'stage' => Stage::Done->value,
            'phase' => SessionPhase::Published->value,
            'target_system_app_id' => 18,
            'published_blueprint_id' => $blueprintId,
        ]);

        AiGenImportRun::query()->create([
            'session_id' => $session->id,
            'company_id' => 7,
            'kind' => AiGenImportRun::KIND_IMPORT,
            'blueprint_id' => $blueprintId,
            'status' => ImportRunStatus::Succeeded->value,
            'target_system_app_id' => 18,
            'id_map_json' => [
                'app' => ['id' => 18],
                'columns' => ['grp' => 100, 'frm_wo' => 101, 'frm_daily' => 102, 'dash' => 103],
                'definitions' => ['frm_wo' => 501, 'frm_daily' => 502],
            ],
            'attempt' => 1,
            'created_by' => 42,
        ]);

        return $session->refresh();
    }

    public function test_sync_from_session_builds_one_card_per_form_column(): void
    {
        $session = $this->publishedSession();

        $stats = app(SemanticCardRepository::class)->syncFromSession($session);

        $this->assertSame(['created' => 2, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0], $stats);

        $cards = app(SemanticCardRepository::class)->forSystem(7, 18);
        $this->assertSame(['frm_wo', 'frm_daily'], $cards->pluck('column_key')->all());

        $daily = $cards->firstWhere('column_key', 'frm_daily');
        $this->assertSame(102, $daily->column_id);
        $this->assertSame(502, $daily->definition_id);
        $this->assertSame('flow_form', $daily->node_type);
        $this->assertSame('report_date', $daily->card['business_date_field']);
        $this->assertSame('frm_wo', $daily->card['relations'][0]['target_form_key']);

        // 再跑一次：结构没变 → unchanged
        $again = app(SemanticCardRepository::class)->syncFromSession($session);
        $this->assertSame(2, $again['unchanged']);

        $this->assertSame('工单', app(SemanticCardRepository::class)->findByKey(7, 18, 'frm_wo')?->name);
        $this->assertSame('工单', app(SemanticCardRepository::class)->findByKey(7, 18, 'col_101')?->name);
    }

    public function test_import_finish_rebuilds_cards_without_breaking_on_failure(): void
    {
        $session = $this->publishedSession();
        $run = AiGenImportRun::query()->where('session_id', $session->id)->first();
        $run->update(['status' => ImportRunStatus::Running->value, 'finished_at' => null]);

        app(ImportRunService::class)->finish($run, ImportRunStatus::Succeeded, [], $run->id_map_json, [], 18);

        $this->assertSame(2, AiFormSemantic::query()->where('system_app_id', 18)->count());
    }

    public function test_refresh_from_designer_keeps_enrichment_and_marks_deleted_forms_stale(): void
    {
        $session = $this->publishedSession();
        $repo = app(SemanticCardRepository::class);
        $repo->syncFromSession($session);

        $daily = $repo->findByKey(7, 18, 'frm_daily');
        $repo->saveEnrichment($daily, ['purpose' => '每天的实际产出', 'synonyms' => ['产量'], 'field_synonyms' => ['qty' => ['良品']]]);

        Http::fake([
            'forms.test/api/v1/forms/designer/definitions?*column_id=102*' => Http::response([
                'id' => 777,
                'version' => 3,
                'title' => '生产日报（新）',
                'schema' => [
                    'formSchema' => ['title' => '生产日报（新）'],
                    'fieldSchema' => [
                        $this->field('f1', 'report_date', '报工日期', 'date_time'),
                        $this->field('f2', 'work_order', '工单', 'select_data', ['sourceColumnId' => 101]),
                        $this->field('f3', 'qty', '合格数量', 'number'),
                        $this->field('f4', 'shift', '班次', 'select', ['options' => [['label' => '白班'], ['label' => '夜班']]]),
                    ],
                ],
            ]),
            'forms.test/api/v1/forms/designer/definitions?*column_id=101*' => Http::response(['message' => 'definition not found'], 404),
        ]);

        $stats = $repo->refreshSystem(7, 18);
        $this->assertSame(['refreshed' => 1, 'removed' => 1, 'failed' => 0], $stats);

        $daily = $repo->findByKey(7, 18, 'frm_daily');
        $this->assertSame(777, $daily->definition_id);
        $this->assertSame('refreshed', $daily->source);
        $this->assertFalse($daily->stale);
        $this->assertSame('frm_daily', $daily->column_key);
        $this->assertSame('每天的实际产出', $daily->card['purpose']);
        $this->assertSame(['产量'], $daily->card['synonyms']);
        $this->assertContains('shift', $daily->card['dimensions']);
        // sourceColumnId 101 → 同系统里的 frm_wo
        $this->assertSame('frm_wo', $daily->card['relations'][0]['target_form_key']);
        $byCode = array_column($daily->card['fields'], null, 'code');
        $this->assertSame(['良品'], $byCode['qty']['synonyms']);

        $this->assertTrue($repo->findByKey(7, 18, 'frm_wo')->stale);
    }
}
