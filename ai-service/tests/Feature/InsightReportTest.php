<?php

namespace Tests\Feature;

use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Insight\Report\QrStamp;
use App\Insight\Report\ReportComposer;
use App\Insight\Semantic\SemanticCardBuilder;
use App\Models\AiFormSemantic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 报告：建任务 → 队列（测试里同步）跑 Agent → 解析 JSON 结构 → 渲染 docx → 可下载；JSON 解析失败也要出文件。
 */
class InsightReportTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deepseek = new FakeDeepSeekClient;
        $this->deepseek->streamChunkChars = 500;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
        config(['atomic.forms_url' => 'http://forms.test', 'atomic.company_url' => 'http://company.test', 'atomic.report_view_url' => 'http://front.test/report-view?id={id}']);
        Storage::fake('local');

        $session = app(SessionService::class)->create(7, 42, '生产管理', SessionMode::Studio);
        $session->update(['stage' => Stage::Done->value, 'phase' => SessionPhase::Published->value, 'target_system_app_id' => 18, 'published_blueprint_id' => 1]);

        $field = static fn (string $id, string $code, string $label, string $type): array => ['id' => $id, 'parentId' => null, 'code' => $code, 'label' => $label, 'type' => $type, 'required' => false, 'specialSettings' => []];
        $card = (new SemanticCardBuilder)->build(['key' => 'frm_daily', 'name' => '生产日报', 'node_type' => 'form'], [
            $field('f1', 'report_date', '报工日期', 'date_time'),
            $field('f2', 'qty', '合格数量', 'number'),
        ]);
        AiFormSemantic::query()->create([
            'company_id' => 7, 'system_app_id' => 18, 'column_id' => 102, 'definition_id' => 502, 'column_key' => 'frm_daily',
            'name' => '生产日报', 'node_type' => 'form', 'card' => $card, 'source' => 'generated', 'fingerprint' => 'x', 'stale' => false,
        ]);

        Http::fake([
            'company.test/api/v1/companies/7' => Http::response(['id' => 7, 'name' => '津点云测试公司']),
            'company.test/*' => Http::response(['data_scope' => 'manage_all', 'created_by_user_ids' => null, 'can_read' => true]),
            'forms.test/api/v1/forms/instances/query' => Http::response(['items' => [], 'pagination' => ['total' => 0]]),
            'forms.test/api/v1/internal/forms/dashboard-query/aggregate' => Http::response([
                'categories' => ['2026-10-13', '2026-10-14'], 'periods' => [],
                'series' => [['fieldId' => 'qty', 'name' => '产量', 'aggregation' => 'sum', 'values' => [300, 200]]],
                'totals' => ['qty' => 500], 'comparison' => ['mode' => 'none'],
            ]),
        ]);
    }

    private function headers(): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => '42'];
    }

    private function documentXml(string $docxBytes, string $part = 'word/document.xml'): string
    {
        $zip = new \ZipArchive;
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($tmp, $docxBytes);
        $this->assertTrue($zip->open($tmp));
        $xml = (string) $zip->getFromName($part);
        $zip->close();
        @unlink($tmp);

        return $xml;
    }

    /** @return list<string> */
    private function zipEntries(string $docxBytes): array
    {
        $zip = new \ZipArchive;
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($tmp, $docxBytes);
        $this->assertTrue($zip->open($tmp));
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($tmp);

        return $entries;
    }

    public function test_report_is_generated_with_structure_and_docx(): void
    {
        $structure = [
            'title' => '本周生产周报',
            'summary' => '本周共生产 500 件，较上周持平。',
            'sections' => [
                ['heading' => '产量趋势', 'body' => '两天合计 **500** 件。\n\n- 13 日 300\n- 14 日 200', 'table' => ['columns' => ['日期', '产量'], 'rows' => [['2026-10-13', 300], ['2026-10-14', 200]]]],
            ],
            'conclusions' => ['产量稳定'],
            'suggestions' => ['关注 14 日下滑原因'],
            'caveats' => ['数据来自生产日报，按报工日期，不含草稿，全部数据'],
        ];

        $this->deepseek
            ->pushAgentTurn('先查趋势', [['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum', 'name' => '产量']], 'dimensions' => [['field' => 'report_date', 'granularity' => 'year_month_day']]]]])
            ->pushAgentTurn('写报告', [], "```json\n".json_encode($structure, JSON_UNESCAPED_UNICODE)."\n```");

        $create = $this->postJson('/api/v1/ai/insight/reports', ['system_app_id' => 18, 'prompt' => '生成本周生产周报，包含产量趋势与建议'], $this->headers());
        $create->assertCreated();
        $id = $create->json('data.id');

        // 队列是 sync：创建返回时已经跑完
        $show = $this->getJson("/api/v1/ai/insight/reports/{$id}", $this->headers());
        $show->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.title', '生产周报')
            ->assertJsonPath('data.has_docx', true)
            ->assertJsonPath('data.structure.sections.0.table.rows.1.1', '200')
            ->assertJsonPath('data.structure.meta.system', '生产管理');
        $this->assertStringContainsString('| 日期 | 产量 |', $show->json('data.markdown'));
        $this->assertSame(['aggregate'], array_column($show->json('data.evidence'), 'tool'));

        // high 而不是 max（max 会把输出额度全花在思考上），输出额度翻倍
        $this->assertSame('high', $this->deepseek->agentCalls[0]['options']['reasoning_effort']);
        $this->assertSame(16384, $this->deepseek->agentCalls[0]['options']['max_tokens']);
        $this->assertStringContainsString('只输出一个 JSON 对象', $this->deepseek->agentCalls[0]['messages'][1]['content']);

        Storage::disk('local')->assertExists("ai-reports/7/{$id}.docx");
        $bytes = Storage::disk('local')->get("ai-reports/7/{$id}.docx");
        $this->assertSame('PK', substr($bytes, 0, 2));

        // docx 里真的有内容
        $xml = $this->documentXml($bytes);
        $this->assertStringContainsString('本周生产周报', $xml);
        $this->assertStringContainsString('2026-10-13', $xml);
        $this->assertStringContainsString('关注 14 日下滑原因', $xml);
        $this->assertStringContainsString('附录', $xml);

        // 封皮 → 目录 → 正文：三个节、TOC 域、封皮底部三项（落盘版下载人 / 时间画横线，公司名已填）、正文章节带中文序号、正文页码从 1 起
        $this->assertSame(3, substr_count($xml, '<w:sectPr'));
        $this->assertStringContainsString('TOC \o', $xml);
        $this->assertStringContainsString('报告下载人：', $xml);
        $this->assertStringContainsString('公司名称：', $xml);
        $this->assertStringContainsString('下载时间：', $xml);
        $this->assertStringContainsString('津点云测试公司', $xml);
        $this->assertStringContainsString('＿＿＿＿', $xml);
        $this->assertStringContainsString('一、摘要', $xml);
        $this->assertStringContainsString('二、产量趋势', $xml);
        $this->assertStringContainsString('三、结论', $xml);
        $this->assertStringContainsString('<w:pgNumType w:start="1"/>', $xml);
        $this->assertStringContainsString('<w:updateFields w:val="true"/>', $this->documentXml($bytes, 'word/settings.xml'));

        // 每一节的页脚右下角：二维码图片 + 「扫码查看详情」；三个页脚、三张图；正文页脚还带页码；二维码图片是 PNG
        $this->assertSame(3, substr_count($xml, '<w:footerReference'));
        $footerParts = array_values(array_filter($this->zipEntries($bytes), static fn (string $e): bool => (bool) preg_match('#^word/footer\d+\.xml$#', $e)));
        $this->assertCount(3, $footerParts);
        $footers = [];
        foreach ($footerParts as $part) {
            $footer = $this->documentXml($bytes, $part);
            $this->assertStringContainsString('扫码查看详情', $footer, "{$part} 应有扫码文字");
            $this->assertStringContainsString('<v:imagedata', $footer, "{$part} 应有二维码图片");
            $footers[] = $footer;
        }
        $this->assertSame(1, count(array_filter($footers, static fn (string $f): bool => str_contains($f, 'PAGE'))), '只有正文节页脚带页码');
        $rels = $this->documentXml($bytes, 'word/_rels/'.basename($footerParts[0]).'.rels');
        $this->assertMatchesRegularExpression('#Target="media/[^"]+\.png"#', $rels);
        preg_match('#Target="(media/[^"]+\.png)"#', $rels, $m);
        $png = $this->documentXml($bytes, 'word/'.$m[1]);
        $this->assertSame("\x89PNG", substr($png, 0, 4));
        $this->assertSame('http://front.test/report-view?id='.$id, QrStamp::viewUrl((int) $id));

        // 不带下载人：直接发落盘那份
        $export = $this->get("/api/v1/ai/insight/reports/{$id}/export?format=docx", $this->headers());
        $export->assertOk();
        $this->assertStringContainsString('wordprocessingml', (string) $export->headers->get('Content-Type'));
        $this->assertStringContainsString('.docx', (string) $export->headers->get('Content-Disposition'));

        // 带下载人：按下载人重新渲染，封皮填上名字与下载时间，发完临时文件即删，落盘那份不动
        $export = $this->get("/api/v1/ai/insight/reports/{$id}/export?downloader=".rawurlencode('张三'), $this->headers());
        $export->assertOk();
        $file = $export->getFile();
        $this->assertStringContainsString('/tmp/', str_replace('\\', '/', $file->getPathname()));
        $this->assertStringContainsString("ai-reports/7/tmp/{$id}-", str_replace('\\', '/', $file->getPathname()));
        $dlXml = $this->documentXml(file_get_contents($file->getPathname()));
        $this->assertStringContainsString('张三', $dlXml);
        $this->assertStringContainsString('津点云测试公司', $dlXml);
        $this->assertStringContainsString('下载时间：', $dlXml);
        $this->assertStringContainsString(now()->format('Y-m-d'), $dlXml);
        $this->assertStringNotContainsString('＿＿＿＿', $dlXml);
        ob_start();
        $export->sendContent();
        ob_end_clean();
        $this->assertFileDoesNotExist($file->getPathname());
        Storage::disk('local')->assertExists("ai-reports/7/{$id}.docx");

        // fresh=1（在线编辑用）：不填下载人也按当前版式重新渲染，封皮留空；带稳定指纹头，两次一样
        $fresh = $this->get("/api/v1/ai/insight/reports/{$id}/export?format=docx&fresh=1", $this->headers());
        $fresh->assertOk();
        $this->assertStringContainsString("ai-reports/7/tmp/{$id}-", str_replace('\\', '/', $fresh->getFile()->getPathname()));
        $freshXml = $this->documentXml(file_get_contents($fresh->getFile()->getPathname()));
        $this->assertStringContainsString('＿＿＿＿', $freshXml);
        $this->assertStringContainsString('津点云测试公司', $freshXml);
        $fp = (string) $fresh->headers->get('X-Report-Fingerprint');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $fp);
        ob_start();
        $fresh->sendContent();
        ob_end_clean();
        $again = $this->get("/api/v1/ai/insight/reports/{$id}/export?format=docx&fresh=1", $this->headers());
        $this->assertSame($fp, (string) $again->headers->get('X-Report-Fingerprint'));
        ob_start();
        $again->sendContent();
        ob_end_clean();
        $this->assertNull($export->headers->get('X-Report-Fingerprint'), '填了下载人的那份不带指纹');

        $list = $this->getJson('/api/v1/ai/insight/reports?system=18', $this->headers());
        $list->assertOk();
        $this->assertCount(1, $list->json('data'));
        $this->assertArrayNotHasKey('structure', $list->json('data.0'));
    }

    public function test_ai_title_is_reduced_to_a_plain_noun_phrase(): void
    {
        $this->deepseek
            ->pushAgentTurn('查', [['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum']]]]])
            ->pushAgentTurn('写', [], '{"title":"近两天（2026-10-16 ~ 10-17）安全生产数据报告","summary":"s","sections":[{"heading":"一、核心指标","body":"b"},{"heading":"2. 隐患趋势","body":"c"},{"heading":"第三章 原因分析","body":"d"}],"conclusions":[],"suggestions":[]}');

        $create = $this->postJson('/api/v1/ai/insight/reports', ['system_app_id' => 18, 'prompt' => '近两天安全生产情况报告，给出事故与隐患数据'], $this->headers());
        $id = $create->json('data.id');
        // 没填标题时列表先用提示词前 40 字顶着，但不能被当成用户标题喂给模型
        $this->assertStringNotContainsString('报告名称：', $this->deepseek->agentCalls[0]['messages'][1]['content']);
        $this->assertStringContainsString('不要带时间范围', $this->deepseek->agentCalls[0]['messages'][1]['content']);

        $this->getJson("/api/v1/ai/insight/reports/{$id}", $this->headers())
            ->assertJsonPath('data.title', '安全生产数据报告')
            ->assertJsonPath('data.structure.title', '安全生产数据报告')
            // 预览结构里章节标题原样保留（预览格式不变）
            ->assertJsonPath('data.structure.sections.0.heading', '一、核心指标');

        // Word 里模型自带的编号去掉后统一按中文序号编：一、摘要 二、核心指标 三、隐患趋势 四、原因分析
        $xml = $this->documentXml(Storage::disk('local')->get("ai-reports/7/{$id}.docx"));
        $this->assertStringContainsString('二、核心指标', $xml);
        $this->assertStringContainsString('三、隐患趋势', $xml);
        $this->assertStringContainsString('四、原因分析', $xml);
        $this->assertStringNotContainsString('二、一、', $xml);
        $this->assertStringNotContainsString('三、2.', $xml);
    }

    public function test_plain_title_rules(): void
    {
        $composer = app(ReportComposer::class);
        $cases = [
            '近两天（2026-10-16 ~ 10-17）安全生产数据报告' => '安全生产数据报告',
            '2026年10月销售分析报告' => '销售分析报告',
            '本周生产周报' => '生产周报',
            '最近 7 天库存周报（截至 10-16）' => '库存周报',
            '10月第2周 生产日报汇总报告' => '生产日报汇总报告',
            '安全生产数据报告 2026-10' => '安全生产数据报告',
            '安全生产数据报告（本月）' => '安全生产数据报告',
            '天然气安全检查报告' => '天然气安全检查报告',
            '客户订单分析' => '客户订单分析',
            '2026-10-01 至 2026-10-16' => '生产管理数据报告',
            '' => '生产管理数据报告',
            'Weekly' => '生产管理数据报告',
        ];
        foreach ($cases as $in => $out) {
            $this->assertSame($out, $composer->plainTitle((string) $in, '', '生产管理'), "输入：{$in}");
        }
        $this->assertSame('近两天安全报告', $composer->plainTitle('xx', '近两天安全报告', '生产管理'), '用户自己填的标题原样保留');
    }

    public function test_unparseable_answer_still_yields_a_document(): void
    {
        $this->deepseek
            ->pushAgentTurn('查', [['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum']]]]])
            ->pushAgentTurn('写', [], "## 产量\n\n合计 500 件。\n\n| 日期 | 产量 |\n|---|---|\n| 13 日 | 300 |");

        $id = $this->postJson('/api/v1/ai/insight/reports', ['system_app_id' => 18, 'prompt' => '产量报告', 'title' => '产量简报'], $this->headers())->json('data.id');

        $show = $this->getJson("/api/v1/ai/insight/reports/{$id}", $this->headers());
        $show->assertOk()->assertJsonPath('data.status', 'done')->assertJsonPath('data.title', '产量简报')->assertJsonPath('data.structure.sections.0.heading', '正文');
        Storage::disk('local')->assertExists("ai-reports/7/{$id}.docx");
    }

    public function test_failed_report_records_error_and_can_be_regenerated(): void
    {
        $this->deepseek->pushError(DeepSeekException::transport('连接超时'));

        $id = $this->postJson('/api/v1/ai/insight/reports', ['system_app_id' => 18, 'prompt' => '产量报告'], $this->headers())->json('data.id');
        $this->getJson("/api/v1/ai/insight/reports/{$id}", $this->headers())->assertJsonPath('data.status', 'failed');
        $this->assertStringContainsString('连接超时', $this->getJson("/api/v1/ai/insight/reports/{$id}", $this->headers())->json('data.error'));
        $this->get("/api/v1/ai/insight/reports/{$id}/export", $this->headers())->assertStatus(409);

        $this->deepseek->pushAgentTurn('', [], '{"title":"重生成","summary":"ok","sections":[{"heading":"a","body":"b"}],"conclusions":[],"suggestions":[]}');
        $this->postJson("/api/v1/ai/insight/reports/{$id}/regenerate", [], $this->headers())->assertOk();
        $this->getJson("/api/v1/ai/insight/reports/{$id}", $this->headers())->assertJsonPath('data.status', 'done')->assertJsonPath('data.title', '重生成报告');

        $this->deleteJson("/api/v1/ai/insight/reports/{$id}", [], $this->headers())->assertOk();
        Storage::disk('local')->assertMissing("ai-reports/7/{$id}.docx");
    }
}
