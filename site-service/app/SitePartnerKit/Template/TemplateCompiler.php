<?php

namespace App\SitePartnerKit\Template;

use App\SitePartnerKit\Css\CssFilter;
use App\SitePartnerKit\Package\KitIssues;

/**
 * 受限 Mustache 子集编译器（Q2-包格式 §4）。两步：
 *   1. Mustache 词法 → 标签表（变量 / 区段 / 反向区段 / 结束 / 注释），禁三括号、& 、> < $ = 等一切能「不转义」「包含文件」「改定界符」的写法；
 *   2. 把每个标签换成占位符，对剩下的 HTML 做**严格**词法检查：标签白名单、属性白名单、双引号、成对闭合，
 *      并给每个变量标注它所在的输出上下文（正文 / 属性 / href / src / srcset / style 值 / style url）。
 *      渲染器按上下文选择转义与过滤方式——同一个变量放在不同位置，输出规则不同。
 *
 * 结果是一棵只含数据的 AST（数组），可以 JSON 存盘；渲染时不再解析模板文本。
 */
final class TemplateCompiler
{
    public const VERSION = 1;

    public const HELPERS = ['url', 'img', 'srcset', 'rich', 'nl2br', 'pkg'];

    public const MAX_TAGS = 2000;

    public const MAX_DEPTH = 8;

    public const TAGS = [
        'div', 'span', 'p', 'a', 'img', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'dl', 'dt', 'dd',
        'strong', 'em', 'b', 'i', 'u', 's', 'small', 'mark', 'sub', 'sup', 'br', 'hr', 'figure', 'figcaption',
        'blockquote', 'article', 'header', 'footer', 'nav', 'address', 'time',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption', 'button',
    ];

    public const VOID = ['br', 'hr', 'img'];

    public const GLOBAL_ATTRS = ['class', 'title', 'role', 'lang', 'dir', 'tabindex', 'style'];

    public const TAG_ATTRS = [
        'a' => ['href', 'target', 'rel'],
        'img' => ['src', 'srcset', 'sizes', 'alt', 'width', 'height', 'loading', 'decoding'],
        'td' => ['colspan', 'rowspan', 'scope'],
        'th' => ['colspan', 'rowspan', 'scope'],
        'time' => ['datetime'],
        'ol' => ['start', 'reversed'],
        'button' => ['type'],
    ];

    /** 行为属性（§6）：容器 / 子元素 */
    public const BEHAVIOR_ROOTS = ['data-jdy-carousel' => 'carousel', 'data-jdy-tabs' => 'tabs', 'data-jdy-accordion' => 'accordion', 'data-jdy-lightbox' => 'lightbox'];

    public const BEHAVIOR_ATTRS = [
        'data-jdy-carousel', 'data-jdy-autoplay', 'data-jdy-interval', 'data-jdy-slide', 'data-jdy-prev', 'data-jdy-next', 'data-jdy-dot',
        'data-jdy-tabs', 'data-jdy-tab', 'data-jdy-panel', 'data-jdy-accordion', 'data-jdy-toggle', 'data-jdy-lightbox',
    ];

    /** 必须放在 button 上的行为子元素 */
    private const BUTTON_ONLY = ['data-jdy-prev', 'data-jdy-next', 'data-jdy-dot', 'data-jdy-tab', 'data-jdy-toggle'];

    /** @var array<int, array<string, mixed>> id => token */
    private array $tok = [];

    /** @var array<int, string> 区段开头的位置签名 */
    private array $secSig = [];

    /** @var array<string, bool> */
    private array $behaviors = [];

    /** @var array<string, bool> */
    private array $pkgUsed = [];

    private int $attrSeq = 0;

    private string $flat = '';

    /** @param  array<string, bool>  $pkgImages  包内图片 {"images/a.png": true} */
    public function __construct(private readonly KitIssues $issues, private readonly string $file, private readonly array $pkgImages = []) {}

    /**
     * @return array{v: int, ast: list<array<string, mixed>>, behaviors: list<string>, pkg: list<string>}|null
     */
    public function compile(string $src): ?array
    {
        $before = $this->issues->errorCount();
        if (! mb_check_encoding($src, 'UTF-8')) {
            $this->issues->error('KIT_ENCODING', '模板不是 UTF-8', $this->file);

            return null;
        }
        if (str_starts_with($src, "\xEF\xBB\xBF")) {
            $src = substr($src, 3);
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $src, $m, PREG_OFFSET_CAPTURE) === 1) {
            $this->issues->error('KIT_ENCODING', '模板里有控制字符', $this->file, CssFilter::lineAt($src, (int) $m[0][1]));

            return null;
        }
        $tokens = $this->lex($src);
        if ($tokens === null) {
            return null;
        }
        $tree = $this->tree($tokens);
        if ($tree === null) {
            return null;
        }
        $this->html();
        if ($this->issues->errorCount() !== $before) {
            return null;
        }

        return [
            'v' => self::VERSION,
            'ast' => $this->annotate($tree),
            'behaviors' => array_keys($this->behaviors),
            'pkg' => array_keys($this->pkgUsed),
        ];
    }

    // ------------------------------------------------------------------ 1. Mustache 词法

    /** @return list<array<string, mixed>>|null */
    private function lex(string $src): ?array
    {
        $out = [];
        $pos = 0;
        $len = strlen($src);
        $id = 0;
        while ($pos < $len) {
            $open = strpos($src, '{{', $pos);
            if ($open === false) {
                $out[] = ['k' => 'text', 'v' => substr($src, $pos)];
                break;
            }
            if ($open > $pos) {
                $out[] = ['k' => 'text', 'v' => substr($src, $pos, $open - $pos)];
            }
            $line = CssFilter::lineAt($src, $open);
            if (($src[$open + 2] ?? '') === '{') {
                $this->issues->error('TPL_TAG_FORBIDDEN', '不允许三括号 {{{ }}}（不转义输出）', $this->file, $line);

                return null;
            }
            $close = strpos($src, '}}', $open + 2);
            if ($close === false) {
                $this->issues->error('TPL_SYNTAX', '{{ 没有对应的 }}', $this->file, $line);

                return null;
            }
            $inner = substr($src, $open + 2, $close - $open - 2);
            $pos = $close + 2;
            if (++$id > self::MAX_TAGS) {
                $this->issues->error('TPL_SYNTAX', '模板标签太多（上限 '.self::MAX_TAGS.'）', $this->file, $line);

                return null;
            }
            if (str_contains($inner, '{{')) {
                $this->issues->error('TPL_SYNTAX', '标签里不能再套 {{', $this->file, $line);

                return null;
            }
            $sigil = $inner[0] ?? '';
            if ($sigil === '!') {
                $out[] = ['k' => 'comment', 'nl' => substr_count($inner, "\n"), 'id' => $id, 'line' => $line];

                continue;
            }
            if (str_contains($inner, "\n") || str_contains($inner, "\r")) {
                $this->issues->error('TPL_SYNTAX', '标签不能跨行', $this->file, $line);

                return null;
            }
            if (in_array($sigil, ['&', '>', '<', '=', '$', '{', '}'], true)) {
                $this->issues->error('TPL_TAG_FORBIDDEN', '不允许 {{'.$sigil.' … }}（不转义 / 包含文件 / 改定界符都不支持）', $this->file, $line);

                return null;
            }
            if ($sigil === '#' || $sigil === '^' || $sigil === '/') {
                $name = $this->name(trim(substr($inner, 1)), $line);
                if ($name === null) {
                    return null;
                }
                $out[] = ['k' => $sigil === '/' ? 'close' : 'open', 'inv' => $sigil === '^', 'n' => $name, 'raw' => trim(substr($inner, 1)), 'id' => $id, 'line' => $line];

                continue;
            }
            $raw = trim($inner);
            $helper = null;
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_-]*)\s*:\s*(.*)$/', $raw, $hm) === 1) {
                $helper = strtolower($hm[1]);
                if (! in_array($helper, self::HELPERS, true)) {
                    $this->issues->error('TPL_HELPER_UNKNOWN', '不认识的写法 '.mb_substr($hm[1], 0, 20).':（只有 url img srcset rich nl2br pkg）', $this->file, $line);

                    return null;
                }
                $raw = trim($hm[2]);
            }
            if ($helper === 'pkg') {
                if (preg_match('#^images/[a-z0-9][a-z0-9_-]{0,59}\.(png|jpg|jpeg|webp|gif)$#', $raw) !== 1) {
                    $this->issues->error('TPL_SYNTAX', '{{pkg:…}} 只能写包内图片 images/<文件名>', $this->file, $line);

                    return null;
                }
                if (! isset($this->pkgImages[$raw])) {
                    $this->issues->error('TPL_PKG_MISSING', '包里没有这张图：'.$raw, $this->file, $line);

                    return null;
                }
                $this->pkgUsed[$raw] = true;
                $out[] = ['k' => 'var', 'h' => 'pkg', 'n' => ['kind' => 'lit', 'v' => $raw], 'id' => $id, 'line' => $line];

                continue;
            }
            $name = $this->name($raw, $line);
            if ($name === null) {
                return null;
            }
            $out[] = ['k' => 'var', 'h' => $helper, 'n' => $name, 'id' => $id, 'line' => $line];
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private function name(string $raw, int $line): ?array
    {
        if ($raw === '.') {
            return ['kind' => 'dot'];
        }
        if (in_array($raw, ['@index', '@number', '@first', '@last'], true)) {
            return ['kind' => 'meta', 'v' => substr($raw, 1)];
        }
        if (strlen($raw) <= 160 && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,31}(?:\.(?:[A-Za-z_][A-Za-z0-9_]{0,31}|[0-9]{1,2}))*$/', $raw) === 1) {
            $segs = explode('.', $raw);
            if (count($segs) <= 8) {
                return ['kind' => 'path', 'v' => $segs];
            }
        }
        $this->issues->error('TPL_SYNTAX', '变量名写法不对：'.mb_substr($raw, 0, 40).'（只能是 a.b.c、.、@index 之类）', $this->file, $line);

        return null;
    }

    /**
     * 区段成对 + 嵌套深度；同时生成扁平文本（标签换成 \x01id\x02，注释换成同样多的换行）。
     *
     * @param  list<array<string, mixed>>  $tokens
     * @return list<array<string, mixed>>|null
     */
    private function tree(array $tokens): ?array
    {
        // 栈里每层 = [开区段标签 | null(根), 子节点列表]
        $stack = [[null, []]];
        $flat = '';
        foreach ($tokens as $t) {
            if ($t['k'] === 'text') {
                $flat .= $t['v'];
                $stack[count($stack) - 1][1][] = $t;

                continue;
            }
            if ($t['k'] === 'comment') {
                $flat .= str_repeat("\n", (int) $t['nl']);

                continue;
            }
            $this->tok[$t['id']] = $t;
            $flat .= "\x01".$t['id']."\x02";
            if ($t['k'] === 'var') {
                $stack[count($stack) - 1][1][] = $t;

                continue;
            }
            if ($t['k'] === 'open') {
                if (count($stack) > self::MAX_DEPTH) {
                    $this->issues->error('TPL_SYNTAX', '区段嵌套超过 '.self::MAX_DEPTH.' 层', $this->file, $t['line']);

                    return null;
                }
                $stack[] = [$t, []];

                continue;
            }
            // close
            if (count($stack) === 1) {
                $this->issues->error('TPL_UNBALANCED', '多余的 {{/'.mb_substr($t['raw'], 0, 30).'}}', $this->file, $t['line']);

                return null;
            }
            [$top, $children] = array_pop($stack);
            if ($top['raw'] !== $t['raw']) {
                $this->issues->error('TPL_UNBALANCED', '{{/'.mb_substr($t['raw'], 0, 30).'}} 和第 '.$top['line'].' 行的 {{#'.mb_substr($top['raw'], 0, 30).'}} 对不上', $this->file, $t['line']);

                return null;
            }
            $this->tok[$t['id']]['open'] = $top['id'];
            $stack[count($stack) - 1][1][] = $top + ['c' => $children];
        }
        if (count($stack) > 1) {
            $last = $stack[count($stack) - 1][0];
            $this->issues->error('TPL_UNBALANCED', '{{#'.mb_substr($last['raw'], 0, 30).'}} 没有结束标签', $this->file, $last['line']);

            return null;
        }
        $this->flat = $flat;

        return $stack[0][1];
    }

    // ------------------------------------------------------------------ 2. HTML 检查 + 上下文标注

    private function html(): void
    {
        $s = $this->flat;
        $n = strlen($s);
        $i = 0;
        $stack = [];
        while ($i < $n) {
            $c = $s[$i];
            if ($c === "\x01") {
                $end = strpos($s, "\x02", $i);
                $id = (int) substr($s, $i + 1, $end - $i - 1);
                $this->textTag($id, $stack);
                $i = $end + 1;

                continue;
            }
            if ($c === '&') {
                if (preg_match('/\G&(?:[a-zA-Z][a-zA-Z0-9]{1,31}|#[0-9]{1,7}|#x[0-9a-fA-F]{1,6});/', $s, $m, 0, $i) !== 1) {
                    $this->err('TPL_HTML_INVALID', '& 要写成 &amp;', $i);

                    return;
                }
                $i += strlen($m[0]);

                continue;
            }
            if ($c !== '<') {
                $i++;

                continue;
            }
            $next = $s[$i + 1] ?? '';
            if ($next === '!' || $next === '?') {
                $this->err('TPL_HTML_INVALID', '模板里不能写 HTML 注释、<!DOCTYPE>、<![CDATA[ 或 <?（注释请用 {{! }}）', $i);

                return;
            }
            if ($next === '/') {
                if (preg_match('/\G<\/([a-z][a-z0-9]*)\s*>/', $s, $m, 0, $i) !== 1) {
                    $this->err('TPL_HTML_INVALID', '结束标签写法不对', $i);

                    return;
                }
                $top = array_pop($stack);
                if ($top !== $m[1]) {
                    $this->err('TPL_UNBALANCED', $top === null ? '多余的 </'.$m[1].'>' : '</'.$m[1].'> 和 <'.$top.'> 对不上', $i);

                    return;
                }
                $i += strlen($m[0]);

                continue;
            }
            if (preg_match('/\G<([A-Za-z][A-Za-z0-9-]*)/', $s, $m, 0, $i) !== 1) {
                $this->err($next === "\x01" ? 'TPL_CONTEXT_FORBIDDEN' : 'TPL_HTML_INVALID', $next === "\x01" ? '变量不能当标签名' : '正文里的 < 要写成 &lt;', $i);

                return;
            }
            $tag = $m[1];
            $tagStart = $i;
            if ($tag !== strtolower($tag)) {
                $this->err('TPL_HTML_INVALID', '标签名请用小写：'.$tag, $i);

                return;
            }
            if (! in_array($tag, self::TAGS, true)) {
                $this->err('TPL_HTML_TAG_FORBIDDEN', '不允许的标签 <'.mb_substr($tag, 0, 20).'>', $i);

                return;
            }
            $i += strlen($m[0]);
            $attrs = [];
            $selfClose = false;
            while (true) {
                while ($i < $n && str_contains(" \t\r\n", $s[$i])) {
                    $i++;
                }
                if ($i >= $n) {
                    $this->err('TPL_HTML_INVALID', '<'.$tag.'> 没有写完', $tagStart);

                    return;
                }
                if ($s[$i] === '>') {
                    $i++;
                    break;
                }
                if ($s[$i] === '/' && ($s[$i + 1] ?? '') === '>') {
                    $selfClose = true;
                    $i += 2;
                    break;
                }
                if ($s[$i] === "\x01") {
                    $this->err('TPL_CONTEXT_FORBIDDEN', '变量 / 区段不能写在标签里属性名的位置（只能写在属性值的双引号里）', $i);

                    return;
                }
                if (preg_match('/\G([A-Za-z][A-Za-z0-9:_-]*)/', $s, $am, 0, $i) !== 1) {
                    $this->err('TPL_HTML_INVALID', '<'.$tag.'> 的属性写法不对', $i);

                    return;
                }
                $aname = $am[1];
                $apos = $i;
                $i += strlen($aname);
                $value = null;
                $j = $i;
                while ($j < $n && str_contains(" \t\r\n", $s[$j])) {
                    $j++;
                }
                if (($s[$j] ?? '') === '=') {
                    $j++;
                    while ($j < $n && str_contains(" \t\r\n", $s[$j])) {
                        $j++;
                    }
                    if (($s[$j] ?? '') !== '"') {
                        $this->err('TPL_HTML_INVALID', '属性 '.$aname.' 的值必须用双引号', $j);

                        return;
                    }
                    $close = strpos($s, '"', $j + 1);
                    if ($close === false) {
                        $this->err('TPL_HTML_INVALID', '属性 '.$aname.' 的引号没有闭合', $j);

                        return;
                    }
                    $value = substr($s, $j + 1, $close - $j - 1);
                    $i = $close + 1;
                }
                if ($aname !== strtolower($aname)) {
                    $this->err('TPL_HTML_ATTR_FORBIDDEN', '属性名请用小写：'.mb_substr($aname, 0, 30), $apos);

                    return;
                }
                if (isset($attrs[$aname])) {
                    $this->err('TPL_HTML_ATTR_FORBIDDEN', '属性重复：'.$aname, $apos);

                    return;
                }
                $attrs[$aname] = ['v' => $value, 'pos' => $apos];
            }
            if (! $this->checkTag($tag, $attrs, $tagStart)) {
                return;
            }
            $void = in_array($tag, self::VOID, true);
            if ($selfClose && ! $void) {
                $this->err('TPL_HTML_INVALID', '<'.$tag.' /> 不能自闭合', $tagStart);

                return;
            }
            if (! $void) {
                $stack[] = $tag;
            }
        }
        if ($stack !== []) {
            $this->err('TPL_UNBALANCED', '<'.end($stack).'> 没有结束标签', $n);
        }
    }

    /** 正文里的标签 */
    private function textTag(int $id, array $stack): void
    {
        $t = $this->tok[$id];
        $sig = 'T:'.implode('>', $stack);
        if ($t['k'] === 'open') {
            $this->secSig[$id] = $sig;

            return;
        }
        if ($t['k'] === 'close') {
            if (($this->secSig[$t['open']] ?? '') !== $sig) {
                $this->issues->error('TPL_UNBALANCED', '区段 {{#'.mb_substr($t['raw'], 0, 30).'}} 的开头和结尾不在同一层 HTML 里（区段不能半开一个标签）', $this->file, $t['line']);
            }

            return;
        }
        $h = $t['h'];
        if ($h === null) {
            $this->tok[$id]['ctx'] = 'text';
        } elseif ($h === 'rich' || $h === 'nl2br') {
            $this->tok[$id]['ctx'] = $h;
        } else {
            $this->issues->error('TPL_CONTEXT_FORBIDDEN', '{{'.$h.':…}} 不能写在正文里（只能写在对应的属性里）', $this->file, $t['line']);
        }
    }

    /**
     * @param  array<string, array{v: ?string, pos: int}>  $attrs
     */
    private function checkTag(string $tag, array $attrs, int $pos): bool
    {
        $before = $this->issues->errorCount();
        $allowed = array_merge(self::GLOBAL_ATTRS, self::TAG_ATTRS[$tag] ?? []);
        foreach ($attrs as $name => $a) {
            if (str_starts_with($name, 'on')) {
                $this->err('TPL_HTML_ATTR_FORBIDDEN', '不允许事件属性 '.mb_substr($name, 0, 30).'（不能写任何脚本）', $a['pos']);

                continue;
            }
            if (str_starts_with($name, 'data-')) {
                if (! in_array($name, self::BEHAVIOR_ATTRS, true)) {
                    $this->err('TPL_BEHAVIOR_INVALID', '不认识的 data 属性 '.mb_substr($name, 0, 30).'（只能用平台行为属性 data-jdy-*）', $a['pos']);

                    continue;
                }
                $this->checkBehavior($tag, $name, $a, $attrs);

                continue;
            }
            if (! in_array($name, $allowed, true) && preg_match('/^aria-[a-z]{2,20}$/', $name) !== 1) {
                $this->err('TPL_HTML_ATTR_FORBIDDEN', '<'.$tag.'> 上不允许属性 '.mb_substr($name, 0, 30), $a['pos']);

                continue;
            }
            $this->checkAttr($tag, $name, $a, $attrs);
        }
        if (isset($attrs['target']) && (! isset($attrs['rel']) || ! str_contains((string) $attrs['rel']['v'], 'noopener'))) {
            $this->err('TPL_HTML_ATTR_FORBIDDEN', '写了 target="_blank" 的链接必须同时写 rel="noopener noreferrer"', $pos);
        }

        return $this->issues->errorCount() === $before;
    }

    /** @param  array{v: ?string, pos: int}  $a */
    private function checkAttr(string $tag, string $name, array $a, array $attrs): void
    {
        $v = $a['v'];
        $parts = $this->split($v ?? '');
        $ids = array_values(array_filter($parts, 'is_int'));
        $lits = implode('', array_filter($parts, 'is_string'));
        $literalOnly = $ids === [];
        $only = count($parts) === 1 && $ids !== [] ? $ids[0] : null;   // 整个值就是一个标签
        $var = $only !== null && $this->tok[$only]['k'] === 'var' ? $this->tok[$only] : null;

        switch ($name) {
            case 'href':
                if ($literalOnly) {
                    if (preg_match('/^#[A-Za-z0-9_-]{1,40}$/', (string) $v) !== 1) {
                        $this->err('TPL_URL_FORBIDDEN', 'href 只能写 {{url:参数}} 或页内锚点 #xxx（不能写死外链）', $a['pos']);
                    }

                    return;
                }
                if ($var !== null && ($var['h'] === 'url' || ($var['h'] === 'img' && isset($attrs['data-jdy-lightbox'])))) {
                    $this->tok[$only]['ctx'] = 'href';

                    return;
                }
                $this->err('TPL_URL_FORBIDDEN', 'href 的值必须整个就是 {{url:…}}（灯箱用 {{img:…}}）', $a['pos']);

                return;
            case 'src':
                if ($var !== null && ($var['h'] === 'img' || $var['h'] === 'pkg')) {
                    $this->tok[$only]['ctx'] = 'src';

                    return;
                }
                $this->err('TPL_URL_FORBIDDEN', 'src 的值必须整个就是 {{img:…}} 或 {{pkg:images/…}}', $a['pos']);

                return;
            case 'srcset':
                if ($var !== null && $var['h'] === 'srcset') {
                    $this->tok[$only]['ctx'] = 'srcset';

                    return;
                }
                $this->err('TPL_URL_FORBIDDEN', 'srcset 的值必须整个就是 {{srcset:…}}', $a['pos']);

                return;
            case 'style':
                $this->checkStyle($parts, $a['pos']);

                return;
            case 'target':
                $this->literal($name, $v, $ids, '/^_blank$/', $a['pos'], 'target 只能写 _blank');

                return;
            case 'rel':
                $this->literal($name, $v, $ids, '/^[a-z ]{1,60}$/', $a['pos'], 'rel 只能写死（如 noopener noreferrer）');

                return;
            case 'type':
                $this->literal($name, $v, $ids, '/^button$/', $a['pos'], 'button 的 type 只能是 button');

                return;
            case 'loading':
                $this->literal($name, $v, $ids, '/^(lazy|eager)$/', $a['pos'], 'loading 只能是 lazy / eager');

                return;
            case 'decoding':
                $this->literal($name, $v, $ids, '/^(async|sync|auto)$/', $a['pos'], 'decoding 只能是 async / sync / auto');

                return;
            case 'tabindex':
                $this->literal($name, $v, $ids, '/^(0|-1)$/', $a['pos'], 'tabindex 只能写 0 或 -1');

                return;
            case 'dir':
                $this->literal($name, $v, $ids, '/^(ltr|rtl|auto)$/', $a['pos'], 'dir 只能是 ltr / rtl / auto');

                return;
            case 'reversed':
                if ($v !== null && $v !== '') {
                    $this->err('TPL_HTML_ATTR_FORBIDDEN', 'reversed 不带值', $a['pos']);
                }

                return;
        }
        if ($v === null) {
            $this->err('TPL_HTML_ATTR_FORBIDDEN', '属性 '.$name.' 要有值', $a['pos']);

            return;
        }
        // 其余（class title alt aria-* role lang width height colspan rowspan scope datetime start sizes）：变量（转义）+ 区段
        $attrId = ++$this->attrSeq;
        foreach ($ids as $id) {
            $t = $this->tok[$id];
            if ($t['k'] === 'var') {
                if ($t['h'] !== null) {
                    $this->issues->error('TPL_CONTEXT_FORBIDDEN', '{{'.$t['h'].':…}} 不能写在 '.$name.' 里', $this->file, $t['line']);

                    continue;
                }
                $this->tok[$id]['ctx'] = 'attr';
            } elseif ($t['k'] === 'open') {
                $this->secSig[$id] = 'A:'.$attrId;
            } elseif (($this->secSig[$t['open']] ?? '') !== 'A:'.$attrId) {
                $this->issues->error('TPL_UNBALANCED', '区段 {{#'.mb_substr($t['raw'], 0, 30).'}} 的开头和结尾必须在同一个属性值里', $this->file, $t['line']);
            }
        }
        if (in_array($name, ['width', 'height', 'colspan', 'rowspan', 'start'], true) && $literalOnly && preg_match('/^\d{1,5}$/', $lits) !== 1) {
            $this->err('TPL_HTML_ATTR_FORBIDDEN', $name.' 只能是数字', $a['pos']);
        }
    }

    /** @param  list<int>  $ids */
    private function literal(string $name, ?string $v, array $ids, string $re, int $pos, string $msg): void
    {
        if ($ids !== [] || $v === null || preg_match($re, $v) !== 1) {
            $this->err('TPL_HTML_ATTR_FORBIDDEN', $msg, $pos);
        }
    }

    /**
     * style 属性：写死的声明过 CSS 过滤；变量只能在值里（渲染时再过值过滤），图片只能 background(-image):url({{img:…}})。
     *
     * @param  list<int|string>  $parts
     */
    private function checkStyle(array $parts, int $pos): void
    {
        // 拼回带占位的文本，按 ; 切声明
        $text = '';
        foreach ($parts as $p) {
            if (is_int($p)) {
                $t = $this->tok[$p];
                if ($t['k'] !== 'var') {
                    $this->issues->error('TPL_CONTEXT_FORBIDDEN', 'style 里不能用区段 {{# }}', $this->file, $t['line']);

                    return;
                }
                $text .= "\x01".$p."\x02";
            } else {
                $text .= $p;
            }
        }
        $filter = new CssFilter(['mode' => 'section', 'scope' => '.x', 'images' => []], $this->issues, $this->file);
        foreach (explode(';', $text) as $decl) {
            if (trim($decl) === '') {
                continue;
            }
            $colon = strpos($decl, ':');
            if ($colon === false) {
                $this->err('CSS_SYNTAX', 'style 声明缺少冒号', $pos);

                return;
            }
            $prop = trim(substr($decl, 0, $colon));
            $val = trim(substr($decl, $colon + 1));
            if (str_contains($prop, "\x01")) {
                $this->err('TPL_CONTEXT_FORBIDDEN', 'style 里变量只能写在值的位置', $pos);

                return;
            }
            preg_match_all("/\x01(\\d+)\x02/", $val, $vm);
            $vids = array_map('intval', $vm[1]);
            if ($vids === []) {
                if (stripos($val, 'url') !== false) {
                    $this->err('CSS_URL_FORBIDDEN', 'style 里的图片请写 url({{img:参数}}) 或 url({{pkg:images/…}})', $pos);

                    return;
                }
                $filter->declaration($prop, $val, $this->lineOf($pos));

                continue;
            }
            if (preg_match("/^url\\(\\s*\x01(\\d+)\x02\\s*\\)$/", $val, $um) === 1) {
                $t = $this->tok[(int) $um[1]];
                if (! in_array(strtolower($prop), ['background-image', 'background'], true) || ! in_array($t['h'], ['img', 'pkg'], true)) {
                    $this->issues->error('TPL_CONTEXT_FORBIDDEN', 'style 里的 url() 只能用在 background / background-image，且只能是 {{img:…}} / {{pkg:…}}', $this->file, $t['line']);

                    return;
                }
                $this->tok[(int) $um[1]]['ctx'] = 'cssurl';

                continue;
            }
            foreach ($vids as $vid) {
                $t = $this->tok[$vid];
                if ($t['h'] !== null) {
                    $this->issues->error('TPL_CONTEXT_FORBIDDEN', 'style 的值里只能放普通变量（颜色 / 数字）', $this->file, $t['line']);

                    return;
                }
                $this->tok[$vid]['ctx'] = 'cssval';
            }
            $probe = (string) preg_replace("/\x01\\d+\x02/", '0', $val);
            $filter->declaration($prop, $probe, $this->lineOf($pos));
        }
    }

    /** @param  array{v: ?string, pos: int}  $a */
    private function checkBehavior(string $tag, string $name, array $a, array $attrs): void
    {
        $v = $a['v'];
        if ($v !== null && str_contains($v, "\x01")) {
            $this->err('TPL_BEHAVIOR_INVALID', '行为属性 '.$name.' 不能放变量', $a['pos']);

            return;
        }
        if ($name === 'data-jdy-interval') {
            if ($v === null || preg_match('/^([2-9]|1[0-5])$/', $v) !== 1) {
                $this->err('TPL_BEHAVIOR_INVALID', 'data-jdy-interval 只能写 2–15（秒）', $a['pos']);
            }
            if (! isset($attrs['data-jdy-carousel'])) {
                $this->err('TPL_BEHAVIOR_INVALID', 'data-jdy-interval 只能和 data-jdy-carousel 写在同一个元素上', $a['pos']);
            }

            return;
        }
        if ($v !== null && $v !== '') {
            $this->err('TPL_BEHAVIOR_INVALID', '行为属性 '.$name.' 不带值', $a['pos']);

            return;
        }
        if ($name === 'data-jdy-autoplay' && ! isset($attrs['data-jdy-carousel'])) {
            $this->err('TPL_BEHAVIOR_INVALID', 'data-jdy-autoplay 只能和 data-jdy-carousel 写在同一个元素上', $a['pos']);
        }
        if (in_array($name, self::BUTTON_ONLY, true) && $tag !== 'button') {
            $this->err('TPL_BEHAVIOR_INVALID', $name.' 只能写在 <button type="button"> 上', $a['pos']);
        }
        if ($name === 'data-jdy-lightbox' && ($tag !== 'a' || ! isset($attrs['href']))) {
            $this->err('TPL_BEHAVIOR_INVALID', 'data-jdy-lightbox 只能写在带 href="{{img:…}}" 的 <a> 上', $a['pos']);
        }
        if (isset(self::BEHAVIOR_ROOTS[$name])) {
            $this->behaviors[self::BEHAVIOR_ROOTS[$name]] = true;
        }
    }

    /** 属性值 → [文本, id, 文本, …] @return list<int|string> */
    private function split(string $v): array
    {
        $out = [];
        foreach (preg_split("/(\x01\\d+\x02)/", $v, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $p) {
            $out[] = preg_match("/^\x01(\\d+)\x02$/", $p, $m) === 1 ? (int) $m[1] : $p;
        }

        return $out;
    }

    /**
     * 把 html() 标注的 ctx 写回 AST；没标注到的变量 = 出现在了不允许的位置（理论上 html() 已报错）。
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    private function annotate(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($node['k'] === 'text') {
                $out[] = ['t' => 'text', 'v' => $node['v']];
            } elseif ($node['k'] === 'var') {
                $ctx = $this->tok[$node['id']]['ctx'] ?? null;
                if ($ctx === null) {
                    continue;
                }
                $out[] = ['t' => 'var', 'h' => $node['h'], 'n' => $node['n'], 'ctx' => $ctx];
            } elseif ($node['k'] === 'open') {
                $out[] = ['t' => 'sec', 'inv' => (bool) $node['inv'], 'n' => $node['n'], 'c' => $this->annotate($node['c'])];
            }
        }

        return $out;
    }

    private function err(string $code, string $message, int $offset): void
    {
        $this->issues->error($code, $message, $this->file, $this->lineOf($offset));
    }

    private function lineOf(int $offset): int
    {
        return CssFilter::lineAt($this->flat, $offset);
    }
}
