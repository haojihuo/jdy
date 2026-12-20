<?php

namespace Tests\Feature\SitePartnerKit;

use App\SitePartnerKit\Css\CssFilter;
use App\SitePartnerKit\Css\CssValue;
use App\SitePartnerKit\Package\KitIssues;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Q2 安全：CSS 注入（外链 / 数据外带 / 脚本 / 转义绕过 / 遮罩劫持 / 跳出作用域）。
 */
class SitePartnerKitCssSecurityTest extends TestCase
{
    private function filter(string $css, string $mode = 'section', ?KitIssues &$issues = null): ?string
    {
        $issues = new KitIssues;

        return (new CssFilter([
            'mode' => $mode, 'scope' => '.sec-pk7_x_1', 'prefix' => 'pk7_x_1-',
            'images' => ['images/a.png' => true],
            'resolve' => static fn (string $r): string => str_starts_with($r, 'images/') ? 'static/sections/pk7_x_1/'.$r : 'static/'.substr($r, 7),
        ], $issues))->filter($css);
    }

    /** @return array<string, array{string, string}> */
    public static function rejected(): array
    {
        return [
            '@import' => ['@import url(https://evil/x.css);', 'CSS_AT_RULE_FORBIDDEN'],
            '@IMPORT 大写' => ['@IMPORT "x.css";', 'CSS_AT_RULE_FORBIDDEN'],
            '@font-face' => ['@font-face{font-family:x;src:url(https://evil/f.woff)}', 'CSS_AT_RULE_FORBIDDEN'],
            '@charset' => ['@charset "utf-8";', 'CSS_AT_RULE_FORBIDDEN'],
            '@namespace' => ['@namespace svg url(http://www.w3.org/2000/svg);', 'CSS_AT_RULE_FORBIDDEN'],
            '@layer' => ['@layer a{.x{color:red}}', 'CSS_AT_RULE_FORBIDDEN'],
            '外链图片' => ['.a{background:url(https://evil/x.png)}', 'CSS_URL_FORBIDDEN'],
            '协议相对' => ['.a{background:url(//evil/x.png)}', 'CSS_URL_FORBIDDEN'],
            'data URI' => ['.a{background:url("data:image/svg+xml,<svg onload=alert(1)>")}', 'CSS_CHAR_FORBIDDEN'],
            'data URI 2' => ['.a{background:url(data:text/html;base64,PHNjcmlwdD4=)}', 'CSS_SYNTAX'],
            'javascript url' => ['.a{background:url(javascript:alert(1))}', 'CSS_PROPERTY_FORBIDDEN'],
            '包里没有的图' => ['.a{background:url(images/none.png)}', 'CSS_URL_FORBIDDEN'],
            '路径穿越' => ['.a{background:url(images/../../.env)}', 'CSS_URL_FORBIDDEN'],
            'behavior' => ['.a{behavior:url(x.htc)}', 'CSS_PROPERTY_FORBIDDEN'],
            '-moz-binding' => ['.a{-moz-binding:url(x.xml#xss)}', 'CSS_PROPERTY_FORBIDDEN'],
            'expression' => ['.a{width:expression(alert(1))}', 'CSS_PROPERTY_FORBIDDEN'],
            'progid' => ['.a{filter:progid:DXImageTransform.Microsoft.Alpha(opacity=50)}', 'CSS_PROPERTY_FORBIDDEN'],
            'image-set 夹带外链' => ['.a{background:image-set("https://evil/x.png" 1x)}', 'CSS_FUNCTION_FORBIDDEN'],
            '-webkit-image-set' => ['.a{background:-webkit-image-set("x.png" 1x)}', 'CSS_FUNCTION_FORBIDDEN'],
            'attr()' => ['.a::after{content:attr(data-token)}', 'CSS_FUNCTION_FORBIDDEN'],
            'env()' => ['.a{padding:env(safe-area-inset-top)}', 'CSS_FUNCTION_FORBIDDEN'],
            '反斜杠转义 url' => ['.a{background:\75 rl(https://evil)}', 'CSS_CHAR_FORBIDDEN'],
            '反斜杠转义 @import' => ['@\69mport "x.css";', 'CSS_CHAR_FORBIDDEN'],
            '闭合 style 标签' => ['.a{color:red}</style><script>alert(1)</script>', 'CSS_CHAR_FORBIDDEN'],
            '控制字符' => [".a{color:red\x00}", 'CSS_CHAR_FORBIDDEN'],
            '注释拆属性名' => ['.a{col/**/or:red}', 'CSS_PROPERTY_FORBIDDEN'],
            '注释没闭合' => ['.a{color:red} /* x', 'CSS_SYNTAX'],
            '花括号不成对' => ['.a{color:red', 'CSS_SYNTAX'],
            '多余花括号' => ['.a{color:red}}', 'CSS_SYNTAX'],
            '括号不成对' => ['.a{width:calc(1px + 2px}', 'CSS_SYNTAX'],
            '字符串没闭合' => ['.a::after{content:"x}', 'CSS_SYNTAX'],
            '嵌套写法' => ['.a{.b{color:red}}', 'CSS_SYNTAX'],
            'fixed 遮罩' => ['.a{position:fixed;inset:0;z-index:40}', 'CSS_PROPERTY_FORBIDDEN'],
            'z-index 过大' => ['.a{z-index:2147483647}', 'CSS_PROPERTY_FORBIDDEN'],
            '选 body' => ['body{display:none}', 'CSS_SELECTOR_FORBIDDEN'],
            '选 html' => ['html .a{color:red}', 'CSS_SELECTOR_FORBIDDEN'],
            ':root' => [':root{--p:red}', 'CSS_SELECTOR_FORBIDDEN'],
            '& 写在中间' => ['.a &{color:red}', 'CSS_SELECTOR_FORBIDDEN'],
            '@media 条件夹带' => ['@media (min-width:url(x)){.a{color:red}}', 'CSS_SYNTAX'],
            '@media 嵌套过深' => ['@media screen{@supports (display:grid){@media print{.a{color:red}}}}', 'CSS_AT_RULE_FORBIDDEN'],
            '未知伪类函数' => ['.a:has(.b){color:red}', 'CSS_FUNCTION_FORBIDDEN'],
        ];
    }

    #[DataProvider('rejected')]
    public function test_rejects(string $css, string $code): void
    {
        $out = $this->filter($css, 'section', $issues);
        $this->assertNull($out, $css);
        $this->assertContains($code, $issues->codes(), $css.' → '.json_encode($issues->errors, JSON_UNESCAPED_UNICODE));
    }

    public function test_scoping_and_rewrite(): void
    {
        $out = $this->filter(<<<'CSS'
/* 注释会被去掉 */
& { padding: 10px }
&.v-wide .t, .card > .t:hover { color: var(--p) !important; }
.bg { background: url("images/a.png") no-repeat center / cover; }
.st { background-image: url('static:themes/steady-blue/hero.png'); }
.spin { animation: spin 2s linear infinite; }
@keyframes spin { from { transform: rotate(0deg) } to { transform: rotate(360deg) } }
@media (max-width: 768px) { .card { display: block } }
.a:not(.b):nth-child(2n+1) { margin: 0 }
CSS);
        $this->assertNotNull($out);
        $this->assertStringNotContainsString('注释', (string) $out);
        $this->assertStringContainsString('.sec-pk7_x_1{padding:10px}', (string) $out);
        $this->assertStringContainsString('.sec-pk7_x_1.v-wide .t,.sec-pk7_x_1 .card > .t:hover{color:var(--p)!important}', (string) $out);
        $this->assertStringContainsString('url("static/sections/pk7_x_1/images/a.png")', (string) $out);
        $this->assertStringContainsString('url("static/themes/steady-blue/hero.png")', (string) $out);
        $this->assertStringContainsString('animation:pk7_x_1-spin 2s', (string) $out);
        $this->assertStringContainsString('@keyframes pk7_x_1-spin{', (string) $out);
        $this->assertStringContainsString('@media (max-width: 768px){.sec-pk7_x_1 .card{display:block}}', (string) $out);
        $this->assertStringContainsString('.sec-pk7_x_1 .a:not(.b):nth-child(2n+1)', (string) $out);
    }

    public function test_theme_mode_is_global_but_still_filtered(): void
    {
        $out = $this->filter(':root{--shadow:0 2px 4px rgba(0,0,0,.1)} body{margin:0} .nav{position:fixed;top:0;z-index:999}', 'theme');
        $this->assertNotNull($out);
        $this->assertStringContainsString(':root{--shadow:0 2px 4px rgba(0,0,0,.1)}', (string) $out);
        $this->assertStringContainsString('body{margin:0}', (string) $out);
        $this->assertNull($this->filter('body{background:url(https://evil/x.png)}', 'theme', $issues));
        $this->assertContains('CSS_URL_FORBIDDEN', $issues->codes());
        $this->assertNull($this->filter('@import "x.css";', 'theme', $issues));
    }

    public function test_css_values(): void
    {
        foreach (['#fff', '#1F5FBF', '#11223344', '12px', '-1.5em', '50%', '0', '300ms'] as $ok) {
            $this->assertTrue(CssValue::safe($ok), $ok);
        }
        foreach (['red;background:url(x)', 'expression(1)', '1px}', 'url(x)', 'var(--a)', '#ggg', '10px 20px', ''] as $bad) {
            $this->assertFalse(CssValue::safe($bad), $bad);
        }
        foreach (['0 2px 8px rgba(0,0,0,.1)', 'var(--p)', '"Noto Sans SC", sans-serif', '4px', 'bold'] as $ok) {
            $this->assertTrue(CssValue::token($ok), $ok);
        }
        foreach (['url(https://evil)', 'red;}body{display:none', 'expression(alert(1))', 'attr(x)', '</style>'] as $bad) {
            $this->assertFalse(CssValue::token($bad), $bad);
        }
    }

    public function test_size_limit(): void
    {
        $this->assertNull($this->filter(str_repeat('.a{color:red}', 10000), 'section', $issues));
        $this->assertContains('CSS_TOO_LARGE', $issues->codes());
    }
}
