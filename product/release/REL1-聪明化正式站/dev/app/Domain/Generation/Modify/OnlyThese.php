<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 狠测 K3：客户说「就钻头丝锥立铣刀三样」，方案只去掉了他点名的镗刀、拉刀……，铰刀、可转位刀片的检验记录还在。
 *
 * 同一个分组里按品类分的一组表（「钻头检验记录」「丝锥检验记录」……，至少三张同尾巴），客户说了「就 / 只 … N 样 / 这几样」
 * 并点到了其中几样：改完还剩下的、他没点到的那几张，在方案卡上问一句要不要一起去掉（不替他删）。纯规则。
 */
final class OnlyThese
{
    /** 「就钻头丝锥立铣刀三样」「只做这几类」 */
    private const ONLY = '/(?:就|只|仅)(?:做|有|要|留|剩|生产|搞)?([^，。；;！!？?\n]{1,40}?)(?:[一二两三四五六七八九十\d]{1,2}|这几|那几|这)(?:样|种|类|个品类)/u';

    /**
     * @return list<string> 还在目录里、客户没点到的同组品类表
     */
    public static function leftovers(string $said, Blueprint $after): array
    {
        if (preg_match_all(self::ONLY, $said, $m) === 0) {
            return [];
        }

        $clause = implode(' ', $m[1]);
        $groups = [];

        foreach ($after->formColumns() as $column) {
            $groups[(string) ($column['parent_key'] ?? '')][] = (string) ($column['name'] ?? '');
        }

        $out = [];

        foreach ($groups as $names) {
            $suffix = self::sharedSuffix($names);

            if ($suffix === '') {
                continue;
            }

            $family = array_values(array_filter($names, static fn (string $n): bool => str_ends_with($n, $suffix) && mb_strlen($n) > mb_strlen($suffix)));
            $hit = [];
            $miss = [];

            foreach ($family as $name) {
                $prefix = mb_substr($name, 0, mb_strlen($name) - mb_strlen($suffix));
                $tail = mb_strlen($prefix) >= 4 ? mb_substr($prefix, -2) : $prefix;

                if (mb_strpos($clause, $prefix) !== false || mb_strpos($clause, $tail) !== false) {
                    $hit[] = $name;
                } else {
                    $miss[] = $name;
                }
            }

            if ($hit !== [] && $miss !== []) {
                $out = [...$out, ...$miss];
            }
        }

        return $out;
    }

    /** 方案卡上那一句 */
    public static function line(array $leftovers): string
    {
        return $leftovers === [] ? '' : '您说就那几样，目录里还有「'.implode('」「', $leftovers).'」没去掉。要一起去掉就说「这几张也去掉」，要留着就不用管。';
    }

    /** 至少三张共用的尾巴（两到六个字）：共用的表最多的那个，一样多取长的 */
    private static function sharedSuffix(array $names): string
    {
        $best = '';
        $bestCount = 2;

        for ($len = 2; $len <= 6; $len++) {
            $count = [];

            foreach ($names as $name) {
                if (mb_strlen($name) > $len) {
                    $tail = mb_substr($name, -$len);
                    $count[$tail] = ($count[$tail] ?? 0) + 1;
                }
            }

            foreach ($count as $tail => $n) {
                if ($n >= $bestCount && preg_match('/^\p{Han}+$/u', (string) $tail) === 1) {
                    [$best, $bestCount] = [(string) $tail, $n];
                }
            }
        }

        return $best;
    }
}
