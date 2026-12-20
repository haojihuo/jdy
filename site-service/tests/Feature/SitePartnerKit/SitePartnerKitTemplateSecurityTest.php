<?php

namespace Tests\Feature\SitePartnerKit;

use App\SitePartnerKit\Package\KitIssues;
use App\SitePartnerKit\Render\KitSectionRenderer;
use App\SitePartnerKit\Template\KitRenderBudget;
use App\SitePartnerKit\Template\TemplateCompiler;
use App\SitePartnerKit\Template\TemplateRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Q2 安全：服务商模板不能变成代码执行或 XSS 通道（契约 29 §3「服务商包里的模板注入 / 夹带脚本」）。
 * 一类是**编译期拒绝**（写法本身不允许），一类是**渲染期中和**（客户填的参数是恶意值）。
 */
class SitePartnerKitTemplateSecurityTest extends TestCase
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

    private function compileCodes(string $tpl, array $images = []): array
    {
        $issues = new KitIssues;
        (new TemplateCompiler($issues, 't.mustache', $images))->compile($tpl);

        return $issues->codes();
    }

    private function render(string $tpl, array $props, array $items = []): string
    {
        $issues = new KitIssues;
        $c = (new TemplateCompiler($issues, 't.mustache', ['images/a.png' => true]))->compile($tpl);
        $this->assertNotNull($c, json_encode($issues->errors, JSON_UNESCAPED_UNICODE));

        return KitSectionRenderer::render('pk7_t_1', 'v', ['variants' => ['v' => $c['ast']]], [
            'props' => $props, 'items' => $items, 'section' => ['id' => 's1'],
        ], null, true);
    }

    /** @return array<string, array{string, string}> */
    public static function rejected(): array
    {
        return [
            'script 标签' => ['<script>alert(1)</script>', 'TPL_HTML_TAG_FORBIDDEN'],
            'SCRIPT 大写' => ['<SCRIPT>alert(1)</SCRIPT>', 'TPL_HTML_INVALID'],
            '事件属性' => ['<div onclick="alert(1)">x</div>', 'TPL_HTML_ATTR_FORBIDDEN'],
            '事件属性 onerror' => ['<img src="{{img:props.i}}" onerror="alert(1)">', 'TPL_HTML_ATTR_FORBIDDEN'],
            '三括号不转义' => ['<p>{{{props.t}}}</p>', 'TPL_TAG_FORBIDDEN'],
            '& 不转义' => ['<p>{{&props.t}}</p>', 'TPL_TAG_FORBIDDEN'],
            '包含文件' => ['<p>{{> /etc/passwd}}</p>', 'TPL_TAG_FORBIDDEN'],
            '继承' => ['{{< layout}}{{/layout}}', 'TPL_TAG_FORBIDDEN'],
            '改定界符' => ['{{=<% %>=}}<p><%props.t%></p>', 'TPL_TAG_FORBIDDEN'],
            '未知帮助函数' => ['<p>{{php:system}}</p>', 'TPL_HELPER_UNKNOWN'],
            '函数调用样式' => ['<p>{{ system("id") }}</p>', 'TPL_SYNTAX'],
            'javascript 链接' => ['<a href="javascript:alert(1)">x</a>', 'TPL_URL_FORBIDDEN'],
            '实体编码的 javascript' => ['<a href="&#106;avascript:alert(1)">x</a>', 'TPL_URL_FORBIDDEN'],
            '写死外链' => ['<a href="https://evil.example/">x</a>', 'TPL_URL_FORBIDDEN'],
            'href 不走 url:' => ['<a href="{{props.l}}">x</a>', 'TPL_URL_FORBIDDEN'],
            'href 拼接' => ['<a href="https://x/{{url:props.l}}">x</a>', 'TPL_URL_FORBIDDEN'],
            'src 写死' => ['<img src="https://evil/x.png">', 'TPL_URL_FORBIDDEN'],
            '属性名位置放变量' => ['<div {{props.attr}}>x</div>', 'TPL_CONTEXT_FORBIDDEN'],
            '标签名放变量' => ['<{{props.tag}}>x</div>', 'TPL_CONTEXT_FORBIDDEN'],
            '区段半开标签属性' => ['<div {{#props.x}}class="a"{{/props.x}}>x</div>', 'TPL_CONTEXT_FORBIDDEN'],
            '没引号的属性值' => ['<div class={{props.c}}>x</div>', 'TPL_HTML_INVALID'],
            '单引号属性值' => ["<div class='{{props.c}}'>x</div>", 'TPL_HTML_INVALID'],
            'iframe' => ['<iframe src="https://evil"></iframe>', 'TPL_HTML_TAG_FORBIDDEN'],
            'svg' => ['<svg onload="alert(1)"></svg>', 'TPL_HTML_TAG_FORBIDDEN'],
            'style 标签' => ['<style>body{display:none}</style>', 'TPL_HTML_TAG_FORBIDDEN'],
            'form' => ['<form action="https://evil"><input name="p"></form>', 'TPL_HTML_TAG_FORBIDDEN'],
            'base' => ['<base href="https://evil/">', 'TPL_HTML_TAG_FORBIDDEN'],
            'meta 跳转' => ['<meta http-equiv="refresh" content="0;url=https://evil">', 'TPL_HTML_TAG_FORBIDDEN'],
            'object' => ['<object data="x.swf"></object>', 'TPL_HTML_TAG_FORBIDDEN'],
            'HTML 注释' => ['<!--[if IE]><script>alert(1)</script><![endif]-->', 'TPL_HTML_INVALID'],
            '注释拼出 script' => ['<scr{{! x }}ipt>alert(1)</script>', 'TPL_HTML_TAG_FORBIDDEN'],
            '注释拼出 href' => ['<a hr{{! x }}ef="javascript:alert(1)">x</a>', 'TPL_URL_FORBIDDEN'],
            '区段拼出标签名' => ['<b{{#props.a}}{{/props.a}}r>', 'TPL_CONTEXT_FORBIDDEN'],
            '逃出区块外层' => ['</section><script>alert(1)</script>', 'TPL_UNBALANCED'],
            '区段半开 HTML' => ['{{#props.x}}<div>{{/props.x}}</div>', 'TPL_UNBALANCED'],
            '没闭合' => ['<div><p>x</p>', 'TPL_UNBALANCED'],
            '区段没闭合' => ['{{#props.x}}<p>x</p>', 'TPL_UNBALANCED'],
            '区段名不对' => ['{{#props.x}}<p>x</p>{{/props.y}}', 'TPL_UNBALANCED'],
            'target 没 rel' => ['<a href="{{url:props.l}}" target="_blank">x</a>', 'TPL_HTML_ATTR_FORBIDDEN'],
            'style 外链 url' => ['<div style="background:url(https://evil/x.png)">x</div>', 'CSS_URL_FORBIDDEN'],
            'style behavior' => ['<div style="behavior:url(x.htc)">x</div>', 'CSS_URL_FORBIDDEN'],
            'style expression' => ['<div style="width:expression(alert(1))">x</div>', 'CSS_PROPERTY_FORBIDDEN'],
            'style fixed 遮罩' => ['<div style="position:fixed;inset:0">x</div>', 'CSS_PROPERTY_FORBIDDEN'],
            'style 属性名放变量' => ['<div style="{{props.p}}:red">x</div>', 'TPL_CONTEXT_FORBIDDEN'],
            'style 里 url 放普通变量' => ['<div style="background:url({{props.u}})">x</div>', 'TPL_CONTEXT_FORBIDDEN'],
            '未知 data 属性' => ['<div data-src="x">x</div>', 'TPL_BEHAVIOR_INVALID'],
            '行为属性放变量' => ['<div data-jdy-carousel="{{props.x}}">x</div>', 'TPL_BEHAVIOR_INVALID'],
            '行为按钮不是 button' => ['<div data-jdy-carousel><a href="#a" data-jdy-next>x</a></div>', 'TPL_BEHAVIOR_INVALID'],
            '灯箱没 href' => ['<span data-jdy-lightbox>x</span>', 'TPL_BEHAVIOR_INVALID'],
            'rich 放在属性里' => ['<div title="{{rich:props.b}}">x</div>', 'TPL_CONTEXT_FORBIDDEN'],
            'url 放在正文' => ['<p>{{url:props.l}}</p>', 'TPL_CONTEXT_FORBIDDEN'],
            '包内图片不存在' => ['<img src="{{pkg:images/none.png}}">', 'TPL_PKG_MISSING'],
            '包内图片路径穿越' => ['<img src="{{pkg:../../.env}}">', 'TPL_SYNTAX'],
            '控制字符' => ["<p>a\x00b</p>", 'KIT_ENCODING'],
            'id 属性（DOM 覆盖）' => ['<div id="sec-hero">x</div>', 'TPL_HTML_ATTR_FORBIDDEN'],
            'name 属性' => ['<a name="x" href="#a">x</a>', 'TPL_HTML_ATTR_FORBIDDEN'],
            '裸 &' => ['<p>a & b</p>', 'TPL_HTML_INVALID'],
            '正文里 <' => ['<p>a < b</p>', 'TPL_HTML_INVALID'],
            'tabindex 放大值' => ['<div tabindex="99">x</div>', 'TPL_HTML_ATTR_FORBIDDEN'],
            'button type submit' => ['<button type="submit">x</button>', 'TPL_HTML_ATTR_FORBIDDEN'],
        ];
    }

    #[DataProvider('rejected')]
    public function test_compile_rejects(string $tpl, string $code): void
    {
        $this->assertContains($code, $this->compileCodes($tpl, ['images/a.png' => true]), $tpl);
    }

    public function test_deep_nesting_rejected(): void
    {
        $tpl = str_repeat('{{#a}}', 9).'x'.str_repeat('{{/a}}', 9);
        $this->assertContains('TPL_SYNTAX', $this->compileCodes($tpl));
    }

    public function test_hostile_values_are_neutralized(): void
    {
        $tpl = '<div class="c {{props.cls}}" title="{{props.t}}">'
            .'<h2>{{props.t}}</h2><p>{{nl2br:props.t}}</p><div class="r">{{rich:props.body}}</div>'
            .'<a class="b" href="{{url:props.link}}">go</a>'
            .'<img src="{{img:props.img}}" alt="{{props.t}}">'
            .'<span style="color:{{props.color}};width:{{props.w}}px">s</span>'
            .'<i style="background-image:url({{img:props.img}})">i</i>'
            .'</div>';
        $evil = '"><script>alert(1)</script><img src=x onerror=alert(1)>`\'';
        $html = $this->render($tpl, [
            'cls' => '" onmouseover="alert(1)',
            't' => $evil,
            'body' => '<p onclick="alert(1)">ok<script>alert(2)</script><a href="javascript:alert(3)">x</a><iframe src="https://evil"></iframe><img src=x onerror=alert(4)></p>',
            'link' => 'javascript:alert(1)',
            'img' => 'javascript:alert(1)',
            'color' => 'red;background:url(https://evil/x.png)',
            'w' => '10px;position:fixed',
        ]);
        $low = strtolower($html);
        $this->assertStringNotContainsString('<script', $low);
        $this->assertStringNotContainsString('<iframe', $low);
        $this->assertStringNotContainsString('<img src=x', $low);
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8"?><body>'.$html.'</body>');
        $on = (new \DOMXPath($dom))->query("//@*[starts-with(name(), 'on')]");
        $this->assertSame(0, $on->length, '解析后的 DOM 里不能有任何事件属性');
        $this->assertSame(0, (new \DOMXPath($dom))->query('//script|//iframe')->length);
        $this->assertStringNotContainsString('javascript:', $low);
        $this->assertStringNotContainsString('https://evil', $low);
        $this->assertStringNotContainsString('position:fixed', $low);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('href="#"', $html);
        $this->assertStringContainsString('src=""', $html);
        $this->assertStringContainsString('style="color:;width:px"', $html);
        $this->assertStringContainsString('&#96;', $html, '反引号也转义');
        $this->assertStringContainsString('<p>ok', $html, '富文本白名单内容保留');
    }

    public function test_safe_values_render(): void
    {
        $html = $this->render('<a href="{{url:props.link}}" style="color:{{props.c}}">{{props.t}}</a><img src="{{pkg:images/a.png}}" alt="">', [
            'link' => 'https://example.com/a?b=1&c=2', 'c' => '#1F5FBF', 't' => 'A&B',
        ]);
        $this->assertStringContainsString('href="https://example.com/a?b=1&amp;c=2"', $html);
        $this->assertStringContainsString('style="color:#1F5FBF"', $html);
        $this->assertStringContainsString('A&amp;B', $html);
        $this->assertStringContainsString('<section id="sec-s1" class="sec sec-pk7_t_1 v-v jdy-kit"', $html);
    }

    public function test_context_has_no_callables_and_paths_cannot_escape(): void
    {
        // 上下文里塞 Closure / 对象：一律当空；路径找不到就是空
        $tpl = '<p>{{props.f}}|{{props.o}}|{{site.id}}|{{props.__construct}}|{{app}}|{{h}}|{{url}}</p>';
        $issues = new KitIssues;
        $c = (new TemplateCompiler($issues, 't', []))->compile($tpl);
        $this->assertNotNull($c);
        $out = (new TemplateRenderer([]))->render($c['ast'], ['props' => ['f' => fn () => 'CALLED', 'o' => new \ArrayObject(['x' => 1])], 'site' => ['id' => 99]]);
        $this->assertSame('<p>||99||||</p>', $out);
        // 渲染器给模板的 site 只有名字和联系方式，没有 id / 令牌 / 接口
        $html = $this->render('<p>{{site.id}}{{site.public_key}}{{site.api}}{{site.name}}</p>', []);
        $this->assertStringContainsString('<p></p>', $html);
    }

    public function test_render_budget_stops_loop_bombs(): void
    {
        $tpl = str_repeat('{{#a}}', 8).'x'.str_repeat('{{/a}}', 8);
        $issues = new KitIssues;
        $c = (new TemplateCompiler($issues, 't', []))->compile($tpl);
        $this->assertNotNull($c);
        $this->expectException(KitRenderBudget::class);
        (new TemplateRenderer([]))->render($c['ast'], ['a' => range(1, 24)]);
    }

    public function test_loops_and_meta(): void
    {
        $html = $this->render('<ul>{{#items}}<li class="{{#@first}}first{{/@first}}">{{@number}}.{{title}}{{^summary}}-{{/summary}}</li>{{/items}}</ul>{{^items}}<p>空</p>{{/items}}', [], [
            ['title' => 'A'], ['title' => '<B>', 'summary' => 's'],
        ]);
        $this->assertStringContainsString('<li class="first">1.A-</li><li class="">2.&lt;B&gt;</li>', $html);
        $this->assertStringNotContainsString('空', $html);
    }

    public function test_bridge_stub_is_fixed_and_rejects_bad_keys(): void
    {
        $stub = \App\SitePartnerKit\Render\KitBladeBridge::stub('pk7_tt_1', 'v');
        $this->assertStringContainsString("KitBladeBridge::render('pk7_tt_1', 'v', get_defined_vars())", $stub);
        $this->expectException(\RuntimeException::class);
        \App\SitePartnerKit\Render\KitBladeBridge::stub("pk7_t_1'); system('id'); ('", 'v');
    }
}
