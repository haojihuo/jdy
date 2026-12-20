<?php

namespace App\Domain\Generation\Followthrough;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\BlueprintPatcher;

/**
 * 复测 F19（HK19 · S-A6）：改完审批后按「档」重核——每一档的单子实际走哪几步、谁先谁后，和客户说的（以及方案卡上写的）逐档对。
 *
 * 以前只核「这个人在不在流程里」：两步插到了所有分支后面（两千以内的小单也要老板批、店长审两次、先老板后店长），
 * 卡上写着「两千以内仍由店长一人审批」，核对却判了做到。
 *
 * 认法：ApprovalWish::wishes 抽出带门槛的要求，同一档里「先 A 再 B」按出现先后排；这一档说了「一人 / 就行 / 即可 / 只由」的是独占。
 * 取这一档里的一个金额（> N 取 N+1，≤ N 取 N），沿条件分支走一遍得出这一档的审批人序列，再比：缺人、顺序反了、同一个人审两次、独占的档上多了人。
 * 条件看不懂（不是数值比较）的流程不核（返回空），不猜。纯规则、不调模型。
 */
final class TierPaths
{
    private const ALONE = '/一人|一个人|自己批|只由|仅由|只要|就行|即可|就够|就可以|就好|就成|单独/u';

    /**
     * 这张单在某个金额上实际要走的审批人（审批人项的名字，没有就用步骤名）；流程看不懂返回 null。
     *
     * @return list<string>|null
     */
    public static function path(Blueprint $bp, string $formKey, float $amount): ?array
    {
        foreach ($bp->approvalFlows() as $f) {
            if ((string) ($f['__columnKey'] ?? $f['form_key'] ?? '') !== $formKey) {
                continue;
            }

            return self::walk(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : [], $amount);
        }

        return null;
    }

    /** @return list<string>|null */
    private static function walk(array $nodes, float $amount): ?array
    {
        $out = [];
        foreach ($nodes as $n) {
            if (! is_array($n)) {
                continue;
            }
            if (($n['type'] ?? '') === 'condition') {
                $bi = BlueprintPatcher::branchForTier(is_array($n['branches'] ?? null) ? $n['branches'] : [], ['op' => 'gte', 'number' => $amount], true);
                if ($bi === null) {
                    return null;
                }
                $sub = self::walk(is_array($n['branches'][$bi]['children'] ?? null) ? $n['branches'][$bi]['children'] : [], $amount);
                if ($sub === null) {
                    return null;
                }
                array_push($out, ...$sub);
            } elseif (($n['type'] ?? '') === 'approval') {
                $label = trim((string) ($n['approver']['memberFieldLabel'] ?? ''));
                $out[] = $label !== '' ? $label : trim((string) ($n['name'] ?? ''));
            }
        }

        return $out;
    }

    /**
     * 话里（客户原话、方案卡摘要 / 条目）带门槛的审批要求，按档归并：{op, number, roles（先后）, alone, said}。
     *
     * @param  list<string>  $texts
     * @return list<array{op: string, number: float, roles: list<string>, alone: bool, said: string}>
     */
    public static function statements(array $texts): array
    {
        $out = [];
        foreach ($texts as $text) {
            $groups = [];
            foreach (ApprovalWish::wishes((string) $text) as $w) {
                if (($w['tier_unsure'] ?? false) === true || $w['number'] === null || $w['op'] === null || $w['roles'] === []) {
                    continue;
                }
                $k = $w['op'].'|'.$w['number'];
                if (! isset($groups[$k])) {
                    $groups[$k] = ['op' => (string) $w['op'], 'number' => (float) $w['number'], 'roles' => [], 'alone' => false, 'said' => (string) $w['said']];
                } else {
                    $groups[$k]['said'] .= '，'.$w['said'];
                }
                foreach (self::spokenOrder((array) $w['roles'], (string) $w['said']) as $r) {
                    if (! in_array($r, $groups[$k]['roles'], true)) {
                        $groups[$k]['roles'][] = (string) $r;
                    }
                }
                $groups[$k]['alone'] = $groups[$k]['alone'] || (count($w['roles']) === 1 && preg_match(self::ALONE, (string) $w['said']) === 1);
            }
            foreach ($groups as $g) {
                // 同一档一句里点了好几个人，「一人」不成立
                if (count($g['roles']) > 1) {
                    $g['alone'] = false;
                }
                $out[] = $g;
            }
        }

        return $out;
    }

    /**
     * 逐档核：返回对不上的那几句（空 = 都对上了，或者流程看不懂没法核）。
     *
     * @param  list<string>  $texts
     * @return list<string>
     */
    public static function problems(Blueprint $after, string $formKey, array $texts): array
    {
        return self::check($after, $formKey, $texts)['problems'];
    }

    /**
     * 复测 F21（HK21 · S2）：核对的依据以客户原话（primary）为主，方案卡摘要 / 条目（secondary，模型写的）为辅。
     *  - 卡上说到的某一档，客户原话里也说到了（卡上那一档的金额落在客户说的某一档里）：以客户原话为准，卡上的不拿来判 ✗；
     *  - 「一千元以下」和另一档「一千及以上 / 起」同一个数：「以下 / 以内」按 < 读（两档互补）；
     *  - 两档在同一个数上都含边界（不超过 1000 + 达到 1000）：正好那个数归哪一档认不准，只报「认不准」，绝不判 ✗。
     *
     * @param  list<string>  $primary
     * @param  list<string>  $secondary
     * @return array{problems: list<string>, unsure: list<string>}
     */
    public static function check(Blueprint $after, string $formKey, array $primary, array $secondary = []): array
    {
        $p = array_map(static fn (array $st): array => $st + ['primary' => true], self::statements($primary));
        $s = array_map(static fn (array $st): array => $st + ['primary' => false], self::statements($secondary));
        $all = self::complement([...$p, ...$s]);
        $p = array_values(array_filter($all, static fn (array $st): bool => $st['primary']));
        $s = array_values(array_filter($all, static fn (array $st): bool => ! $st['primary']));
        // 卡上的这一档客户原话里说过了：以客户原话为准
        $s = array_values(array_filter($s, static function (array $st) use ($p): bool {
            foreach ($p as $q) {
                if (self::inTier(self::sample($st), $q)) {
                    return false;
                }
            }

            return true;
        }));
        $unsure = [];
        $keep = [];
        foreach ([...$p, ...$s] as $st) {
            if (($amb = self::ambiguous($st, [...$p, ...$s])) !== null) {
                $unsure[] = $amb;

                continue;
            }
            $keep[] = $st;
        }

        // 复测 F24（HK24 · G-3）：话里说了分档时，流程里每个门槛两边的金额都走一遍——同一个人在一条路上审两次也报（以前只取话里那几档的金额，叠出来的旧档上的重复看不到）
        $dups = $p !== [] ? self::dupLines($after, $formKey) : [];

        return ['problems' => array_values(array_unique([...self::lines($after, $formKey, $keep), ...self::orderLines($after, $formKey, $primary), ...$dups])), 'unsure' => array_values(array_unique($unsure))];
    }

    /** @return list<string> 流程里各门槛两边的金额上，同一个审批人出现两次的路径 */
    public static function dupLines(Blueprint $after, string $formKey): array
    {
        $amounts = [];
        foreach ($after->approvalFlows() as $f) {
            if (is_array($f) && (string) ($f['__columnKey'] ?? '') === $formKey) {
                foreach (ApprovalWish::rules(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : []) as $r) {
                    if (is_numeric($r['value'] ?? null) && in_array((string) ($r['operator'] ?? ''), ['gt', 'gte', 'lt', 'lte'], true)) {
                        array_push($amounts, (float) $r['value'] - 1, (float) $r['value'], (float) $r['value'] + 1);
                    }
                }
            }
        }
        sort($amounts);
        $lines = [];
        $seen = [];
        foreach (array_unique($amounts) as $amount) {
            $path = self::path($after, $formKey, (float) $amount);
            if ($path === null) {
                continue;
            }
            foreach (array_count_values($path) as $who => $n) {
                if ($n > 1 && ! isset($seen[$who.'|'.implode('>', $path)])) {
                    $seen[$who.'|'.implode('>', $path)] = true;
                    $lines[] = ApprovalWish::fmt((float) $amount).' 元的单子要过两次「'.$who.'」（现在是 '.implode(' → ', $path).'），同一个人重复审批';
                }
            }
        }

        return $lines;
    }

    /**
     * 复测 F22（HK22 · G-7）：没说金额的先后要求（「厨房总监审批之前插入区域经理审批」）——流程里两个人都在的每一条路上，
     * 先后要和说的一样；配反了照实报（以前只核带门槛的，配反了也不报）。
     *
     * @param  list<string>  $texts
     * @return list<string>
     */
    private static function orderLines(Blueprint $after, string $formKey, array $texts): array
    {
        $flow = null;
        foreach ($after->approvalFlows() as $f) {
            if (is_array($f) && (string) ($f['__columnKey'] ?? '') === $formKey) {
                $flow = $f;
            }
        }
        if ($flow === null) {
            return [];
        }
        $amounts = [0.0, 1.0E12];
        foreach (ApprovalWish::rules(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []) as $r) {
            if (is_numeric($r['value'] ?? null)) {
                array_push($amounts, (float) $r['value'] - 1, (float) $r['value'], (float) $r['value'] + 1);
            }
        }
        // 流程里出现过的审批人（各档的路径并起来）；话里点到其中两个、并说了先后的才核
        $paths = [];
        $labels = [];
        foreach (array_unique($amounts) as $amount) {
            $path = self::path($after, $formKey, (float) $amount);
            if ($path !== null && $path !== []) {
                $paths[] = $path;
                $labels = [...$labels, ...$path];
            }
        }
        $labels = array_values(array_unique($labels));
        $lines = [];
        foreach ($texts as $text) {
            foreach (preg_split('/[。；;\n]/u', (string) $text) ?: [] as $said) {
                foreach ($labels as $a) {
                    foreach ($labels as $b) {
                        if ($a === $b || mb_strpos($said, $a) === false || mb_strpos($said, $b) === false) {
                            continue;
                        }
                        $qa = preg_quote($a, '/');
                        $qb = preg_quote($b, '/');
                        // 「A 审批之前插入 B」「A 前面加一道 B」= 先 B 后 A；「先 B 再 A」同理
                        $want = preg_match('/'.$qa.'[^，,。；;]{0,6}(?:之前|以前|前面|前头)[^，,。；;]{0,4}(?:先|插入|插上|插|加上|加|增加|新增|新加|添加|添|安排|多加)[^，,。；;]{0,8}'.$qb.'/u', $said) === 1
                            || preg_match('/先[^，,。；;]{0,4}'.$qb.'[^。；;]{0,12}(?:再|然后|之后再|后)[^，,。；;]{0,4}'.$qa.'/u', $said) === 1;
                        if (! $want) {
                            continue;
                        }
                        foreach ($paths as $path) {
                            $x = self::find($path, $b);
                            $y = self::find($path, $a);
                            if ($x !== null && $y !== null && $x > $y) {
                                $lines[] = '审批是先「'.$a.'」再「'.$b.'」（现在是 '.implode(' → ', $path).'），和说的「'.mb_substr(trim($said), 0, 30).'」先「'.$b.'」再「'.$a.'」反了';
                            }
                        }
                    }
                }
            }
        }

        return array_values(array_unique($lines));
    }

    /** 这一档里取一个金额（> N 取 N+1，< N 取 N-1，含边界取 N） */
    private static function sample(array $st): float
    {
        return match ($st['op']) {
            'gt' => $st['number'] + 1,
            'lt' => $st['number'] - 1,
            default => (float) $st['number'],
        };
    }

    private static function inTier(float $x, array $st): bool
    {
        $n = (float) $st['number'];

        return match ($st['op']) {
            'gt' => $x > $n,
            'gte' => $x >= $n,
            'lt' => $x < $n,
            'lte' => $x <= $n,
            default => false,
        };
    }

    /** 「一千元以下 / 以内」和「一千及以上 / 起 / 达到一千」同一个数：以下按 < 读（两档互补，正好一千归上面那档） */
    private static function complement(array $sts): array
    {
        foreach ($sts as $i => $st) {
            if ($st['op'] !== 'lte' || preg_match('/以下|以内|之内|往下/u', (string) $st['said']) !== 1
                || preg_match('/不超过|不高于|不大于|没超过|没有超过|未超过|[（(]含|含本数|及以下/u', (string) $st['said']) === 1) {
                continue;
            }
            foreach ($sts as $o) {
                if ($o['op'] === 'gte' && abs((float) $o['number'] - (float) $st['number']) < 0.0001) {
                    $sts[$i]['op'] = 'lt';
                    break;
                }
            }
        }

        return $sts;
    }

    /** 两档在同一个数上都含边界：正好那个数归哪一档认不准 */
    private static function ambiguous(array $st, array $all): ?string
    {
        if (! in_array($st['op'], ['lte', 'gte'], true)) {
            return null;
        }
        foreach ($all as $o) {
            if (abs((float) $o['number'] - (float) $st['number']) < 0.0001 && in_array($o['op'], ['lte', 'gte'], true) && $o['op'] !== $st['op']) {
                return '正好 '.ApprovalWish::fmt((float) $st['number']).' 元的单子，「'.mb_substr((string) $st['said'], 0, 30).'」和「'.mb_substr((string) $o['said'], 0, 30).'」两档都沾边，归哪一档我认不准，这一档没法核对，请看一眼';
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function lines(Blueprint $after, string $formKey, array $statements): array
    {
        $lines = [];
        $seen = [];
        foreach ($statements as $st) {
            $sample = self::sample($st);
            $path = self::path($after, $formKey, $sample);
            if ($path === null) {
                continue;
            }
            $tier = '「'.ApprovalWish::opWord($st['op']).ApprovalWish::fmt($st['number']).'元」的单子';
            $now = $path === [] ? '现在没有人审（直接通过）' : '现在是 '.implode(' → ', $path);
            $idx = [];
            foreach ($st['roles'] as $r) {
                $at = self::find($path, $r);
                if ($at === null) {
                    $lines[] = $tier.'审批里没有「'.$r.'」（'.$now.'），和您说的「'.$st['said'].'」对不上';
                }
                $idx[] = $at;
            }
            for ($i = 1; $i < count($idx); $i++) {
                if ($idx[$i - 1] !== null && $idx[$i] !== null && $idx[$i - 1] > $idx[$i]) {
                    $lines[] = $tier.'是先「'.$st['roles'][$i].'」再「'.$st['roles'][$i - 1].'」（'.$now.'），和说的先「'.$st['roles'][$i - 1].'」再「'.$st['roles'][$i].'」反了';
                }
            }
            $count = [];
            foreach ($path as $p) {
                $count[$p] = ($count[$p] ?? 0) + 1;
            }
            foreach ($count as $p => $c) {
                if ($c > 1 && ! isset($seen['dup|'.$tier.$p])) {
                    $seen['dup|'.$tier.$p] = true;
                    $lines[] = $tier.'「'.$p.'」要审 '.$c.' 次（'.$now.'）';
                }
            }
            // 复测 F22（真实自检）：「不足五千门店店长批，满五千采购总监批」——两档互补、各点了不同的人：
            // 满五千那一档又先过门店店长（门店店长放在了两档共用的主流程上），和说的对不上（除非说了「还要 / 也要 / 再」）
            // 只在这条流程确实在管这一档时核（这一档点的人在路径上）；别的单的流程不拿来比
            $here = false;
            foreach ($st['roles'] as $m) {
                $here = $here || self::find($path, (string) $m) !== null;
            }
            foreach ($here ? $statements : [] as $other) {
                if ($other === $st || abs((float) $other['number'] - (float) $st['number']) > 0.0001
                    || in_array($other['op'], ['gt', 'gte'], true) === in_array($st['op'], ['gt', 'gte'], true)
                    || preg_match('/还要|也要|也得|还得|再[由让给交加]|另外|同时|一起|都要|都得|加上|多一/u', (string) $st['said']) === 1) {
                    continue;
                }
                foreach ($other['roles'] as $r) {
                    $mine = false;
                    foreach ($st['roles'] as $m) {
                        $mine = $mine || self::same((string) $m, (string) $r);
                    }
                    if (! $mine && self::find($path, (string) $r) !== null && ! isset($seen['cross|'.$tier.$r])) {
                        $seen['cross|'.$tier.$r] = true;
                        $lines[] = $tier.'也要「'.$r.'」审批（'.$now.'），可说的是「'.ApprovalWish::opWord($other['op']).ApprovalWish::fmt($other['number']).'元」的才由「'.$r.'」批，这一档是「'.implode('」「', $st['roles']).'」批';
                    }
                }
            }
            if ($st['alone']) {
                $others = array_values(array_unique(array_filter($path, fn (string $p): bool => ! self::same($p, $st['roles'][0]))));
                if ($others !== []) {
                    $lines[] = $tier.'除了「'.$st['roles'][0].'」还要「'.implode('」「', $others).'」审批（'.$now.'），和「'.$st['said'].'」对不上';
                }
            }
        }

        return array_values(array_unique($lines));
    }

    /** @param list<string> $path */
    private static function find(array $path, string $role): ?int
    {
        foreach ($path as $i => $p) {
            if (self::same($p, $role)) {
                return $i;
            }
        }

        return null;
    }

    private static function same(string $label, string $role): bool
    {
        $a = (string) preg_replace('/(?:审批人|审核人|签字人|审批|审核)$/u', '', trim($label));
        $b = (string) preg_replace('/(?:审批人|审核人|签字人|审批|审核)$/u', '', trim($role));

        return $a !== '' && $b !== '' && ($a === $b || (mb_strlen($b) >= 2 && str_contains($a, $b)) || (mb_strlen($a) >= 2 && str_contains($b, $a)));
    }
    /**
     * 复测 F19（自检会话 104）：「经理审批之前先让财务主管看一下」——话里先提到经理，审批顺序却是财务主管在前。
     * 「A 之前 / 以前 / 前面 先 … B」把 B 挪到 A 前面；其余照提到的先后。
     *
     * @param  list<string>  $roles
     * @return list<string>
     */
    public static function spokenOrder(array $roles, string $said): array
    {
        $roles = array_values(array_map('strval', $roles));
        for ($i = 0; $i < count($roles); $i++) {
            for ($j = $i + 1; $j < count($roles); $j++) {
                $a = preg_quote($roles[$i], '/');
                $b = preg_quote($roles[$j], '/');
                // 复测 F21（HK21 · S2）：「厨房总监审批之前插入一道区域经理审批」= 先区域经理、后厨房总监
                if (preg_match('/'.$a.'[^，,。；;]{0,6}(?:之前|以前|前面|前头|前)[^，,。；;]{0,4}(?:先|插入|插上|插|加上|加|增加|新增|新加|添加|添|放|安排|多加|多)[^，,。；;]{0,8}'.$b.'/u', $said) === 1) {
                    $moved = $roles[$j];
                    array_splice($roles, $j, 1);
                    array_splice($roles, $i, 0, [$moved]);
                }
            }
        }

        return $roles;
    }
}
