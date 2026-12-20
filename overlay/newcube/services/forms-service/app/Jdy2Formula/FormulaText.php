<?php

namespace App\Jdy2Formula;

/**
 * 公式文字的拆解：字段引用、引号、括号。逐条对应电脑端
 * features/formula-editor/utils/formula-atoms.ts 和 views/form-designer/utils/formula-syntax.ts。
 */
final class FormulaText
{
    /** @return list<array{kind: string, start: int, end: int, closed: bool, label: ?string}> */
    public static function atoms(string $text): array
    {
        $out = [];
        $n = strlen($text);
        for ($i = 0; $i < $n; $i++) {
            $i += strcspn($text, "[{\"'", $i);
            if ($i >= $n) {
                break;
            }
            $open = $text[$i];
            $kind = $open === '[' ? 'bracket' : ($open === '{' ? 'brace' : 'string');
            $atom = null;
            if ($kind === 'bracket' && ($text[$i + 1] ?? '') === '"'
                && preg_match('/\G\[("(?:[^"\\\\\r\n]|\\\\.)*")\]/u', $text, $m, 0, $i) === 1 && self::unbalanced($m[1])) {
                $label = json_decode($m[1]);
                if (is_string($label) && $label !== '' && self::bracketRef($label) === $m[0]) {
                    $atom = ['kind' => $kind, 'start' => $i, 'end' => $i + strlen($m[0]), 'closed' => true, 'label' => $label];
                }
            }
            $atom ??= self::plainAtom($text, $i, $kind, $open);
            $out[] = $atom;
            $i = $atom['end'] - 1;
        }

        return $out;
    }

    /** @return array{kind: string, start: int, end: int, closed: bool, label: ?string} */
    private static function plainAtom(string $text, int $start, string $kind, string $open): array
    {
        $close = $kind === 'bracket' ? ']' : ($kind === 'brace' ? '}' : $open);
        $depth = 1;
        $end = $start + 1;
        $n = strlen($text);
        while ($end < $n && $depth > 0) {
            $c = $text[$end];
            if ($kind !== 'string' && ($c === "\n" || $c === "\r")) {
                break;
            }
            if ($kind === 'string' && $c === '\\') {
                $end++;
                while ($end + 1 < $n && (ord($text[$end + 1]) & 0xC0) === 0x80) {
                    $end++; // 跳过的是一个字，不是一个字节
                }
            } elseif ($c === $close) {
                $depth--;
            } elseif ($kind === 'bracket' && $c === '[') {
                $depth++;
            }
            $end++;
        }

        return ['kind' => $kind, 'start' => $start, 'end' => min($end, $n), 'closed' => $depth === 0, 'label' => null];
    }

    private static function unbalanced(string $label): bool
    {
        $depth = 0;
        foreach (str_split($label) as $c) {
            $depth += $c === '[' ? 1 : ($c === ']' ? -1 : 0);
            if ($depth < 0) {
                return true;
            }
        }

        return $depth !== 0;
    }

    public static function bracketRef(string $label): string
    {
        return '['.($label !== '' && self::unbalanced($label) ? Js::json($label) : $label).']';
    }

    /** @return list<array{kind: string, start: int, end: int, label: string}> */
    public static function refs(string $text): array
    {
        $out = [];
        foreach (self::atoms($text) as $a) {
            // 电脑端按字数判断至少有一个字，这里任何一个字都至少占一个字节，结果相同
            if ($a['kind'] !== 'string' && $a['closed'] && $a['end'] > $a['start'] + 2) {
                $out[] = ['kind' => $a['kind'], 'start' => $a['start'], 'end' => $a['end'],
                    'label' => Js::trim($a['label'] ?? substr($text, $a['start'] + 1, $a['end'] - $a['start'] - 2))];
            }
        }

        return $out;
    }

    /** @param callable(array{kind: string, start: int, end: int, label: string}, string): string $replace */
    public static function rewriteRefs(string $text, callable $replace): string
    {
        $out = '';
        $at = 0;
        foreach (self::refs($text) as $r) {
            $out .= substr($text, $at, $r['start'] - $at).$replace($r, substr($text, $r['start'], $r['end'] - $r['start']));
            $at = $r['end'];
        }

        return $out.substr($text, $at);
    }

    /** {标签} 统一写成 [标签] */
    public static function normalizeRefs(string $text): string
    {
        return self::rewriteRefs($text, static fn (array $r, string $raw): string => $r['kind'] === 'brace' ? self::bracketRef($r['label']) : $raw);
    }

    public static function hasSyntaxError(string $text): bool
    {
        if (Js::trim($text) === '') {
            return false;
        }
        $paren = 0;
        $atoms = [];
        foreach (self::atoms($text) as $a) {
            $atoms[$a['start']] = $a;
        }
        $n = strlen($text);
        for ($i = 0; $i < $n; $i++) {
            $a = $atoms[$i] ?? null;
            if ($a !== null) {
                if (! $a['closed'] && $a['kind'] !== 'brace') {
                    return true;
                }
                $i = $a['end'] - 1;
            } elseif ($text[$i] === ']') {
                return true;
            } elseif ($text[$i] === '(') {
                $paren++;
            } elseif ($text[$i] === ')') {
                if ($paren === 0) {
                    return true;
                }
                $paren--;
            }
        }

        return $paren > 0;
    }

    /** 实时公式里 {标签} 的标签 @return list<string> */
    public static function braceLabels(string $text): array
    {
        $out = [];
        $i = 0;
        while (($open = strpos($text, '{', $i)) !== false && ($close = strpos($text, '}', $open + 1)) !== false) {
            $label = Js::trim(substr($text, $open + 1, $close - $open - 1));
            if ($label !== '') {
                $out[] = $label;
            }
            $i = $close + 1;
        }

        return $out;
    }

    /**
     * 依赖顺序。成环的字段（和依赖它们的字段）不算。
     *
     * @param  array<string|int, list<string>>  $graph
     * @return array{0: list<string>, 1: array<string, true>}  可以算的顺序、成环的
     */
    public static function order(array $graph): array
    {
        $ordered = [];
        $blocked = [];
        $visiting = [];
        $done = [];
        $visit = static function (string $id) use (&$visit, &$ordered, &$blocked, &$visiting, &$done, $graph): bool {
            if (isset($visiting[$id])) {
                return false;
            }
            if (isset($done[$id])) {
                return ! isset($blocked[$id]);
            }
            $visiting[$id] = true;
            $safe = true;
            foreach ($graph[$id] ?? [] as $dep) {
                if (! $visit($dep)) {
                    $safe = false;
                }
            }
            unset($visiting[$id]);
            $done[$id] = true;
            if ($safe) {
                $ordered[] = $id;
            } else {
                $blocked[$id] = true;
            }

            return $safe;
        };
        foreach (array_keys($graph) as $id) {
            $visit((string) $id);
        }

        return [$ordered, $blocked];
    }
}
