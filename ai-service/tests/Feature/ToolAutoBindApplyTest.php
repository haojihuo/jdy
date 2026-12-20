<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Models\AiTool;
use App\Tools\Binding\ToolAutoBinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * D4：生成系统时按表单名自动挂 AI 小工具（FieldsService → ToolAutoBinder::apply）。
 *
 * 开发服 12-17 17:26:30 有 9 条 ai_tool.auto_bind_skipped：
 * 「BlueprintPatcher::__construct(): Argument #1 ($patterns) must be of type PatternCatalog, array given」，
 * 生成时小工具全没挂上。这里走真实的 apply（真模板、真建工具、真打补丁），不再只测关键词匹配。
 */
class ToolAutoBindApplyTest extends TestCase
{
    use RefreshDatabase;

    private function blueprint(): Blueprint
    {
        $field = static fn (string $id, string $code, string $label, string $type = 'input_text'): array => [
            'id' => $id, 'code' => $code, 'label' => $label, 'type' => $type, 'required' => false, 'parentId' => null, 'order' => (int) substr($id, 4), 'specialSettings' => [],
        ];
        $form = static fn (string $title, array $fields): array => ['formSchema' => ['title' => $title], 'fieldSchema' => $fields];

        return Blueprint::fromArray([
            'app' => ['name' => '天津xx企业安全管理系统'],
            'columns' => [
                ['key' => 'g_dev', 'name' => '设备', 'node_type' => 'group', 'parent_key' => null, 'module' => null],
                ['key' => 'frm_device', 'name' => '设备台账', 'node_type' => 'form', 'parent_key' => 'g_dev', 'module' => 'device'],
                ['key' => 'frm_hazard', 'name' => '隐患排查记录', 'node_type' => 'form', 'parent_key' => 'g_dev', 'module' => 'hazard'],
                ['key' => 'frm_attend', 'name' => '月度考勤表', 'node_type' => 'form', 'parent_key' => 'g_dev', 'module' => null],
            ],
            'forms' => [
                'frm_device' => $form('设备台账', [
                    $field('fld_1', 'device_name', '设备名称'),
                    $field('fld_2', 'nameplate', '铭牌照片', 'image_upload'),
                ]),
                'frm_hazard' => $form('隐患排查记录', [
                    $field('fld_1', 'desc', '隐患描述', 'textarea'),
                ]),
                'frm_attend' => $form('月度考勤表', [
                    $field('fld_1', 'name', '姓名'),
                ]),
            ],
        ]);
    }

    public function test_generation_auto_binds_tools_instead_of_crashing_on_the_patcher_constructor(): void
    {
        Log::spy();

        $out = (new ToolAutoBinder)->apply($this->blueprint(), 7, 42);

        Log::shouldNotHaveReceived('info', [\Mockery::on(static fn ($event): bool => $event === 'ai_tool.auto_bind_skipped'), \Mockery::any()]);
        $this->assertSame(2, $out['bound'], json_encode($out['skipped'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(['月度考勤表:no_rule'], $out['skipped']);
        $this->assertContains('nameplate_extract', $out['ensured']);
        $this->assertContains('hazard_photo', $out['ensured']);

        // 设备台账：挂到已有的铭牌照片上
        $bp = $out['blueprint'];
        $host = collect($bp->fields('frm_device'))->firstWhere('id', 'fld_2');
        $this->assertNotEmpty($host['specialSettings']['aiBindings'] ?? [], '铭牌照片上应挂上识别工具');
        $this->assertSame('auto_on_upload', $host['specialSettings']['aiBindings'][0]['trigger']);

        // 隐患排查记录没有图片项：建一个「现场照片」再挂
        $photo = collect($bp->fields('frm_hazard'))->firstWhere('label', '现场照片');
        $this->assertNotNull($photo, json_encode($bp->fields('frm_hazard'), JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($photo['specialSettings']['aiBindings'] ?? []);

        // 工具按模板建好、已发布
        $this->assertSame(2, AiTool::query()->where('company_id', 7)->where('status', AiTool::STATUS_PUBLISHED)->count());

        // 再跑一次：复用已建的工具，不重复建
        $again = (new ToolAutoBinder)->apply($this->blueprint(), 7, 42);
        $this->assertSame(2, $again['bound']);
        $this->assertSame([], $again['ensured']);
        $this->assertSame(2, AiTool::query()->where('company_id', 7)->count());
    }

    /** 全仓库 new BlueprintPatcher( 的调用点第一个参数都得是 PatternCatalog，不能再把 tools 数组塞进去 */
    public function test_every_patcher_construction_passes_a_pattern_catalog_first(): void
    {
        $bad = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (preg_match_all('/new\s+BlueprintPatcher\(\s*([^,)]*)/u', $code, $m)) {
                foreach ($m[1] as $first) {
                    if (! preg_match('/PatternCatalog|\$catalog|\$patterns|\$this->patterns/u', $first)) {
                        $bad[] = $file->getFilename().': '.$first;
                    }
                }
            }
        }

        $this->assertSame([], $bad);
    }
}
