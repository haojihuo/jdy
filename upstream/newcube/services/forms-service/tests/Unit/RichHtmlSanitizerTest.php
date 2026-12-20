<?php

namespace Tests\Unit;

use App\Support\FormRichTextValues;
use App\Support\RichHtmlSanitizer;
use DOMDocument;
use DOMElement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 富文本白名单（S05-03）。用例和真浏览器走查是同一份：audit/tests/XA/cases.json（由 gen-cases.mjs 生成）。
 * 这里核对「结果里没有白名单以外的东西」，真浏览器走查核对「结果真的不执行」。
 */
class RichHtmlSanitizerTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    private static function cases(string $kind): array
    {
        $all = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/rich-html-cases.json'), true, 512, JSON_THROW_ON_ERROR);

        return array_map(static fn (string $html): array => [$html], $all[$kind]);
    }

    public static function attacks(): array
    {
        return self::cases('attacks');
    }

    public static function benign(): array
    {
        return self::cases('benign');
    }

    #[DataProvider('attacks')]
    public function test_attack_leaves_nothing_dangerous(string $html): void
    {
        $out = RichHtmlSanitizer::clean($html);
        $this->assertSame([], self::dangerous($out), $out);
        $this->assertSame($out, RichHtmlSanitizer::clean($out), '清理两次结果要一样');
        // 编辑器取内容时把属性值原样拼回 HTML：照着拼一遍，仍然不能多出东西
        $this->assertSame([], self::dangerous(self::likeEditor($out)), self::likeEditor($out));
    }

    #[DataProvider('benign')]
    public function test_normal_content_is_unchanged(string $html): void
    {
        $this->assertSame($html, RichHtmlSanitizer::clean($html));
    }

    public function test_every_attack_mixed_into_normal_content_keeps_the_normal_part(): void
    {
        foreach (self::attacks() as $name => [$attack]) {
            $out = RichHtmlSanitizer::clean('<p style="color: red;">前文 a &amp; b</p>'.$attack);
            $this->assertStringStartsWith('<p style="color: red;">前文 a &amp; b</p>', $out, $name);
            $this->assertSame([], self::dangerous($out), $name.': '.$out);
        }
    }

    public function test_large_content_is_fast_and_broken_bytes_do_not_pass(): void
    {
        $big = str_repeat('<p style="text-align: center;"><span style="font-size: 16px;">正文 &nbsp; 一二三</span></p>', 20000)
            .'<p><img src="data:image/png;base64,'.str_repeat('QUJD', 500000).'" alt="图"/></p>';
        $start = microtime(true);
        $this->assertSame($big, RichHtmlSanitizer::clean($big));
        $this->assertLessThan(5.0, microtime(true) - $start);
        $out = RichHtmlSanitizer::clean($big.'<img src=x onerror=alert(1)>');
        $this->assertStringNotContainsString('onerror', $out);
        $this->assertStringContainsString('正文', $out);
        $this->assertGreaterThan(2000000, strlen($out), '大图不能在重建时丢掉');

        $this->assertSame([], self::dangerous(RichHtmlSanitizer::clean("<p>\xC0\xBCimg src=x onerror=alert(1)>\xFF</p><img src=\"x\xFF\" onerror=\"alert(1)\">")));
    }

    public function test_link_without_usable_address_becomes_plain_text(): void
    {
        $same = [
            '<p>前<a href="weixin://dl/business/?t=abc" target="_blank"><strong>微信</strong>打开</a>后</p>' => '<p>前<strong>微信</strong>打开后</p>',
            '<p><a href="javascript:alert(1)">链接</a></p>' => '<p>链接</p>',
            '<p><a href="" target="_blank">空</a><a href=" &nbsp;">白</a><a target="_blank">无</a></p>' => '<p>空白无</p>',
            '<p><a href="weixin://x">坏</a><a href="https://a.example/" target="_blank">好</a></p>' => '<p>坏<a href="https://a.example/" target="_blank">好</a></p>',
        ];
        foreach ($same as $in => $out) {
            $this->assertSame($out, RichHtmlSanitizer::clean($in));
            $this->assertSame($out, RichHtmlSanitizer::clean($out));
        }
        $inner = RichHtmlSanitizer::clean('<a href="weixin://x">字<img src=x onerror=alert(1)><script>alert(2)</script></a>');
        $this->assertSame('字<img src="x">', $inner, '留下的内容也要照常清理');
        foreach (self::attacks() as $name => [$attack]) {
            $this->assertDoesNotMatchRegularExpression('/<a(?=[\s>])(?![^>]*\shref="[^"]*[^"\s][^"]*")[^>]*>/i', RichHtmlSanitizer::clean($attack), $name);
        }
    }

    public function test_only_tags_narrows_the_list(): void
    {
        $this->assertSame('<p>a<img src="/x.png">b</p>', RichHtmlSanitizer::clean('<p>a<img/onerror=alert(1) src="/x.png"><a href="/x">b</a></p>', ['p', 'img']));
        $this->assertSame('', RichHtmlSanitizer::clean('<script>alert(1)</script>', ['p', 'script']), '不能借这个参数放进总白名单以外的标签');
    }

    public function test_only_rich_text_fields_are_cleaned_in_root_and_subform(): void
    {
        $bad = '<p>好</p><img src=x onerror=alert(1)>';
        $schema = [
            ['id' => 'f1', 'type' => 'rich_text', 'name' => 'intro', 'code' => 'intro_code'],
            ['id' => 'f2', 'type' => 'textarea', 'name' => 'memo'],
            ['id' => 's1', 'type' => 'subform', 'name' => 'items'],
            ['id' => 'f3', 'type' => 'rich_text', 'name' => 'note', 'parentId' => 's1'],
            ['id' => 'f4', 'type' => 'input_text', 'name' => 'intro', 'parentId' => 's1'],
        ];
        [$root, $subs] = FormRichTextValues::clean($schema, [
            ['intro_code' => $bad, 'intro' => $bad, 'f1' => $bad, 'memo' => $bad, 'n' => 3, 'note' => $bad],
            ['s1' => [['f3' => $bad, 'note' => $bad, 'intro' => $bad], ['f3' => null]], 'x' => null],
        ]);
        foreach (['intro_code', 'intro', 'f1'] as $k) {
            $this->assertSame('<p>好</p><img src="x">', $root[$k]);
        }
        $this->assertSame($bad, $root['memo'], '别的类型按文字显示，不改');
        $this->assertSame($bad, $root['note'], '子表的列名不作用到主表');
        $this->assertSame(['f3' => '<p>好</p><img src="x">', 'note' => '<p>好</p><img src="x">', 'intro' => $bad], $subs['s1'][0]);
        $this->assertSame(['f3' => null], $subs['s1'][1]);
        $this->assertNull($subs['x']);
        $this->assertSame([null, null], FormRichTextValues::clean($schema, [null, null]));
    }

    /** 改动确实接到了写入口上：照 FormInstanceWriteValuesTest 的办法调 prepareWriteValues */
    public function test_wired_into_every_instance_write(): void
    {
        // G3 12-19：接入 FormInstanceService 的补丁 99z-rich-text-safe.mjs 由 G1 负责；没打上之前这一条先跳过（打上后自动恢复检查）
        if (! str_contains((string) file_get_contents((new \ReflectionClass(\App\Domain\Forms\FormInstanceService::class))->getFileName()), 'jdy2-xa: rich text values')) {
            $this->markTestSkipped('等 99z-rich-text-safe.mjs 打到 FormInstanceService（G1）');
        }
        $class = new \ReflectionClass(\App\Domain\Forms\FormInstanceService::class);
        $args = array_map(function (\ReflectionParameter $p): object {
            $type = $p->getType();
            \assert($type instanceof \ReflectionNamedType);
            $real = [\App\Domain\Forms\FormReadonlyValueGuard::class, \App\Domain\Forms\FormNumberValueNormalizer::class, \App\Domain\Forms\FormSubmittedValueChecker::class];

            return in_array($type->getName(), $real, true) ? new ($type->getName()) : $this->createMock($type->getName());
        }, $class->getConstructor()->getParameters());
        $service = $class->newInstance(...$args);
        $schema = [['id' => 'f1', 'code' => 'c1', 'type' => 'rich_text'], ['id' => 's1', 'type' => 'subform'], ['id' => 'f2', 'code' => 'c2', 'type' => 'rich_text', 'parentId' => 's1']];
        foreach (['create', 'update', 'none'] as $mode) {
            [$root, $subs] = $class->getMethod('prepareWriteValues')->invoke($service, $schema, ['c1' => '<b>x</b><img src=x onerror=alert(1)>'], ['s1' => [['c2' => '<svg onload=alert(1)><i>y</i>']]], $mode);
            $this->assertSame('<b>x</b><img src="x">', $root['c1']);
            $this->assertSame([], self::dangerous($subs['s1'][0]['c2']));
            $this->assertStringNotContainsString('onload', $subs['s1'][0]['c2']);
        }
    }

    public function test_definition_default_value(): void
    {
        $bad = '<img src=x onerror=alert(1)>';
        $schema = ['fieldSchema' => [
            ['id' => 'f1', 'type' => 'rich_text', 'specialSettings' => ['defaultValue' => $bad, 'k' => 1]],
            ['id' => 'f2', 'type' => 'textarea', 'specialSettings' => ['defaultValue' => $bad]],
            ['id' => 'f3', 'type' => 'rich_text'],
        ], 'other' => $bad];
        $out = FormRichTextValues::cleanDefinition($schema);
        $this->assertSame(['defaultValue' => '<img src="x">', 'k' => 1], $out['fieldSchema'][0]['specialSettings']);
        $out['fieldSchema'][0] = $schema['fieldSchema'][0];
        $this->assertSame($schema, $out);
    }

    /** @return list<string> */
    private static function dangerous(string $html): array
    {
        if ($html === '') {
            return [];
        }
        $doc = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $bad = [];
        foreach ($doc->getElementsByTagName('*') as $el) {
            /** @var DOMElement $el */
            $tag = strtolower($el->nodeName);
            if (in_array($tag, ['script', 'style', 'svg', 'math', 'object', 'embed', 'base', 'meta', 'link', 'form', 'template', 'textarea', 'noscript', 'title'], true)) {
                $bad[] = $tag;
            }
            foreach ($el->attributes as $a) {
                $name = strtolower($a->nodeName);
                if (str_starts_with($name, 'on') || in_array($name, ['srcdoc', 'formaction', 'action', 'is', 'id', 'name', 'srcset', 'background'], true)) {
                    $bad[] = "$tag $name";
                }
                if (in_array($name, ['href', 'src', 'poster', 'data-href'], true)) {
                    $url = strtolower((string) preg_replace('/[\x00-\x20]/', '', html_entity_decode($name === 'data-href' ? rawurldecode($a->nodeValue) : $a->nodeValue, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                    if (preg_match('~^(?:(?:javascript|vbscript|file):|data:(?!image/|video/|audio/))~', $url) === 1 || ($tag === 'a' && str_starts_with($url, 'data:'))) {
                        $bad[] = "$tag $name=$url";
                    }
                }
                if ($tag === 'iframe' && $name === 'src' && preg_match('~^(?:https?:)?//(?:player\.bilibili\.com|v\.qq\.com|www\.bilibili\.com|player\.youku\.com)/~', $a->nodeValue) !== 1) {
                    $bad[] = 'iframe '.$a->nodeValue;
                }
            }
        }

        return $bad;
    }

    private static function likeEditor(string $html): string
    {
        return (string) preg_replace_callback('/ (src|alt|data-href|href|target|poster|width|height|class)="([^"]*)"/',
            static fn (array $m): string => ' '.$m[1].'="'.html_entity_decode($m[1] === 'data-href' ? rawurldecode($m[2]) : $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8').'"', $html);
    }
}
