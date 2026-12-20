<?php

namespace Tests\Feature\SectionsKit;

/**
 * S2 区块库自检：目录完整性 / 模板静态检查 / fixture 按 schema 校验 / 全矩阵渲染 / XSS / 画廊生成。
 * 既被 tests/Feature/SectionsLibraryTest.php（PHPUnit）调用，也被 run.php（命令行，无 Laravel 应用时）调用。
 */
class SectionsSuite
{
    public MiniRenderer $r;
    public string $res;

    /** 允许出现 {!! !!} 的表达式（其余一律用 {{ }} 转义） */
    private const RAW_ALLOW = [
        '$h->rich(', '$__ic[$ic_name]', '$css', '$head_extra', '$header', '$content', '$footer', '$body', 'implode(";", $__ov)',
    ];

    public function __construct(string $resourcesRoot, string $cacheDir)
    {
        $this->res = rtrim($resourcesRoot, '/');
        $this->r = new MiniRenderer($this->res, $cacheDir);
    }

    public function site(): array
    {
        return json_decode(file_get_contents($this->res . '/sections/_shared/site.fixture.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** 1. 目录与元数据完整性 */
    public function checkStructure(): array
    {
        $errs = [];
        $types = $this->r->sectionTypes();
        if (count($types) !== 18) {
            $errs[] = '区块数应为 18，实际 ' . count($types);
        }
        foreach ($types as $t) {
            $s = $this->r->schema($t);
            $m = $s['x-section'] ?? null;
            foreach (['title', 'description'] as $k) {
                if (!preg_match('/\p{Han}/u', (string) ($s[$k] ?? ''))) {
                    $errs[] = "$t: schema.$k 需中文";
                }
            }
            if (!$m || ($m['type'] ?? '') !== $t) {
                $errs[] = "$t: x-section.type 不符";
                continue;
            }
            foreach (['owner', 'price_mode', 'status', 'version', 'default_variant'] as $k) {
                if (empty($m[$k])) {
                    $errs[] = "$t: x-section.$k 缺失";
                }
            }
            if (($s['additionalProperties'] ?? null) !== false) {
                $errs[] = "$t: 顶层必须 additionalProperties:false";
            }
            $files = array_map(fn ($f) => basename($f, '.blade.php'), glob($this->res . "/sections/$t/variants/*.blade.php"));
            $keys = array_column($m['variants'], 'key');
            sort($files);
            $k2 = $keys;
            sort($k2);
            if ($files !== $k2) {
                $errs[] = "$t: variants 目录与 x-section.variants 不一致";
            }
            if (!in_array($m['default_variant'], $keys, true)) {
                $errs[] = "$t: default_variant 不在变体内";
            }
            foreach (['style.css', 'fixture.json'] as $f) {
                if (!is_file($this->res . "/sections/$t/$f")) {
                    $errs[] = "$t: 缺 $f";
                }
            }
            $this->walkTitles($s, $t, '$', $errs);
        }
        foreach (['steady-blue', 'tech-dark', 'clean-white'] as $th) {
            foreach (['theme.json', 'layout.blade.php', 'tokens.css'] as $f) {
                if (!is_file($this->res . "/themes/$th/$f")) {
                    $errs[] = "theme $th: 缺 $f";
                }
            }
        }
        return $errs;
    }

    private function walkTitles(array $schema, string $t, string $path, array &$errs): void
    {
        foreach ($schema['properties'] ?? [] as $k => $p) {
            if (!preg_match('/\p{Han}/u', (string) ($p['title'] ?? ''))) {
                $errs[] = "$t: $path.$k 缺中文 title";
            }
            if (($p['type'] ?? '') === 'object') {
                if (($p['additionalProperties'] ?? null) !== false) {
                    $errs[] = "$t: $path.$k 需 additionalProperties:false";
                }
                $this->walkTitles($p, $t, "$path.$k", $errs);
            }
            if (($p['type'] ?? '') === 'array') {
                $it = $p['items'] ?? [];
                if (($it['additionalProperties'] ?? null) !== false) {
                    $errs[] = "$t: $path.$k.items 需 additionalProperties:false";
                }
                if (!isset($p['maxItems'])) {
                    $errs[] = "$t: $path.$k 需 maxItems";
                }
                $this->walkTitles($it, $t, "{$path}.{$k}[]", $errs);
            }
            if (($p['type'] ?? '') === 'string' && !isset($p['maxLength']) && !isset($p['enum'])) {
                $errs[] = "$t: $path.$k 需 maxLength";
            }
        }
    }

    /** 2. 模板静态检查：{!! !!} 白名单、@php 行内写法不得出现在块写法之前（Blade 会误配对） */
    public function checkTemplates(): array
    {
        $errs = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->res, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!str_ends_with($f->getFilename(), '.blade.php')) {
                continue;
            }
            $src = file_get_contents($f->getPathname());
            $rel = substr($f->getPathname(), strlen($this->res) + 1);
            $noComments = preg_replace('/\{\{--.*?--\}\}/s', '', $src);
            preg_match_all('/\{!!\s*(.*?)\s*!!\}/s', $noComments, $m);
            foreach ($m[1] as $expr) {
                $ok = false;
                foreach (self::RAW_ALLOW as $a) {
                    if (str_starts_with($expr, $a)) {
                        $ok = true;
                    }
                }
                if (!$ok) {
                    $errs[] = "$rel: 未授权的原样输出 {!! $expr !!}";
                }
            }
            $lastInline = null;
            if (preg_match_all('/(?<!@)@php(\s*\()?/', $noComments, $mm, PREG_OFFSET_CAPTURE)) {
                $seenInline = false;
                foreach ($mm[0] as $i => $hit) {
                    $inline = ($mm[1][$i][0] ?? '') !== '' && $mm[1][$i][1] !== -1;
                    if ($inline) {
                        $seenInline = true;
                    } elseif ($seenInline) {
                        $errs[] = "$rel: 行内 @php(...) 出现在块 @php 之前（Blade 会把它们误配对）";
                        break;
                    }
                }
            }
            if (preg_match('/<script[^>]+src=|<link[^>]+href=["\']https?:|@import|url\(\s*["\']?https?:/i', $noComments)) {
                $errs[] = "$rel: 引用了外部资源";
            }
        }
        foreach (glob($this->res . '/{sections/*,themes/*,views/site-pages}/*.css', GLOB_BRACE) as $css) {
            if (preg_match('/@import|url\(\s*["\']?(https?:)?\/\//i', file_get_contents($css))) {
                $errs[] = basename(dirname($css)) . '/' . basename($css) . ': 引用了外部资源';
            }
        }
        return $errs;
    }

    /** 3. 每个区块 fixture（含各变体合并后）按 schema 校验，items 按 x-section.source.item_fields 粗查 */
    public function checkFixtures(): array
    {
        $errs = [];
        foreach ($this->r->sectionTypes() as $t) {
            $s = $this->r->schema($t);
            foreach ($this->r->variants($t) as $v) {
                foreach (SchemaCheck::validate($this->r->fixtureProps($t, $v), $s, "$t/$v") as $e) {
                    $errs[] = $e;
                }
            }
            $items = $this->r->fixtureItems($t);
            if ($items !== null) {
                $fields = $s['x-section']['source']['item_fields'] ?? null;
                if (!$fields) {
                    $errs[] = "$t: fixture 有 items 但区块不支持数据来源";
                    continue;
                }
                foreach ($items as $i => $row) {
                    foreach ($row as $k => $_) {
                        if (!isset($fields[$k])) {
                            $errs[] = "$t: items[$i].$k 不在 item_fields 内";
                        }
                    }
                }
            }
        }
        return $errs;
    }

    /** 4. 全矩阵：区块 × 变体 × 主题 渲染（各主题整页包一层 layout） */
    public function renderMatrix(): array
    {
        $errs = [];
        $site = $this->site();
        $page = ['key' => 'home', 'title' => '首页'];
        $n = 0;
        foreach ($this->r->themeKeys() as $th) {
            if (str_starts_with($th, '_')) {
                continue;
            }
            foreach ($this->r->sectionTypes() as $t) {
                foreach ($this->r->variants($t) as $v) {
                    try {
                        $html = $this->r->renderPage($th, $site, $page, [[$t, $v, $this->r->fixtureProps($t, $v), $this->r->fixtureItems($t)]]);
                        if (strlen($html) < 500 || !str_contains($html, '</html>')) {
                            $errs[] = "$th/$t/$v: 输出异常";
                        }
                        $n++;
                    } catch (\Throwable $e) {
                        $errs[] = "$th/$t/$v: " . $e->getMessage();
                    }
                }
            }
        }
        return [$n, $errs];
    }

    /** 5. XSS：所有字符串参数、items、站点信息都塞入攻击载荷，检查输出 */
    public function xss(): array
    {
        $P = '"\'><script>alert(1)</script><img src=x onerror=alert(2)><svg onload=alert(3)>';
        $LINK = 'javascript:alert(4)';
        $RICH = '<p>ok</p><script>alert(5)</script><img src=x onerror=alert(6)><a href="javascript:alert(7)" onclick="alert(8)">x</a><iframe src="//evil.example"></iframe><p style="background:url(javascript:alert(9))">s</p>';
        $evilSite = $this->site();
        array_walk_recursive($evilSite, function (&$v, $k) use ($P) {
            if (is_string($v) && !in_array($k, ['base_url', 'lang', 'slug'], true)) {
                $v = $P;
            }
        });
        $evilSite['nav'][] = ['title' => $P, 'url' => $LINK, 'children' => [['title' => $P, 'url' => 'JaVaScRiPt:alert(10)'], ['title' => $P, 'url' => "java\tscript:alert(11)"]]];
        $evilSite['brand'] = ['logo' => $LINK, 'logo_text' => $P, 'primary' => 'red;}</style><script>alert(12)</script>', 'accent' => '#fff;x', 'font' => $P, 'favicon' => 'data:text/html,<script>alert(13)</script>'];
        $evilSite['contact']['email'] = 'a@b.c"><script>alert(14)</script>';
        $evilSite['contact']['lng'] = '1);alert(15';
        $evilSite['api'] = ['lead' => '/site-api/x/leads'];
        $page = ['key' => 'home"><script>alert(16)</script>', 'title' => $P, 'seo' => ['title' => $P, 'description' => $P, 'keywords' => $P]];
        $errs = [];
        $cases = 0;
        foreach ($this->r->sectionTypes() as $t) {
            $schema = $this->r->schema($t);
            $props = $this->evil($schema, $P, $LINK, $RICH);
            $items = null;
            if (isset($schema['x-section']['source']['item_fields'])) {
                $row = [];
                foreach ($schema['x-section']['source']['item_fields'] as $k => $f) {
                    $row[$k] = in_array($f['type'], ['link', 'image'], true) ? $LINK : $P;
                }
                $items = [$row, $row];
            }
            foreach ($this->r->variants($t) as $v) {
                foreach (['steady-blue', 'tech-dark', 'clean-white'] as $th) {
                    $cases++;
                    try {
                        $html = $this->r->renderPage($th, $evilSite, $page, [[$t, $v, $props, $items]]);
                        $sid = $this->r->renderSection($t, $v, $props, $items, $evilSite, $page, 'x"><script>alert(17)</script>');
                        foreach (array_merge($this->scan($html, true), $this->scan($sid, false)) as $e) {
                            $errs[] = "$th/$t/$v: $e";
                        }
                    } catch (\Throwable $e) {
                        $errs[] = "$th/$t/$v: 渲染异常 " . $e->getMessage();
                    }
                }
            }
        }
        // 子页面模板
        foreach (['list', 'detail', 'single'] as $tpl) {
            $cases++;
            try {
                $data = ['page' => $page + ['banner' => ['subtitle' => $P, 'image' => $LINK]], 'crumbs' => [['title' => $P, 'url' => $LINK], ['title' => $P, 'url' => $LINK]],
                    'list' => ['kind' => 'news', 'variant' => $P, 'items' => [['title' => $P, 'summary' => $P, 'date' => $P, 'image' => $LINK, 'url' => $LINK, 'category' => $P]],
                        'categories' => [['title' => $P, 'url' => $LINK, 'active' => true]], 'pagination' => ['current' => 1, 'total' => 2, 'prev' => $LINK, 'next' => $LINK, 'pages' => [['n' => $P, 'url' => $LINK]]]],
                    'record' => ['title' => $P, 'date' => $P, 'category' => $P, 'cover' => $LINK, 'body' => $RICH, 'meta' => [[$P, $P]], 'attachments' => [['title' => $P, 'url' => $LINK]], 'prev' => ['title' => $P, 'url' => $LINK], 'next' => $P, 'back' => ['title' => $P, 'url' => $LINK]],
                    'body' => ''];
                $html = $this->r->renderView("site-pages::$tpl", $data, $evilSite);
                foreach ($this->scan($html, false) as $e) {
                    $errs[] = "site-pages/$tpl: $e";
                }
            } catch (\Throwable $e) {
                $errs[] = "site-pages/$tpl: 渲染异常 " . $e->getMessage();
            }
        }
        return [$cases, $errs];
    }

    private function evil(array $schema, string $P, string $LINK, string $RICH)
    {
        $type = $schema['type'] ?? 'string';
        if ($type === 'object') {
            $o = [];
            foreach ($schema['properties'] ?? [] as $k => $p) {
                $o[$k] = $this->evil($p, $P, $LINK, $RICH);
            }
            return $o;
        }
        if ($type === 'array') {
            $one = $this->evil($schema['items'] ?? [], $P, $LINK, $RICH);
            return [$one, $one];
        }
        if ($type === 'integer' || $type === 'number') {
            return '1;}</style><script>alert(20)</script>';
        }
        if ($type === 'boolean') {
            return true;
        }
        return match ($schema['format'] ?? null) {
            'site-link' => $LINK,
            'image', 'media' => 'javascript:alert(21)',
            'richtext' => $RICH,
            default => $P,
        };
    }

    /** 扫描输出：除主题自带的一段脚本外不得有 <script>；不得有 on* 属性、javascript:/data: 链接、iframe/object/embed */
    private function scan(string $html, bool $fullPage): array
    {
        $errs = [];
        if (stripos($html, '<script>alert') !== false || preg_match('/<svg[^>]*onload/i', $html)) {
            $errs[] = '原样出现攻击脚本';
        }
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>' . ($fullPage ? $html : "<html><body>$html</body></html>"));
        libxml_clear_errors();
        $scripts = $doc->getElementsByTagName('script');
        $max = $fullPage ? 1 : 0;
        if ($scripts->length > $max) {
            $errs[] = "script 标签 {$scripts->length} 个";
        }
        foreach (['iframe', 'object', 'embed', 'base', 'form'] as $bad) {
            foreach ($doc->getElementsByTagName($bad) as $node) {
                if ($bad === 'form' && $node->getAttribute('data-lead') !== null && $node->hasAttribute('data-lead')) {
                    continue;
                }
                $errs[] = "出现 <$bad>";
            }
        }
        $xp = new \DOMXPath($doc);
        foreach ($xp->query('//@*') as $attr) {
            $n = strtolower($attr->nodeName);
            $v = strtolower(preg_replace('/[\s\x00-\x1f]+/', '', html_entity_decode($attr->nodeValue)));
            if (str_starts_with($n, 'on')) {
                $errs[] = "事件属性 $n";
            }
            if (in_array($n, ['href', 'src', 'action', 'poster', 'srcset', 'formaction', 'xlink:href'], true)
                && (str_contains($v, 'javascript:') || str_starts_with($v, 'data:text') || str_starts_with($v, 'vbscript:'))) {
                $errs[] = "危险链接 $n=" . substr($attr->nodeValue, 0, 40);
            }
            if ($n === 'style' && (str_contains($v, 'javascript:') || str_contains($v, '<') || str_contains($v, 'expression('))) {
                $errs[] = 'style 属性注入';
            }
        }
        foreach ($doc->getElementsByTagName('style') as $st) {
            if (preg_match('/<|javascript:|expression\(/i', $st->textContent)) {
                $errs[] = '<style> 内容注入';
            }
        }
        return array_values(array_unique($errs));
    }
}
