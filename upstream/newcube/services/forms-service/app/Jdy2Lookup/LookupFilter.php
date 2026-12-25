<?php

namespace App\Jdy2Lookup;

use MongoDB\BSON\Regex;

/**
 * 「按规则表匹配」的条件 → Mongo 过滤条件。
 *
 * 只负责「宁可多、不能漏」：筛出来的一定包含所有对得上的记录，可以多几条；
 * 到底对不对得上、多条里用哪一条，仍由 docgen-service 的 LookupResolver 判断，和小表走的是同一段代码。
 * 要和 LookupResolver::tokens() 对着看：文字去掉两头空白、小数去掉末尾的零、数字转成文字、
 * 成员和部门取 id、选项存成 {label,value} 的取 value、多选里有一个对上就算。
 */
final class LookupFilter
{
    /** 值里认不准的类型：日期、编号对象读出来会变成文字，留给后面判断 */
    private const ODD = ['objectId', 'date', 'timestamp', 'binData', 'javascript', 'symbol'];

    /** PHP trim() 去掉的那几个空白字符（\s 已含空格、制表、换行、回车、垂直制表） */
    private const WS = '[\s\x00]*';

    /**
     * 几组条件，记录满足其中一组就要（组内每个条件都要满足）。
     *
     * @param  list<list<array{code: string, id: string, given: list<string>, blank_any: bool}>>  $queries
     * @return array<string, mixed>
     */
    public static function build(array $queries): array
    {
        $any = [];
        foreach (self::merged($queries) as $conditions) {
            $all = [];
            foreach ($conditions as $c) {
                $one = self::condition($c);
                if ($one !== null) {
                    $all[] = $one;
                }
            }
            if ($all === []) {
                return [];   // 这一组筛不了：全都要
            }
            $any[] = ['$and' => $all];
        }

        return $any === [] ? ['_id' => null] : ['$or' => $any];
    }

    /**
     * 同一条规则的几组条件字段都一样，只是要比的值不同：每个条件把各组的值合在一起，只筛一遍。
     * 这样会多带一些（第一行的编号配第二行的仓库），不会漏；找到的太多时调用方会分开问。
     */
    private static function merged(array $queries): array
    {
        $shape = static fn (array $q): array => array_map(static fn (array $c): array => [$c['code'], $c['id'], (bool) $c['blank_any']], $q);
        $first = $queries[0] ?? [];
        foreach ($queries as $q) {
            if ($shape($q) !== $shape($first)) {
                return $queries;
            }
        }
        foreach ($first as $i => $c) {
            $first[$i]['given'] = array_values(array_unique(array_merge(...array_map(static fn (array $q): array => $q[$i]['given'], $queries))));
        }

        return [$first];
    }

    /** @return array<string, mixed>|null  null = 这个条件没法放到库里筛 */
    private static function condition(array $c): ?array
    {
        $keys = array_values(array_unique([$c['code'], $c['id']]));
        foreach ($keys as $k) {
            if ($k === '' || str_contains($k, '.') || str_contains($k, "\0") || $k[0] === '$') {
                return null;
            }
        }
        $any = [];
        if ($c['given'] !== []) {
            foreach ($keys as $k) {
                array_push($any, ...self::matches('root_values.'.$k, $c['given']));
            }
        }
        if ($c['blank_any']) {
            // 「规则表里空着算任意」：去掉肯定填了的，剩下的都留着。先看 code，没有这个键才看 id（同 ValueMapper::read）
            $code = 'root_values.'.$keys[0];
            $filled = [self::filled($code)];
            if (isset($keys[1])) {
                $filled[] = ['$and' => [[$code => ['$exists' => false]], self::filled('root_values.'.$keys[1])]];
            }
            $any[] = ['$nor' => $filled];
        }

        return $any === [] ? ['_id' => null] : ['$or' => $any];
    }

    /**
     * @param  list<string>  $given
     * @return list<array<string, mixed>>
     */
    private static function matches(string $path, array $given): array
    {
        $ranges = [];
        $parts = [];
        foreach ($given as $token) {
            $parts[] = self::textLike($token);
            if (is_numeric($token) && is_finite($n = (float) $token)) {
                // 数字转成文字只留 14 位，反过来给一点余量
                $slack = max(abs($n) * 1e-12, 1e-300);
                $ranges[] = ['$gte' => $n - $slack, '$lte' => $n + $slack];
            }
        }
        // 正则太长库会报错：分成几段
        $in = [];
        $buf = [];
        $size = 0;
        foreach ($parts as $part) {
            if ($size + strlen($part) > 20000 && $buf !== []) {
                $in[] = self::oneOf($buf);
                [$buf, $size] = [[], 0];
            }
            $buf[] = $part;
            $size += strlen($part) + 1;
        }
        $in[] = self::oneOf($buf);
        $out = [];
        foreach ([$path, $path.'.id', $path.'.value'] as $p) {
            $out[] = [$p => ['$in' => $in]];
            foreach ($ranges as $r) {
                $out[] = [$p => $r];
            }
            $out[] = [$p => ['$type' => self::ODD]];
        }

        return $out;
    }

    /** @param  list<string>  $parts */
    private static function oneOf(array $parts): Regex
    {
        return new Regex('^'.self::WS.'(?:'.implode('|', $parts).')', '');
    }

    private static function textLike(string $token): string
    {
        // 很长的文字只比前面一段
        if (strlen($token) > 1000) {
            return self::quote(mb_strcut($token, 0, 1000, 'UTF-8'));
        }
        $tail = '';
        if (preg_match('/^-?(0|[1-9]\d*)(\.\d+)?$/', $token, $m) === 1) {
            $tail = isset($m[2]) ? '0*' : '(?:\.0*)?';
        }

        return self::quote($token).$tail.self::WS.'$';
    }

    private static function quote(string $text): string
    {
        return str_replace("\0", '\x00', preg_quote($text));
    }

    /** 肯定填了：文字里有不是空白的字，或者是数字。成员、部门看 id（id 空着的不算） */
    private static function filled(string $path): array
    {
        $text = new Regex('[^\s\x00]', '');

        return ['$or' => [
            [$path => $text], [$path => ['$type' => ['int', 'long', 'double']]],
            [$path.'.id' => $text], [$path.'.id' => ['$type' => ['int', 'long', 'double']]],
        ]];
    }
}
