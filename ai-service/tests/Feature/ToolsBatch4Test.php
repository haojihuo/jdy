<?php

namespace Tests\Feature;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Jobs\RunToolBatchJob;
use App\Models\AiToolBatch;
use App\Tools\Binding\ToolAutoBinder;
use App\Tools\Runtime\FileTextExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * AI 小工具第四批：文件抽文本、OCR 证照模板开放、批量运行、知识包自动挂工具、关联记录出参类型放开。
 */
class ToolsBatch4Test extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
        config([
            'atomic.company_url' => 'http://company.stub',
            'tools.vision_model' => 'glm-4.6v',
            'tools.vision.provider' => 'zhipu',
            'tools.vision.main_provider' => 'deepseek',
            'tools.image.allow_hosts' => ['img.stub', 'file.stub'],
            'tools.max_repair_rounds' => 0,
            'tools.ocr.secret_id' => 'test-id',
            'tools.ocr.secret_key' => 'test-key',
            'tools.consent.default_allow' => true,
            'tools.batch.max_items' => 50,
        ]);
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, '/publish/effective-access')) {
                return Http::response(['data' => ['can_create' => true, 'can_mutate' => true, 'is_super_admin' => false, 'data_scope' => 'manage_own', 'can_read' => true]], 200);
            }
            if (str_contains($url, 'file.stub')) {
                return Http::response("设备名称：空压机\n规格型号：VF-100\n", 200, ['Content-Type' => 'text/plain']);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    private function headers(int $company = 7, int $user = 42): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }

    public function test_ocr_templates_are_listed_when_configured_and_id_card_stays_hidden(): void
    {
        $keys = collect($this->getJson('/api/v1/ai/tools/templates', $this->headers())->assertOk()->json('data'))
            ->pluck('key')->all();
        $this->assertContains('vat_invoice', $keys);
        $this->assertContains('bank_card', $keys);
        $this->assertContains('vehicle_license', $keys);
        $this->assertContains('driver_license', $keys);
        $this->assertContains('biz_license', $keys);
        $this->assertNotContains('id_card', $keys);

        config(['tools.ocr.secret_id' => '', 'tools.ocr.secret_key' => '']);
        $keysOff = collect($this->getJson('/api/v1/ai/tools/templates', $this->headers())->assertOk()->json('data'))
            ->pluck('key')->all();
        $this->assertNotContains('vat_invoice', $keysOff);
        $this->assertContains('hazard_photo', $keysOff);
    }

    public function test_file_input_extracts_text_for_the_model(): void
    {
        $id = $this->postJson('/api/v1/ai/tools', [
            'name' => '合同摘要',
            'definition' => [
                'inputs' => [['key' => 'doc', 'label' => '合同文件', 'type' => 'file', 'required' => true]],
                'outputs' => [['key' => 'summary', 'label' => '摘要', 'type' => 'text']],
                'logic' => ['mode' => 'prompt', 'model_tier' => 'fast', 'template' => "摘要：\n{{doc}}"],
            ],
            'publish' => true,
        ], $this->headers())->assertCreated()->json('data.id');

        $this->deepseek->pushJson(['outputs' => ['summary' => '空压机 VF-100'], 'confidence' => ['summary' => 0.9]]);
        $res = $this->postJson("/api/v1/ai/tools/{$id}/run", [
            'inputs' => ['doc' => [['name' => 'device.txt', 'url' => 'https://file.stub/device.txt']]],
        ], $this->headers())->assertOk();
        $this->assertSame('空压机 VF-100', $res->json('data.outputs.summary'));
        $all = '';
        foreach ($this->deepseek->calls[0]['messages'] as $m) {
            $all .= is_string($m['content'] ?? null) ? $m['content'] : '';
        }
        $this->assertStringContainsString('空压机', $all);
        $this->assertStringContainsString('VF-100', $all);
        $this->assertStringContainsString('【文件：device.txt】', $all);
    }

    public function test_file_text_extractor_reads_plain_bytes(): void
    {
        $ext = app(FileTextExtractor::class);
        // 走 data URL，避免 HTTP
        $r = $ext->extract([
            'name' => 'note.txt',
            'url' => 'data:text/plain;base64,'.base64_encode("第一行\n第二行"),
        ]);
        $this->assertSame("第一行\n第二行", $r['text']);
        $this->assertSame(7, $r['chars']);
    }

    public function test_batch_estimate_and_run_via_queue(): void
    {
        Queue::fake();
        $id = $this->postJson('/api/v1/ai/tools', [
            'name' => '批量摘要',
            'definition' => [
                'inputs' => [['key' => 'content', 'label' => '原文', 'type' => 'long_text', 'required' => true]],
                'outputs' => [['key' => 'summary', 'label' => '摘要', 'type' => 'text']],
                'logic' => ['mode' => 'prompt', 'model_tier' => 'fast', 'template' => "{{content}}"],
            ],
            'publish' => true,
        ], $this->headers())->assertCreated()->json('data.id');

        $est = $this->postJson("/api/v1/ai/tools/{$id}/batch/estimate", [
            'items' => [
                ['record_id' => 'r1', 'inputs' => ['content' => '甲']],
                ['record_id' => 'r2', 'inputs' => ['content' => '乙']],
            ],
        ], $this->headers())->assertOk()->json('data');
        $this->assertSame(2, $est['count']);
        $this->assertGreaterThan(0, $est['total_points']);

        $batch = $this->postJson("/api/v1/ai/tools/{$id}/batch", [
            'items' => [
                ['record_id' => 'r1', 'inputs' => ['content' => '甲车间漏油']],
                ['record_id' => 'r2', 'inputs' => ['content' => '乙车间漏水']],
            ],
            'context' => ['system_key' => '3', 'column_key' => '183', 'form_name' => '隐患上报'],
        ], $this->headers())->assertStatus(202)->json('data');
        $this->assertSame('queued', $batch['status']);
        $this->assertSame(2, $batch['total']);
        Queue::assertPushed(RunToolBatchJob::class, fn (RunToolBatchJob $j): bool => $j->batchId === (int) $batch['id']);

        $this->deepseek->pushJson(['outputs' => ['summary' => '漏油'], 'confidence' => ['summary' => 0.8]]);
        $this->deepseek->pushJson(['outputs' => ['summary' => '漏水'], 'confidence' => ['summary' => 0.8]]);
        (new RunToolBatchJob((int) $batch['id']))->handle(app(\App\Tools\Runtime\ToolBatchRunner::class));

        $done = $this->getJson('/api/v1/ai/tools/batches/'.$batch['id'], $this->headers())->assertOk()->json('data');
        $this->assertSame('succeeded', $done['status']);
        $this->assertSame(2, $done['succeeded_count']);
        $this->assertSame('漏油', $done['items'][0]['outputs']['summary']);
        $this->assertSame('r2', $done['items'][1]['record_id']);
        $this->assertSame(AiToolBatch::STATUS_SUCCEEDED, AiToolBatch::query()->find($batch['id'])?->status);
    }

    public function test_auto_binder_matches_form_names_to_templates(): void
    {
        $binder = new ToolAutoBinder;
        $this->assertSame('hazard_photo', $binder->matchRule('隐患随手拍')['template']);
        $this->assertSame('cert_recognize', $binder->matchRule('特种作业人员资质台账')['template']);
        $this->assertSame('nameplate_extract', $binder->matchRule('设备台账')['template']);
        $this->assertSame('vat_invoice', $binder->matchRule('费用报销单')['template']);
        $this->assertNull($binder->matchRule('月度考勤表'));
    }

    public function test_record_output_type_is_allowed_in_definition(): void
    {
        $meta = $this->getJson('/api/v1/ai/tools/templates', $this->headers())->assertOk()->json('meta');
        $record = collect($meta['param_types'])->firstWhere('value', 'record');
        $this->assertTrue($record['output_ok']);

        $this->postJson('/api/v1/ai/tools', [
            'name' => '关联供应商',
            'definition' => [
                'inputs' => [['key' => 'name', 'label' => '名称', 'type' => 'text', 'required' => true]],
                'outputs' => [['key' => 'supplier', 'label' => '供应商', 'type' => 'record']],
                'logic' => ['mode' => 'prompt', 'model_tier' => 'fast', 'template' => '{{name}}'],
            ],
            'publish' => true,
        ], $this->headers())->assertCreated();
    }
}
