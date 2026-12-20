<?php

namespace App\SitePartnerKit\Css;

use App\Site\Config\Formats;
use App\SitePartnerKit\Package\KitIssues;

/**
 * 服务商 CSS 过滤器（Q2-包格式 §5）。自己解析、**按解析结果重新输出**：注释、转义、半截字符串都留不下来。
 *
 *   mode = section：每个选择器自动加作用域 .sec-<type>（& = 区块根），禁 html/body/:root、position:fixed、z-index > 50，
 *                   @keyframes 名字加前缀 <type>-（同包 animation / animation-name 引用一起改）
 *   mode = theme  ：不加作用域，其余规则相同
 *
 * 一律拒绝：反斜杠（任何转义）、< 、控制字符、白名单外的 at 规则与函数、白名单外的 url()、behavior / -moz-binding 等属性、
 *          值里的 javascript: / vbscript: / expression / progid。
 */
final class CssFilter
{
    public const AT_RULES = ['media', 'supports', 'keyframes'];

    public const FUNCTIONS = [
        'rgb', 'rgba', 'hsl', 'hsla', 'var', 'calc', 'min', 'max', 'clamp',
        'linear-gradient', 'radial-gradient', 'conic-gradient', 'repeating-linear-gradient', 'repeating-radial-gradient',
        'translate', 'translatex', 'translatey', 'translate3d', 'rotate', 'rotatex', 'rotatey', 'rotatez',
        'scale', 'scalex', 'scaley', 'skew', 'skewx', 'skewy', 'matrix', 'perspective',
        'cubic-bezier', 'steps', 'minmax', 'repeat', 'fit-content',
        'blur', 'brightness', 'contrast', 'drop-shadow', 'grayscale', 'opacity', 'saturate', 'sepia', 'hue-rotate', 'invert',
        'url',
        // 选择器里的伪类函数
        'not', 'is', 'where', 'nth-child', 'nth-of-type', 'nth-last-child', 'nth-last-of-type',
    ];

    public const FORBIDDEN_PROPS = ['behavior', '-moz-binding', '-ms-behavior', 'src', '-webkit-user-modify', 'user-modify', '-ms-filter'];

    private const MAX_DEPTH = 2;

    private string $s = '';

    private int $i = 0;

    private int $n = 0;

    /** @var list<string> */
    private array $keyframes = [];

    /**
     * @param  array{mode: string, scope?: string, prefix?: string, images?: array<string, bool>, resolve?: callable(string): string, max_bytes?: int}  $opt
     *   images  包内图片 {"images/a.png": true}；resolve 把 "images/a.png" / "static:…" 换成输出里的 url 文本
     */
    public function __construct(private readonly array $opt, private readonly KitIssues $issues, private readonly string $file = 'style.css') {}

    /** @return string|null 过滤后的 CSS；有错误返回 null */
    public function filter(string $css): ?string
    {
        $before = $this->issues->errorCount();
        $max = (int) ($this->opt['max_bytes'] ?? 100 * 1024);
        if (strlen($css) > $max) {
            $this->issues->error('CSS_TOO_LARGE', 'CSS 超过 '.intdiv($max, 1024).' KB', $this->file);

            return null;
        }
        if (! mb_check_encoding($css, 'UTF-8')) {
            $this->issues->error('KIT_ENCODING', 'CSS 不是 UTF-8', $this->file);

            return null;
        }
        foreach ([
            ['/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '不允许控制字符'],
            ['/\\\\/', '不允许反斜杠（CSS 转义）'],
            ['/</', '不允许 < 字符'],
        ] as [$re, $msg]) {
            if (preg_match($re, $css, $m, PREG_OFFSET_CAPTURE) === 1) {
                $this->issues->error('CSS_CHAR_FORBIDDEN', $msg, $this->file, self::lineAt($css, (int) $m[0][1]));

                return null;
            }
        }
        // 注释换成等长空白（保留换行，行号不变）
        $stripped = preg_replace_callback('#/\*.*?\*/#s', static fn (array $m): string => (string) preg_replace('/[^\n]/', ' ', $m[0]), $css);
        if ($stripped === null || str_contains($stripped, '/*')) {
            $this->issues->error('CSS_SYNTAX', '注释没有闭合', $this->file);

            return null;
        }
        $this->s = $stripped;
        $this->i = 0;
        $this->n = strlen($stripped);
        preg_match_all('/@(?:-webkit-)?keyframes\s+([A-Za-z_-][A-Za-z0-9_-]{0,40})/i', $stripped, $km);
        $this->keyframes = array_values(array_unique($km[1] ?? []));
        try {
            $out = $this->rules(0);
            $this->ws();
            if ($this->i < $this->n) {
                $this->fail('CSS_SYNTAX', '多余的 }');
            }
        } catch (CssAbort) {
            return null;
        }

        return $this->issues->errorCount() === $before ? $out : null;
    }

    /**
     * 单条声明检查（模板 style 属性也用）：返回规范化的「prop:value」，不合法返回 null 并记错误。
     */
    public function declaration(string $prop, string $value, ?int $line = null): ?string
    {
        $prop = strtolower(trim($prop));
        $value = trim($value);
        $custom = str_starts_with($prop, '--');
        if ($custom ? preg_match('/^--[a-z0-9][a-z0-9-]{0,40}$/', $prop) !== 1 : preg_match('/^-?[a-z][a-z-]{0,40}$/', $prop) !== 1) {
            $this->issues->error('CSS_PROPERTY_FORBIDDEN', '属性名不合法：'.mb_substr($prop, 0, 40), $this->file, $line);

            return null;
        }
        if (in_array($prop, self::FORBIDDEN_PROPS, true)) {
            $this->issues->error('CSS_PROPERTY_FORBIDDEN', '不允许的属性：'.$prop, $this->file, $line);

            return null;
        }
        if ($value === '') {
            $this->issues->error('CSS_SYNTAX', '属性 '.$prop.' 没有值', $this->file, $line);

            return null;
        }
        if (preg_match('/javascript\s*:|vbscript\s*:|expression|progid|@import|-moz-binding|behavior\s*:/i', $value) === 1) {
            $this->issues->error('CSS_PROPERTY_FORBIDDEN', '值里有不允许的内容（'.$prop.'）', $this->file, $line);

            return null;
        }
        if (preg_match('/[{};@]/', $value) === 1) {
            $this->issues->error('CSS_SYNTAX', '值里有不允许的字符（'.$prop.'）', $this->file, $line);

            return null;
        }
        if (! self::balanced($value)) {
            $this->issues->error('CSS_SYNTAX', '括号或引号不成对（'.$prop.'）', $this->file, $line);

            return null;
        }
        // 函数白名单
        $noStrings = (string) preg_replace('/"[^"]*"|\'[^\']*\'/', '""', $value);
        preg_match_all('/([A-Za-z_-][A-Za-z0-9_-]*)\s*\(/', $noStrings, $fm);
        foreach ($fm[1] as $fn) {
            if (! in_array(strtolower($fn), self::FUNCTIONS, true)) {
                $this->issues->error('CSS_FUNCTION_FORBIDDEN', '不允许的函数：'.mb_substr($fn, 0, 40).'()', $this->file, $line);

                return null;
            }
        }
        // url()：只认包内图片、平台静态图
        $urlCount = preg_match_all('/url\s*\(/i', $noStrings);
        $ok = true;
        $value = (string) preg_replace_callback('/url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s"\']*))\s*\)/i', function (array $m) use (&$ok, &$urlCount, $line): string {
            $urlCount--;
            $ref = trim(($m[1] ?? '') !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '')));
            $resolved = $this->resolveUrl($ref);
            if ($resolved === null) {
                $this->issues->error('CSS_URL_FORBIDDEN', 'url() 只能用包内图片 images/… 或平台静态图 static:…（'.mb_substr($ref, 0, 60).'）', $this->file, $line);
                $ok = false;

                return 'none';
            }

            return 'url("'.$resolved.'")';
        }, $value);
        if (! $ok) {
            return null;
        }
        if ($urlCount !== 0) {
            $this->issues->error('CSS_URL_FORBIDDEN', 'url() 写法不认识', $this->file, $line);

            return null;
        }
        if (($this->opt['mode'] ?? 'section') === 'section') {
            if ($prop === 'position' && preg_match('/\bfixed\b/i', $value) === 1) {
                $this->issues->error('CSS_PROPERTY_FORBIDDEN', '区块里不允许 position: fixed', $this->file, $line);

                return null;
            }
            if ($prop === 'z-index' && preg_match('/^-?\d+/', $value, $zm) === 1 && (int) $zm[0] > 50) {
                $this->issues->error('CSS_PROPERTY_FORBIDDEN', '区块里 z-index 不能超过 50', $this->file, $line);

                return null;
            }
            if (in_array($prop, ['animation', 'animation-name'], true) && $this->keyframes !== []) {
                $prefix = (string) ($this->opt['prefix'] ?? '');
                foreach ($this->keyframes as $k) {
                    $value = (string) preg_replace('/(?<![A-Za-z0-9_-])'.preg_quote($k, '/').'(?![A-Za-z0-9_-])/', $prefix.$k, $value);
                }
            }
        }
        $value = (string) preg_replace('/\s+/', ' ', $value);

        return $prop.':'.$value;
    }

    // ------------------------------------------------------------------ 解析

    private function rules(int $depth, bool $keyframesBody = false): string
    {
        $out = '';
        while (true) {
            $this->ws();
            if ($this->i >= $this->n) {
                if ($depth > 0) {
                    $this->fail('CSS_SYNTAX', '花括号没有闭合');
                }

                return $out;
            }
            $c = $this->s[$this->i];
            if ($c === '}') {
                if ($depth === 0) {
                    $this->fail('CSS_SYNTAX', '多余的 }');
                }

                return $out;
            }
            if ($c === '@') {
                if ($keyframesBody) {
                    $this->fail('CSS_SYNTAX', '@keyframes 里不能再写 at 规则');
                }
                $out .= $this->atRule($depth);

                continue;
            }
            $out .= $keyframesBody ? $this->keyframeBlock() : $this->qualified();
        }
    }

    private function atRule(int $depth): string
    {
        $line = $this->line();
        if (preg_match('/\G@(-webkit-)?([a-zA-Z-]+)/', $this->s, $m, 0, $this->i) !== 1) {
            $this->fail('CSS_SYNTAX', '@ 后面不对');
        }
        $name = strtolower($m[2]);
        if (! in_array($name, self::AT_RULES, true) || ($m[1] !== '' && $name !== 'keyframes')) {
            $this->fail('CSS_AT_RULE_FORBIDDEN', '不允许 @'.mb_substr(strtolower($m[1].$m[2]), 0, 30).'（只认 @media @supports @keyframes）', $line);
        }
        if ($depth >= self::MAX_DEPTH) {
            $this->fail('CSS_AT_RULE_FORBIDDEN', '@ 规则嵌套太深', $line);
        }
        $this->i += strlen($m[0]);
        [$prelude, $end] = $this->readUntil(['{', ';', '}']);
        if ($end !== '{') {
            $this->fail('CSS_SYNTAX', '@'.$name.' 后面要跟 { }', $line);
        }
        $prelude = trim((string) preg_replace('/\s+/', ' ', $prelude));
        $this->i++;   // {
        if ($name === 'keyframes') {
            if (preg_match('/^[A-Za-z_-][A-Za-z0-9_-]{0,40}$/', $prelude) !== 1) {
                $this->fail('CSS_SYNTAX', '@keyframes 名字不合法', $line);
            }
            $kname = ($this->opt['mode'] ?? 'section') === 'section' ? ((string) ($this->opt['prefix'] ?? '')).$prelude : $prelude;
            $body = $this->rules($depth + 1, true);
            $this->expect('}');

            return '@keyframes '.$kname.'{'.$body.'}';
        }
        if ($prelude === '' || preg_match('/^[A-Za-z0-9\s():,.%=_-]+$/', $prelude) !== 1 || preg_match('/url|expression|javascript/i', $prelude) === 1) {
            $this->fail('CSS_SYNTAX', '@'.$name.' 条件写法不认识', $line);
        }
        $body = $this->rules($depth + 1);
        $this->expect('}');

        return '@'.$name.' '.$prelude.'{'.$body.'}';
    }

    private function keyframeBlock(): string
    {
        $line = $this->line();
        [$sel, $end] = $this->readUntil(['{', ';', '}']);
        if ($end !== '{') {
            $this->fail('CSS_SYNTAX', '关键帧写法不对', $line);
        }
        $sel = trim((string) preg_replace('/\s+/', ' ', $sel));
        if (preg_match('/^(?:from|to|\d{1,3}(?:\.\d+)?%)(?:\s*,\s*(?:from|to|\d{1,3}(?:\.\d+)?%))*$/i', $sel) !== 1) {
            $this->fail('CSS_SYNTAX', '关键帧选择器只能是 from / to / 百分比', $line);
        }
        $this->i++;

        return $sel.'{'.$this->declarations().'}';
    }

    private function qualified(): string
    {
        $line = $this->line();
        [$sel, $end] = $this->readUntil(['{', ';', '}']);
        if ($end !== '{') {
            $this->fail('CSS_SYNTAX', '选择器后面要跟 { }', $line);
        }
        $this->i++;
        $selector = $this->selector(trim((string) preg_replace('/\s+/', ' ', $sel)), $line);
        $body = $this->declarations();

        return $selector === null ? '' : $selector.'{'.$body.'}';
    }

    private function selector(string $sel, int $line): ?string
    {
        if ($sel === '' || strlen($sel) > 1000 || preg_match('/^[A-Za-z0-9_\-.#:\[\]="\'~^$*|>+ ,()&%\x{80}-\x{10FFFF}]+$/u', $sel) !== 1) {
            $this->issues->error('CSS_SYNTAX', '选择器写法不认识：'.mb_substr($sel, 0, 60), $this->file, $line);

            return null;
        }
        // 伪类函数也过白名单
        preg_match_all('/:([A-Za-z-]+)\(/', $sel, $pm);
        foreach ($pm[1] as $fn) {
            if (! in_array(strtolower($fn), self::FUNCTIONS, true)) {
                $this->issues->error('CSS_FUNCTION_FORBIDDEN', '不允许的伪类函数：:'.mb_substr($fn, 0, 30).'()', $this->file, $line);

                return null;
            }
        }
        if (($this->opt['mode'] ?? 'section') !== 'section') {
            return $sel;
        }
        $scope = (string) ($this->opt['scope'] ?? '.sec-kit');
        $parts = [];
        foreach (self::splitTop($sel, ',') as $one) {
            $one = trim($one);
            if ($one === '') {
                $this->issues->error('CSS_SYNTAX', '选择器里有空项', $this->file, $line);

                return null;
            }
            if (preg_match('/(^|[\s>+~(,])(html|body)(?![A-Za-z0-9_-])/i', $one) === 1 || stripos($one, ':root') !== false) {
                $this->issues->error('CSS_SELECTOR_FORBIDDEN', '区块样式里不能选 html / body / :root（区块样式只作用于区块自己）', $this->file, $line);

                return null;
            }
            if (str_starts_with($one, '&')) {
                $rest = substr($one, 1);
                if (str_contains($rest, '&')) {
                    $this->issues->error('CSS_SELECTOR_FORBIDDEN', '& 只能写在选择器开头', $this->file, $line);

                    return null;
                }
                $parts[] = $scope.$rest;
            } elseif (str_contains($one, '&')) {
                $this->issues->error('CSS_SELECTOR_FORBIDDEN', '& 只能写在选择器开头', $this->file, $line);

                return null;
            } else {
                $parts[] = $scope.' '.$one;
            }
        }

        return implode(',', $parts);
    }

    private function declarations(): string
    {
        $start = $this->i;
        $line = $this->line();
        [$body, $end] = $this->readUntil(['}', '{']);
        if ($end !== '}') {
            $this->fail('CSS_SYNTAX', $end === '{' ? '声明块里不能嵌套 {（不支持 CSS 嵌套写法）' : '花括号没有闭合', $line);
        }
        $this->i++;
        $out = [];
        $offset = 0;
        foreach (self::splitTop($body, ';') as $decl) {
            $lead = strlen($decl) - strlen(ltrim($decl));
            $declLine = self::lineAt($this->s, $start + $offset + $lead);
            $offset += strlen($decl) + 1;
            if (trim($decl) === '') {
                continue;
            }
            $pos = strpos($decl, ':');
            if ($pos === false) {
                $this->issues->error('CSS_SYNTAX', '声明缺少冒号：'.mb_substr(trim($decl), 0, 40), $this->file, $declLine);

                continue;
            }
            $value = trim(substr($decl, $pos + 1));
            $important = false;
            if (preg_match('/!\s*important\s*$/i', $value) === 1) {
                $important = true;
                $value = trim((string) preg_replace('/!\s*important\s*$/i', '', $value));
            }
            if (str_contains($value, '!')) {
                $this->issues->error('CSS_SYNTAX', '值里有多余的 !', $this->file, $declLine);

                continue;
            }
            $d = $this->declaration(substr($decl, 0, $pos), $value, $declLine);
            if ($d !== null) {
                $out[] = $d.($important ? '!important' : '');
            }
        }

        return implode(';', $out);
    }

    private function resolveUrl(string $ref): ?string
    {
        $images = (array) ($this->opt['images'] ?? []);
        $resolve = $this->opt['resolve'] ?? null;
        if (preg_match('#^images/[a-z0-9][a-z0-9_-]{0,59}\.(png|jpg|jpeg|webp|gif)$#', $ref) === 1 && isset($images[$ref])) {
            return is_callable($resolve) ? self::urlSafe((string) $resolve($ref)) : $ref;
        }
        if (str_starts_with($ref, 'static:') && class_exists(Formats::class) && Formats::image($ref)) {
            return is_callable($resolve) ? self::urlSafe((string) $resolve($ref)) : $ref;
        }

        return null;
    }

    /** 解析结果放进 url("…")：不许引号、括号、反斜杠、空白、尖括号 */
    private static function urlSafe(string $u): ?string
    {
        return $u !== '' && preg_match('/[\s"\'()\\\\<>]/', $u) !== 1 ? $u : null;
    }

    // ------------------------------------------------------------------ 词法工具

    /** 读到 $stops 里任一字符（字符串、括号里面的不算）；返回 [内容, 停下的字符或 ''] */
    private function readUntil(array $stops): array
    {
        $start = $this->i;
        $paren = 0;
        while ($this->i < $this->n) {
            $c = $this->s[$this->i];
            if ($c === '"' || $c === "'") {
                $close = strpos($this->s, $c, $this->i + 1);
                $nl = strpos($this->s, "\n", $this->i + 1);
                if ($close === false || ($nl !== false && $nl < $close)) {
                    $this->fail('CSS_SYNTAX', '字符串没有闭合');
                }
                $this->i = $close + 1;

                continue;
            }
            if ($c === '(') {
                $paren++;
            } elseif ($c === ')') {
                $paren--;
                if ($paren < 0) {
                    $this->fail('CSS_SYNTAX', '多余的 )');
                }
            } elseif ($paren === 0 && in_array($c, $stops, true)) {
                return [substr($this->s, $start, $this->i - $start), $c];
            } elseif ($paren > 0 && ($c === '{' || $c === '}' || $c === ';')) {
                $this->fail('CSS_SYNTAX', '括号没有闭合');
            }
            $this->i++;
        }

        return [substr($this->s, $start), ''];
    }

    private function expect(string $c): void
    {
        $this->ws();
        if (($this->s[$this->i] ?? '') !== $c) {
            $this->fail('CSS_SYNTAX', '这里应该是 '.$c);
        }
        $this->i++;
    }

    private function ws(): void
    {
        while ($this->i < $this->n && str_contains(" \t\r\n\f", $this->s[$this->i])) {
            $this->i++;
        }
    }

    private function line(): int
    {
        return self::lineAt($this->s, $this->i);
    }

    public static function lineAt(string $s, int $offset): int
    {
        return substr_count(substr($s, 0, max(0, $offset)), "\n") + 1;
    }

    /** @return never */
    private function fail(string $code, string $message, ?int $line = null): void
    {
        $this->issues->error($code, $message, $this->file, $line ?? $this->line());
        throw new CssAbort;
    }

    /** 顶层切分（字符串、括号、方括号里面的分隔符不算） @return list<string> */
    public static function splitTop(string $s, string $sep): array
    {
        $out = [];
        $buf = '';
        $depth = 0;
        $q = null;
        $len = strlen($s);
        for ($k = 0; $k < $len; $k++) {
            $c = $s[$k];
            if ($q !== null) {
                $buf .= $c;
                if ($c === $q) {
                    $q = null;
                }

                continue;
            }
            if ($c === '"' || $c === "'") {
                $q = $c;
            } elseif ($c === '(' || $c === '[') {
                $depth++;
            } elseif ($c === ')' || $c === ']') {
                $depth--;
            } elseif ($c === $sep && $depth === 0) {
                $out[] = $buf;
                $buf = '';

                continue;
            }
            $buf .= $c;
        }
        $out[] = $buf;

        return $out;
    }

    public static function balanced(string $v): bool
    {
        $depth = 0;
        $q = null;
        $len = strlen($v);
        for ($k = 0; $k < $len; $k++) {
            $c = $v[$k];
            if ($q !== null) {
                if ($c === $q) {
                    $q = null;
                }

                continue;
            }
            if ($c === '"' || $c === "'") {
                $q = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                if (--$depth < 0) {
                    return false;
                }
            }
        }

        return $depth === 0 && $q === null;
    }
}
