<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use Tests\Feature\SectionsKit\SectionsSuite;

/**
 * S2 区块与主题库：结构 / 模板静态检查 / fixture 校验 / 全矩阵渲染 / XSS。
 * 只依赖 illuminate/view（随 Laravel 安装），不需要数据库，也不启动应用。
 */
class SectionsLibraryTest extends TestCase
{
    private static ?SectionsSuite $suite = null;

    private function suite(): SectionsSuite
    {
        foreach (['SiteRenderHelper', 'RichTextFilter', 'MiniRenderer', 'SchemaCheck', 'SectionsSuite'] as $c) {
            require_once __DIR__ . "/SectionsKit/$c.php";
        }
        return self::$suite ??= new SectionsSuite(dirname(__DIR__, 2) . '/resources', sys_get_temp_dir() . '/s2-blade-cache-' . getmypid());
    }

    public function test_structure_is_complete(): void
    {
        $this->assertSame([], $this->suite()->checkStructure());
    }

    public function test_templates_pass_static_rules(): void
    {
        $this->assertSame([], $this->suite()->checkTemplates());
    }

    public function test_fixtures_match_schemas(): void
    {
        $this->assertSame([], $this->suite()->checkFixtures());
    }

    public function test_every_section_variant_renders_in_every_theme(): void
    {
        [$n, $errs] = $this->suite()->renderMatrix();
        $this->assertSame([], $errs);
        $this->assertGreaterThanOrEqual(3 * 18, $n);
    }

    public function test_hostile_params_are_escaped(): void
    {
        [$n, $errs] = $this->suite()->xss();
        $this->assertSame([], $errs);
        $this->assertGreaterThan(100, $n);
    }
}
