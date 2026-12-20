<?php

namespace Tests\Feature\SitePartnerKit;

use App\SitePartnerKit\Package\KitIssues;
use App\SitePartnerKit\Package\PackageReader;
use App\SitePartnerKit\Render\KitPreview;
use Tests\TestCase;
use ZipArchive;

/**
 * Q2 包格式：示例包通过、容器层（zip / 路径 / 大小 / 图片）、manifest / schema / fixture 规则。
 */
class SitePartnerKitFormatTest extends TestCase
{
    use KitSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKit();
    }

    protected function tearDown(): void
    {
        $this->tearDownKit();
        parent::tearDown();
    }

    public function test_example_section_and_theme_pass(): void
    {
        foreach (['section', 'theme'] as $kind) {
            $b = $this->build($this->example($kind), $issues);
            $this->assertSame([], $issues->errors, $kind.': '.json_encode($issues->errors, JSON_UNESCAPED_UNICODE));
            $this->assertSame($kind, $b->kind);
        }
        $b = $this->build($this->example('section'), $issues, 7, 3);
        $this->assertSame('pk7_glow_banner_3', $b->installedKey());
        $this->assertSame(['carousel', 'lightbox'], array_keys($b->behaviors));
        // CSS 已加作用域、keyframes 已改名、包内图片指向 _assets/static
        $this->assertStringContainsString('.sec-pk7_glow_banner_3 .slide{', (string) $b->css);
        $this->assertStringContainsString('.sec-pk7_glow_banner_3{position:relative', (string) $b->css);
        $this->assertStringContainsString('@keyframes pk7_glow_banner_3-glow', (string) $b->css);
        $this->assertStringContainsString('animation:pk7_glow_banner_3-glow', (string) $b->css);
        // fixture 的 pkg: 改写成 static:sections/<type>/
        $this->assertSame('static:sections/pk7_glow_banner_3/images/slide1.png', $b->fixture['props']['slides'][0]['image']);
        $theme = $this->build($this->example('theme'), $issues, 7, 1);
        $this->assertSame('pk7-ocean-1', $theme->installedKey());
    }

    public function test_example_renders_under_three_themes(): void
    {
        $b = $this->build($this->example('section'), $issues, 7, 0, 'preview');
        $r = KitPreview::check($b);
        $this->assertSame(['steady-blue', 'tech-dark', 'clean-white'], array_keys($r));
        foreach ($r as $t => $one) {
            $this->assertTrue($one['ok'], $t);
        }
        $html = KitPreview::render($b, 'tech-dark');
        $this->assertStringContainsString('class="sec sec-pk7_glow_banner_0 v-slides jdy-kit"', $html);
        $this->assertStringContainsString('专业评价 守护安全', $html);
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertSame(1, substr_count(strtolower($html), '<script'), '页面里只有平台 kit.js 一段脚本');
        $this->assertStringContainsString('二十年安全评价与职业卫生检测经验<br>', $html);
        $this->assertStringContainsString('<strong>持证</strong>', $html);
        $this->assertStringContainsString('href="#sec-services"', $html);
        $themeHtml = KitPreview::render($this->build($this->example('theme'), $issues, 7, 0, 'preview'));
        $this->assertStringContainsString('--p:#0A6EBD', $themeHtml);
    }

    public function test_zip_round_trip_and_content_hash(): void
    {
        $files = $this->example('section');
        $zip = PackageReader::toZip($files);
        $this->assertSame($zip, PackageReader::toZip($files), '同内容 → 同字节');
        $back = PackageReader::fromZip($zip, $issues = new KitIssues);
        $this->assertSame($files, $back);
        $this->assertSame(PackageReader::contentHash($files), PackageReader::contentHash((array) $back));
    }

    public function test_container_attacks(): void
    {
        // 路径穿越、意外文件、SVG、大小写重名
        foreach ([
            ['../evil.php', 'KIT_PATH_INVALID'],
            ['/etc/passwd', 'KIT_PATH_INVALID'],
            ['templates/../../x.mustache', 'KIT_PATH_INVALID'],
            ['evil.php', 'KIT_FILE_UNEXPECTED'],
            ['images/logo.svg', 'KIT_FILE_UNEXPECTED'],
            ['templates/x.blade.php', 'KIT_FILE_UNEXPECTED'],
            ['script.js', 'KIT_FILE_UNEXPECTED'],
            ['images\\x.png', 'KIT_PATH_INVALID'],
        ] as [$path, $code]) {
            $issues = new KitIssues;
            PackageReader::fromZip($this->rawZip([$path => 'x'] + ['manifest.json' => '{}']), $issues);
            $this->assertContains($code, $issues->codes(), $path);
        }
        $issues = new KitIssues;
        $this->assertNull(PackageReader::fromZip($this->rawZip(['style.css' => 'a', 'STYLE.css' => 'b']), $issues));

        // 软链
        $tmp = tempnam(sys_get_temp_dir(), 'kz');
        $z = new ZipArchive;
        $z->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE);
        $z->addFromString('style.css', '/etc/passwd');
        $z->setExternalAttributesName('style.css', ZipArchive::OPSYS_UNIX, (0120777 << 16));
        $z->close();
        $issues = new KitIssues;
        $this->assertNull(PackageReader::fromZip((string) file_get_contents($tmp), $issues));
        $this->assertContains('KIT_PATH_INVALID', $issues->codes());
        @unlink($tmp);

        // 压缩炸弹 / 超大 / 不是 zip
        $issues = new KitIssues;
        $this->assertNull(PackageReader::fromZip($this->rawZip(['README.md' => str_repeat("\0", 3 * 1024 * 1024)]), $issues));
        $this->assertContains('KIT_ZIP_BOMB', $issues->codes());
        $issues = new KitIssues;
        $this->assertNull(PackageReader::fromZip(str_repeat('A', 6 * 1024 * 1024), $issues));
        $this->assertContains('KIT_TOO_LARGE', $issues->codes());
        $issues = new KitIssues;
        $this->assertNull(PackageReader::fromZip('<?php system("id");', $issues));
        $this->assertContains('KIT_ZIP_INVALID', $issues->codes());
    }

    public function test_image_sniffing(): void
    {
        $files = $this->example('section');
        $files['images/slide1.png'] = "<html><script>alert(1)</script></html>";
        $this->assertContains('KIT_IMAGE_INVALID', $this->codes($files));
        $files = $this->example('section');
        $files['images/slide1.png'] = "GIF89a\x01\x00\x01\x00\x00\x00\x00;";   // 真实是 gif，扩展名 png
        $this->assertContains('KIT_IMAGE_INVALID', $this->codes($files));
        $files = $this->example('section');
        $files['screenshots/mobile.png'] = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>';
        $this->assertContains('KIT_IMAGE_INVALID', $this->codes($files));
    }

    public function test_manifest_rules(): void
    {
        $bad = [
            ['owner' => 'platform'],                      // 平台字段不能由包决定
            ['price_mode' => 'free'],
            ['key' => 'Bad-Key'],
            ['key' => 'a'],
            ['version' => '1.0'],
            ['kind' => 'plugin'],
            ['behaviors' => ['carousel', 'eval']],
            ['themes' => ['my-theme']],
            ['name' => '<img src=x onerror=alert(1)>'],
            ['variants' => []],
            ['variants' => [['key' => 'a', 'name' => 'A'], ['key' => 'a', 'name' => 'B']]],
            ['collection' => true, 'slots' => []],
            ['slots' => ['title' => ['type' => 'text']]],   // 非 collection 不能有 slots
            ['category' => '随便'],
        ];
        foreach ($bad as $patch) {
            $files = $this->example('section');
            $m = array_merge(json_decode($files['manifest.json'], true), $patch);
            $files['manifest.json'] = json_encode($m, JSON_UNESCAPED_UNICODE);
            $this->assertContains('KIT_MANIFEST_INVALID', $this->codes($files), json_encode($patch, JSON_UNESCAPED_UNICODE));
        }
        $files = $this->example('theme');
        $m = json_decode($files['manifest.json'], true);
        $m['tokens']['--p'] = 'red;background:url(https://evil/x.png)';
        $files['manifest.json'] = json_encode($m, JSON_UNESCAPED_UNICODE);
        $this->assertContains('CSS_PROPERTY_FORBIDDEN', $this->codes($files));
        $m['tokens']['--p'] = 'expression(alert(1))';
        $files['manifest.json'] = json_encode($m, JSON_UNESCAPED_UNICODE);
        $this->assertContains('CSS_PROPERTY_FORBIDDEN', $this->codes($files));
        $files = $this->example('theme');
        $files['templates/x.mustache'] = '<div></div>';
        $this->assertContains('KIT_FILE_UNEXPECTED', $this->codes($files));
    }

    public function test_schema_and_fixture_rules(): void
    {
        $schemas = [
            ['type' => 'object', 'properties' => ['a' => ['$ref' => '#/x']]],
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],                                // 没 maxLength
            ['type' => 'object', 'properties' => ['a' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 5]]]],   // 没 maxItems
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'maxLength' => 9, 'pattern' => '(a+)+$']]],         // ReDoS
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'maxLength' => 9, 'x-widget' => 'html']]],
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'maxLength' => 9, 'format' => 'script']]],
            ['type' => 'object', 'properties' => [], 'additionalProperties' => true],
        ];
        foreach ($schemas as $s) {
            $this->assertContains('KIT_SCHEMA_INVALID', $this->codes($this->mini('<p>{{props.a}}</p>', '.x{color:red}', [], $s, ['props' => []])), json_encode($s));
        }
        // fixture 不符合 schema
        $files = $this->example('section');
        $fx = json_decode($files['fixture.json'], true);
        $fx['props']['height'] = 99999;
        $files['fixture.json'] = json_encode($fx, JSON_UNESCAPED_UNICODE);
        $this->assertContains('KIT_FIXTURE_INVALID', $this->codes($files));
        $fx['props']['height'] = 480;
        $fx['props']['slides'][0]['image'] = 'pkg:images/none.png';
        $files['fixture.json'] = json_encode($fx, JSON_UNESCAPED_UNICODE);
        $this->assertContains('KIT_FIXTURE_INVALID', $this->codes($files));
        $fx['props']['slides'][0]['image'] = 'javascript:alert(1)';
        $files['fixture.json'] = json_encode($fx, JSON_UNESCAPED_UNICODE);
        $this->assertContains('KIT_FIXTURE_INVALID', $this->codes($files));
        // 缺截图
        $files = $this->example('section');
        unset($files['screenshots/mobile.png']);
        $this->assertContains('KIT_FILE_MISSING', $this->codes($files));
        // 模板与 variants 不一致
        $files = $this->example('section');
        unset($files['templates/split.mustache']);
        $this->assertContains('KIT_FILE_MISSING', $this->codes($files));
        $files = $this->example('section');
        $files['templates/extra.mustache'] = '<p></p>';
        $this->assertContains('KIT_FILE_UNEXPECTED', $this->codes($files));
        // 行为没声明
        $files = $this->example('section');
        $m = json_decode($files['manifest.json'], true);
        $m['behaviors'] = ['carousel'];
        $files['manifest.json'] = json_encode($m, JSON_UNESCAPED_UNICODE);
        $this->assertContains('TPL_BEHAVIOR_INVALID', $this->codes($files));
    }

    private function rawZip(array $files): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'kz');
        $z = new ZipArchive;
        $z->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE);
        foreach ($files as $p => $d) {
            $z->addFromString($p, $d);
        }
        $z->close();
        $out = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $out;
    }
}
