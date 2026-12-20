<?php

namespace App\SitePartnerKit\Template;

use App\SitePartnerKit\Css\CssValue;

/**
 * 渲染 TemplateCompiler 的 AST。模板里写死的 HTML 原样输出（编译时已检查过），**所有动态值**按编译时标注的上下文输出：
 *
 *   text    htmlspecialchars          rich    帮助函数 rich()（S1 白名单清洗）      nl2br  帮助函数 nl2br()（先转义）
 *   attr    htmlspecialchars          href    url()/img() 结果再转义                src    img()/pkg() 结果再转义
 *   srcset  srcset() 结果（只允许安全字符）  cssval  CssValue::safe 通过才输出（否则空）   cssurl img()/pkg() 结果，含 ()'"\; 空白 → 空
 *
 * 上下文数据只接受数组 / 标量（Closure、对象一律当空），所以模板拿不到任何可调用的东西。
 * 预算：求值步数 ≤ 200 000、输出 ≤ 1 MB，超了抛 KitRenderBudget。
 */
final class TemplateRenderer
{
    public const MAX_STEPS = 200000;

    public const MAX_BYTES = 1048576;

    private int $steps = 0;

    private int $bytes = 0;

    /**
     * @param  array<string, callable>  $helpers  url img srcset rich nl2br pkg：都收一个值、返回字符串
     */
    public function __construct(private readonly array $helpers) {}

    /**
     * @param  list<array<string, mixed>>  $ast
     * @param  array<string, mixed>  $root
     */
    public function render(array $ast, array $root): string
    {
        $this->steps = 0;
        $this->bytes = 0;

        return $this->nodes($ast, [['v' => self::plain($root, 0), 'meta' => null]]);
    }

    /** @param  list<array{v: mixed, meta: ?array}>  $stack */
    private function nodes(array $ast, array $stack): string
    {
        $out = '';
        foreach ($ast as $node) {
            if (++$this->steps > self::MAX_STEPS) {
                throw new KitRenderBudget('模板求值步数超过上限');
            }
            $piece = match ($node['t']) {
                'text' => (string) $node['v'],
                'var' => $this->variable($node, $stack),
                'sec' => $this->section($node, $stack),
                default => '',
            };
            $this->bytes += strlen($piece);
            if ($this->bytes > self::MAX_BYTES) {
                throw new KitRenderBudget('区块输出超过 1 MB');
            }
            $out .= $piece;
        }

        return $out;
    }

    private function section(array $node, array $stack): string
    {
        $v = $this->resolve($node['n'], $stack);
        $truthy = self::truthy($v);
        if ($node['inv']) {
            return $truthy ? '' : $this->nodes($node['c'], $stack);
        }
        if (! $truthy) {
            return '';
        }
        if (is_array($v) && array_is_list($v)) {
            $out = '';
            $n = count($v);
            foreach ($v as $i => $item) {
                $frame = $stack;
                $frame[] = ['v' => $item, 'meta' => ['index' => $i, 'number' => $i + 1, 'first' => $i === 0, 'last' => $i === $n - 1]];
                $out .= $this->nodes($node['c'], $frame);
            }

            return $out;
        }
        $frame = $stack;
        if (is_array($v)) {
            $frame[] = ['v' => $v, 'meta' => null];
        }

        return $this->nodes($node['c'], $frame);
    }

    private function variable(array $node, array $stack): string
    {
        $h = $node['h'];
        if ($h === 'pkg') {
            return self::e($this->call('pkg', $node['n']['v']));
        }
        $v = $this->resolve($node['n'], $stack);

        switch ($node['ctx']) {
            case 'text':
            case 'attr':
                return self::e(self::str($v));
            case 'rich':
                return is_string($v) ? $this->call('rich', $v) : '';
            case 'nl2br':
                return is_scalar($v) ? $this->call('nl2br', (string) $v) : '';
            case 'href':
                return self::e($this->call($h === 'img' ? 'img' : 'url', is_string($v) ? $v : ''));
            case 'src':
                return self::e($this->call('img', is_string($v) ? $v : ''));
            case 'srcset':
                $s = $this->call('srcset', is_string($v) ? $v : '');

                return preg_match('/^[A-Za-z0-9._~:\/?#\[\]@!$&;+=%, -]*$/', $s) === 1 ? $s : '';
            case 'cssval':
                $s = trim(self::str($v));

                return CssValue::safe($s) ? self::e($s) : '';
            case 'cssurl':
                $u = $h === 'pkg' ? $this->call('pkg', $node['n']['v']) : $this->call('img', is_string($v) ? $v : '');

                if (preg_match('#^data:image/(png|jpeg|gif|webp);base64,[A-Za-z0-9+/=]+$#', $u) === 1) {
                    return $u;   // 预览里的包内图片
                }

                return $u !== '' && preg_match('/[\s()\'"\\\\;{}<>]/', $u) !== 1 ? self::e($u) : '';
        }

        return '';
    }

    private function call(string $helper, string $arg): string
    {
        $f = $this->helpers[$helper] ?? null;
        if (! is_callable($f)) {
            return '';
        }
        $r = $f($arg);

        return is_string($r) ? $r : '';
    }

    /** @param  list<array{v: mixed, meta: ?array}>  $stack */
    private function resolve(array $name, array $stack): mixed
    {
        switch ($name['kind']) {
            case 'dot':
                return $stack[count($stack) - 1]['v'];
            case 'meta':
                for ($k = count($stack) - 1; $k >= 0; $k--) {
                    if ($stack[$k]['meta'] !== null) {
                        return $stack[$k]['meta'][$name['v']] ?? null;
                    }
                }

                return null;
            case 'path':
                $segs = $name['v'];
                $first = $segs[0];
                $val = null;
                $found = false;
                for ($k = count($stack) - 1; $k >= 0; $k--) {
                    $f = $stack[$k]['v'];
                    if (is_array($f) && array_key_exists(self::key($first), $f)) {
                        $val = $f[self::key($first)];
                        $found = true;
                        break;
                    }
                }
                if (! $found) {
                    return null;
                }
                for ($j = 1, $c = count($segs); $j < $c; $j++) {
                    if (! is_array($val) || ! array_key_exists(self::key($segs[$j]), $val)) {
                        return null;
                    }
                    $val = $val[self::key($segs[$j])];
                }

                return $val;
        }

        return null;
    }

    private static function key(string $seg): string|int
    {
        return ctype_digit($seg) ? (int) $seg : $seg;
    }

    private static function truthy(mixed $v): bool
    {
        if (is_array($v)) {
            return $v !== [];
        }

        return $v !== null && $v !== false && $v !== '' && $v !== 0 && $v !== '0';
    }

    private static function str(mixed $v): string
    {
        return match (true) {
            is_string($v) => $v,
            is_int($v), is_float($v) => (string) $v,
            $v === true => 'true',
            default => '',
        };
    }

    public static function e(string $s): string
    {
        return str_replace('`', '&#96;', htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
    }

    /** 只留数组 / 标量（深度 ≤ 10），Closure / 对象一律丢掉 */
    public static function plain(mixed $v, int $depth): mixed
    {
        if ($depth > 10) {
            return null;
        }
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $x) {
                $p = self::plain($x, $depth + 1);
                if ($p !== null || $x === null) {
                    $out[$k] = $p;
                }
            }

            return $out;
        }

        return is_scalar($v) || $v === null ? $v : null;
    }
}
