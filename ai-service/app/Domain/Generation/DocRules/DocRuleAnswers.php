<?php

namespace App\Domain\Generation\DocRules;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Requirements\RequirementParser;

/**
 * 复测 F5 · G4：客户原话、追问卡里采纳的答案里说的「X 怎样了自动生成 Y」—— 认出是哪两张单据。
 *
 * 和 DocRuleSaid::ends 的区别：答案多半是「点检记录里勾了异常，自动生成一张维修单」这种简称（真名「日常点检记录」「报修与维修单」），
 * 这里按整句（逗号不切开）认，名字对不上时再按「与 / 和」拆开的半截、去掉「记录 / 单」的词根、末尾四个字认，
 * 只认唯一一个最长命中的，认不准就是 null（不瞎配，交给 Followthrough 照实说）。
 */
final class DocRuleAnswers
{
    /**
     * @param  list<string>  $texts
     * @return list<array{said: string, from: ?string, to: ?string, sentence: string}>  sentence：整句原话（「…，把学员和考试科目带上」点名要带的项在这里）
     */
    public static function wishes(Blueprint $bp, array $texts): array
    {
        $forms = [];
        foreach ($bp->formColumns() as $c) {
            $forms[(string) $c['key']] = (string) ($c['name'] ?? '');
        }
        $out = [];
        $seen = [];
        // 复测 F20（HK20 · S-4）：要生成的单按目录里的表名认，不要求以「单」结尾（「就生成材料采购申请」）
        $names = array_values(array_filter($forms, static fn (string $n): bool => $n !== ''));

        foreach ($texts as $text) {
            foreach (preg_split('/[。；;！!？?\n]+/u', (string) $text) ?: [] as $sentence) {
                $sentence = trim($sentence);
                if ($sentence === '' || mb_strlen($sentence) > 120 || ! (RequirementParser::ruleIntent(str_replace(['，', ','], '', $sentence)) || RuleTrigger::says($sentence, $names))) {
                    continue;
                }
                // 复测 F7 · G4：长句里只有一小句是规则（「…，偏差关闭后自动生成一条纠正预防措施」）：只拿那一小句去认、去说
                // 规则小句只写了「自动生成…」、触发条件在前一小句（「点检记录里勾了异常，自动生成一张维修单」）时把前一句带上
                $whole = $sentence;
                $start = 0;   // 规则小句（连同带上的前一小句）从第几小句起
                $clauses = array_values(array_filter(array_map('trim', preg_split('/[，,]+/u', $sentence) ?: []), static fn (string $c): bool => $c !== ''));
                $hits = array_keys(array_filter($clauses, static fn (string $c): bool => RequirementParser::ruleIntent($c) || RuleTrigger::says($c, $names)));
                // 复测 F17（HK17 · S-B1）：「印完质检不合格的，回头给开一张返工单」——条件在前一小句，单看哪一小句都不像规则：两小句连起来认
                if ($hits === [] && count($clauses) > 1) {
                    for ($i = 1; $i < count($clauses); $i++) {
                        if (RuleTrigger::says($clauses[$i - 1].'，'.$clauses[$i], $names)) {
                            $start = $i - 1;
                            $sentence = $clauses[$i - 1].'，'.$clauses[$i];
                            break;
                        }
                    }
                } elseif (count($clauses) > 1 && count($hits) === 1) {
                    $i = $hits[0];
                    $withPrev = $i > 0 && preg_match('/^(?:就|则|那就|便)?自动/u', $clauses[$i]) === 1;
                    // 复测 F18（HK18 · S-B1，原则 P2）：「配送签收时客户说花蔫了的，后面就补一张补送单」——规则小句自己没有条件、
                    // 前一小句是条件（「…的」「如果…」「…时」）：把条件小句带上，不能只拿「后面就补一张补送单」去建一条无条件的规则
                    if (! $withPrev && $i > 0 && RuleCondition::phrase($clauses[$i]) === null && RuleCondition::phrase($clauses[$i - 1].'，'.$clauses[$i]) !== null) {
                        $withPrev = true;
                    }
                    $start = $withPrev ? $i - 1 : $i;
                    $sentence = ($withPrev ? $clauses[$i - 1].'，' : '').$clauses[$i];
                }
                [$from, $to] = self::ends($sentence, $forms, $names);
                // 复测 F15（HK15 · G-A1）：「司机每天出车前填出车检查单，检查结果选不合格时自动生成一张车辆维修单」——
                // 来源单据在前一小句里（规则小句里只有「检查结果」）：只认出了目标单时，带上前一小句再认来源
                // 复测 F18（HK18 · G-A1）：「顾客取衣时填服务评价，评价选差评的，回头给开一张返洗单」——两小句拼接的路径（hits 为空）也一样：
                // 来源单在更前面的小句里，往前最多再找两小句
                if ($from === null && $to !== null && count($clauses) > 1 && count($hits) <= 1 && $start > 0) {
                    for ($back = 1; $back <= 2 && $start - $back >= 0 && $from === null; $back++) {
                        [$from2, $to2] = self::ends(implode('，', array_slice($clauses, $start - $back, $back)).'，'.$sentence, $forms, $names);
                        if ($from2 !== null && $to2 === $to) {
                            $from = $from2;
                        }
                    }
                }
                // 复测 F18（原则 P2）：话里没点来源单的名字（「顾客说宠物洗完皮肤发红了的，后面就补一张售后赔付单」），
                // 条件却正好对上某一张单（目标单以外）的一个选项（满意度回访单「回访结果」里的「皮肤发红」）：只有一张对得上就是它
                if ($from === null && $to !== null && ($phrase = RuleCondition::phrase($sentence)) !== null) {
                    $cands = [];
                    foreach (array_keys($forms) as $k) {
                        if ((string) $k !== $to && RuleCondition::mapAll($bp, (string) $k, $phrase) !== null) {
                            $cands[] = (string) $k;
                        }
                    }
                    // 几张都对得上时，挑目标单上「关联××」指着的那一张（售后赔付单的「关联回访单」）
                    if (count($cands) > 1) {
                        $refs = [];
                        foreach ($bp->fields($to) as $f) {
                            $ref = (string) ($f['specialSettings']['__targetFormKey'] ?? '');
                            if (($f['type'] ?? '') === 'select_data' && in_array($ref, $cands, true)) {
                                $refs[$ref] = true;
                            }
                        }
                        $cands = count($refs) === 1 ? [(string) array_key_first($refs)] : $cands;
                    }
                    if (count($cands) === 1) {
                        $from = $cands[0];
                    }
                }
                $key = $from.'|'.$to.'|'.($from === null || $to === null ? $sentence : '');
                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    $out[] = ['said' => $sentence, 'from' => $from, 'to' => $to, 'sentence' => $whole];
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $forms  key => 名字
     * @return array{0: ?string, 1: ?string}
     */
    public static function ends(string $sentence, array $forms, array $names = []): array
    {
        // 复测 F14（HK14 · B1）：「账实不符的自动出一张差异整改单」——「自动出 / 自动开」也是生成
        // 复测 F17（HK17 · S-B1）：「…不合格的，回头给开一张返工单」——不带「自动」的开 / 补 / 出 / 建，按 RuleTrigger 认出的位置切
        $at = RuleTrigger::verbAt($sentence, $names);
        if ($at === null) {
            if (preg_match('/(生成|新建|新开|创建|产生|下推|转成?|(?<=自动)(?:出|开))/u', $sentence, $m, PREG_OFFSET_CAPTURE) !== 1) {
                return [null, null];
            }
            $at = (int) $m[0][1];
        }
        $cut = mb_strlen(substr($sentence, 0, $at));
        $head = mb_substr($sentence, 0, $cut);
        $tail = mb_substr($sentence, $cut);
        $to = self::find($tail, $forms, null);
        $from = self::find($head, $forms, $to);

        return [$from, $to];
    }

    /** 唯一一个最长命中的表单 */
    private static function find(string $text, array $forms, ?string $not): ?string
    {
        $best = [];
        $bestLen = 0;

        foreach ($forms as $key => $name) {
            if ((string) $key === $not || $name === '') {
                continue;
            }
            $len = 0;
            foreach (self::variants($name) as $v) {
                if (mb_strlen($v) >= 2 && mb_strpos($text, $v) !== false) {
                    $len = max($len, mb_strlen($v));
                }
            }
            if ($len === 0) {
                continue;
            }
            if ($len > $bestLen) {
                [$best, $bestLen] = [[(string) $key], $len];
            } elseif ($len === $bestLen) {
                $best[] = (string) $key;
            }
        }

        if ($best === []) {
            // 复测 F15（HK15 · G-A1）：客户说的单据名和表名差一两个字（「出车检查单」↔「出车前检查单」）：只有一张对得上就认它
            $near = [];
            foreach ($forms as $key => $name) {
                if ((string) $key !== $not && $name !== '' && self::near($name, $text)) {
                    $near[] = (string) $key;
                }
            }
            if (count($near) === 1) {
                return $near[0];
            }

            return self::bySynonym($text, $forms, $not);
        }

        return count($best) === 1 ? $best[0] : null;
    }

    /** 复测 F6 · G4：客户说的业务叫法和表名对不上字（「验收通过后…」，表叫「来料检验单」）：同一组叫法里只有一张表对得上就认它 */
    private const SYNONYMS = [
        ['验收', '来料', '进料', '进货', '收货', '入厂检', 'IQC'],
        ['巡检', '点检', '巡查'],
        ['报修', '维修', '故障'],
        ['整改', '隐患'],
        ['客诉', '投诉', '客户反馈'],
        ['不合格', '不良', 'NCR'],
        // 复测 F17（HK17 · S-B1）：「印完质检不合格的…」→「印后质检记录」
        ['质检', '品检', '检验', '验货', 'QC'],
    ];

    private static function bySynonym(string $text, array $forms, ?string $not): ?string
    {
        foreach (self::SYNONYMS as $group) {
            $said = array_filter($group, static fn (string $w): bool => mb_strpos($text, $w) !== false);
            if ($said === []) {
                continue;
            }
            $hits = [];
            foreach ($forms as $key => $name) {
                if ((string) $key === $not || $name === '') {
                    continue;
                }
                foreach ($group as $w) {
                    if (mb_strpos($name, $w) !== false) {
                        $hits[] = (string) $key;
                        break;
                    }
                }
            }
            if (count($hits) === 1) {
                return $hits[0];
            }
        }

        return null;
    }

    /**
     * 复测 F15（HK15 · G-A1）：表名去掉一两个字（「出车前检查单」去「前」）出现在话里，或话里那一段比表名多一两个字、
     * 按顺序包含表名的每个字、首尾字一样（「出车安全检查单」↔「出车检查单」）；或者少了前面一两个字的修饰（「维修回访单」↔「回访单」）。
     * 表名至少四个字，免得「维修单」对上一切；调用方只在恰好一张表对得上时才认。
     */
    public static function near(string $name, string $text): bool
    {
        $chars = mb_str_split($name);
        $n = count($chars);
        if ($n < 4) {
            return false;
        }
        // 少一两个字（不删首尾字，剩下至少四个字）
        for ($i = 1; $i < $n - 1; $i++) {
            $one = $chars;
            unset($one[$i]);
            if ($n - 1 >= 4 && str_contains($text, implode('', $one))) {
                return true;
            }
            for ($j = $i + 1; $j < $n - 1; $j++) {
                $two = $one;
                unset($two[$j]);
                if ($n - 2 >= 4 && str_contains($text, implode('', $two))) {
                    return true;
                }
            }
        }
        // 少了前面一两个字的修饰（「维修回访单」说成「回访单」）：剩下至少三个字、以单 / 表结尾，后面不能紧跟别的字（「回访单号」不算）
        for ($cut = 1; $cut <= 2; $cut++) {
            $rest = implode('', array_slice($chars, $cut));
            if ($n - $cut >= 3 && preg_match('/(单|表)$/u', $rest) === 1
                && preg_match('/'.preg_quote($rest, '/').'(?![号据位种类型])/u', $text) === 1
                && preg_match('/'.preg_quote(implode('', array_slice($chars, 0, $cut)), '/').preg_quote($rest, '/').'/u', $text) !== 1) {
                return true;
            }
        }
        // 多一两个字
        $t = mb_str_split($text);
        $len = count($t);
        for ($extra = 1; $extra <= 2; $extra++) {
            $w = $n + $extra;
            for ($s = 0; $s + $w <= $len; $s++) {
                if ($t[$s] !== $chars[0] || $t[$s + $w - 1] !== $chars[$n - 1]) {
                    continue;
                }
                $k = 0;
                for ($p = $s; $p < $s + $w && $k < $n; $p++) {
                    if ($t[$p] === $chars[$k]) {
                        $k++;
                    }
                }
                if ($k === $n) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> 「报修与维修单」→ 报修与维修单、报修与维修、报修、维修单、维修 */
    private static function variants(string $name): array
    {
        $out = [$name, DocRuleFields::stem($name)];
        foreach (preg_split('/与|和|及|、|\//u', $name) ?: [] as $part) {
            $part = trim($part);
            if (mb_strlen($part) >= 2) {
                $out[] = $part;
                $out[] = DocRuleFields::stem($part);
            }
        }
        // 复测 F14（HK14 · N2）：「返修工单」客户常说「返修单」：X工单 / X任务单 → X单
        if (preg_match('/^(.{2,})(?:工单|任务单)$/u', $name, $m) === 1) {
            $out[] = $m[1].'单';
        }
        // 「日常点检记录」→「点检记录」：去掉前面的修饰，至少留四个字
        if (mb_strlen($name) >= 5) {
            $out[] = mb_substr($name, -4);
        }

        return array_values(array_unique(array_filter($out, static fn (string $v): bool => mb_strlen($v) >= 2)));
    }
}
