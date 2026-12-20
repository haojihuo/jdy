<?php

namespace App\Domain\Generation\DocRules;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\ValidationIssue;

/**
 * 产物阶段（审批、打印、报表那一格）顺带把「单据生成规则」铺好、对齐：
 *  - 建系统第一次展开（seed 且还没铺过）：按业务推断（DocRuleInference），和对话里已经加的合在一起（对话里的优先）；
 *  - 以后每次重新展开：只对齐（字段改过、删过、新单据的字段刚生成好 → DocRules::settle）。
 * 铺过一次就记 doc_rules_seeded：之后客户删掉的规则不会在下一次重新展开时自己长回来。
 */
final class DocRuleStage
{
    /**
     * @return array<string, mixed>  合进产物阶段返回值的几项：doc_rules、doc_rules_seeded、forms（表单改过时）、doc_rule_notes（给人看的说明，含配不全的建议）
     */
    public static function run(Blueprint $blueprint, bool $seed, array $said = [], bool $suggestOnly = false): array
    {
        $doSeed = $seed && ! $blueprint->get('doc_rules_seeded', false);
        $bp = $blueprint;
        $inferred = [];
        $saidRules = [];
        $suggestions = [];
        $proposals = [];

        if ($doSeed) {
            $existing = DocRules::all($bp);
            $have = [];
            foreach ($existing as $rule) {
                $have[(string) ($rule['source'] ?? '').'|'.(string) ($rule['target'] ?? '')] = true;
            }
            // 复测 F5 · G4：客户原话 / 追问里采纳的「X 怎样了自动生成 Y」先建（采纳了却没配，是这次复测的漏项）
            $allWishes = DocRuleAnswers::wishes($bp, $said);
            // 同一对单据在几段话里都说到时 wishes 只留第一句：带条件的那句要一段一段单独认
            $condWishes = [];
            foreach ($said as $text) {
                foreach (DocRuleAnswers::wishes($bp, [(string) $text]) as $w) {
                    if ($w['from'] !== null && $w['to'] !== null && RuleCondition::phrase((string) $w['said']) !== null) {
                        $condWishes[] = $w;
                    }
                }
            }
            foreach ($allWishes as $wish) {
                if ($wish['from'] === null || $wish['to'] === null || isset($have[$wish['from'].'|'.$wish['to']])) {
                    continue;
                }
                // 复测 F20（HK20 · S-1，原则 P2）：追问卡上选的「系统按巡检记录自动生成一张整改通知单」没有条件，
                // 客户原话里同一对单据却说了条件（「巡检结果是需整改的话就生成整改通知单」）——按带条件的那句建；
                // 条件对不上就不建（DocRuleInference::said 返回 null），由 Followthrough 照实说、问客户
                foreach ($condWishes as $other) {
                    if ($other['from'] === $wish['from'] && $other['to'] === $wish['to'] && RuleCondition::phrase((string) $wish['said']) === null
                        && RuleCondition::phrase((string) $other['said']) !== null) {
                        $wish = $other;
                        break;
                    }
                }
                $rule = DocRuleInference::said($bp, $wish['from'], $wish['to'], $wish['said']);
                // 复测 F24（HK24 · H24-S6，原则 P2 生成侧）：话里有条件（含「除了好评」这种否定说到的值），建出来却没有条件——不建，
                // 由 Followthrough 照实说条件没配上（绝不建一条谁都生成的规则）
                if ($rule !== null && RuleCondition::lacking($rule, (string) $wish['said'], $bp)) {
                    $rule = null;
                }
                // 复测 F15（HK15 · S-B2）：同一句里点名要带的项（「把学员和考试科目带上」）按客户的话带上（把握大时）
                if ($rule !== null) {
                    $rule = DocRuleCarry::apply($bp, $rule, DocRuleCarry::named((string) ($wish['sentence'] ?? $wish['said'])));
                }
                if ($rule !== null && DocRuleCheck::cycles(DocRules::put($bp, [...$existing, ...$saidRules, $rule])) === []) {
                    $saidRules[] = $rule;
                    $have[$wish['from'].'|'.$wish['to']] = true;
                }
            }
            $existing = [...$existing, ...$saidRules];
            // 复测 F14（HK14 · N2）：客户点过要生成的目标单（不管认没认准来源），不再按名字另推一条去同一个目标
            $wanted = [];
            foreach ([...$existing, ...array_map(static fn (array $w): array => ['target' => $w['to']], DocRuleAnswers::wishes($bp, $said))] as $r) {
                if (($r['target'] ?? null) !== null) {
                    $wanted[(string) $r['target']] = true;
                }
            }
            foreach (DocRuleInference::infer($bp) as $rule) {
                if (isset($have[$rule['source'].'|'.$rule['target']]) || isset($wanted[(string) $rule['target']])) {
                    continue;
                }
                // 复测 F14（HK14 · N2）：客户没说过的生成规则不自动建，只当建议列出来、在回复里写明，等客户一句话确认
                if ($suggestOnly) {
                    $proposals[] = '「'.DocRules::formName($bp, (string) $rule['source']).'」→「'.DocRules::formName($bp, (string) $rule['target']).'」（'.$rule['reason'].'）：可以'.DocRules::describe($bp, $rule, false)
                        .'。要的话跟我说「'.DocRules::formName($bp, (string) $rule['source']).($rule['trigger'] === 'approved' ? '审批通过后' : '').'自动生成'.DocRules::formName($bp, (string) $rule['target']).'」';

                    continue;
                }
                if ($rule['missing'] !== []) {
                    // 配不全的不建（不替客户放宽必填），只说一句缺什么
                    $suggestions[] = '可以配自动生成（'.$rule['reason'].'）。'.DocRules::missingText($bp, $rule).'。';

                    continue;
                }
                $inferred[] = $rule;
            }
            $bp = DocRules::put($bp, [...$existing, ...$inferred]);
        }

        [$settled, $notes, $pending] = DocRules::settle($bp);

        foreach ($saidRules as $rule) {
            $final = DocRules::between($settled, $rule['source'], $rule['target']);
            if ($final !== null) {
                // 复测 F15（HK15 · G-A1）：原话里的单据名和表名不完全一样时，照实说是按哪两张表配的
                $loose = array_values(array_filter([(string) $rule['source'], (string) $rule['target']], static fn (string $k): bool => ! str_contains((string) $rule['reason'], DocRules::formName($settled, $k))
                    && ! str_contains((string) $rule['reason'], DocRuleFields::stem(DocRules::formName($settled, $k)))));
                $notes[] = '按您选的配了自动生成单据：'.DocRules::describe($settled, $final, false).'（'.$rule['reason'].'）'
                    .($loose !== [] ? '（您说的单据名和表名不完全一样，是按「'.implode('」「', array_map(static fn (string $k): string => DocRules::formName($settled, $k), $loose)).'」配的）' : '').'。';
            }
        }

        foreach ($inferred as $rule) {
            $final = DocRules::between($settled, $rule['source'], $rule['target']);
            if ($final !== null) {
                $notes[] = '按业务建议配了自动生成单据（您没说过，是我推断的）：'.DocRules::describe($settled, $final, false).' 理由：'.$rule['reason'].'。不要的话跟我说「'.DocRules::formName($settled, (string) $rule['source']).'不用自动生成'.DocRules::formName($settled, (string) $rule['target']).'」。';
            }
        }

        $notes = [...$notes, ...$suggestions];

        $out = [
            'doc_rules' => DocRules::all($settled),
            'doc_rules_seeded' => $doSeed || (bool) $blueprint->get('doc_rules_seeded', false),
            'doc_rule_notes' => array_values(array_diff($notes, (array) ($pending['unmet'] ?? []))),
            // 复测 F13（HK13 阻塞②）：挂起后补配的结果（没配上的 / 配上的条件），流水线做完的那句话要给客户看
            'doc_rule_pending' => $pending,
            // 复测 F14（HK14 · N2）：按业务推断、没有建的建议（给客户看，等确认）
            'doc_rule_suggestions' => array_values(array_unique($proposals)),
        ];

        // 对话里客户说了可以先空着的必填项（allow_blank 挂在 pending 上、这时才落）改了表单，要一起写回去
        if (json_encode($settled->forms()) !== json_encode($blueprint->forms())) {
            $out['forms'] = $settled->forms();
        }

        return $out;
    }

    /**
     * 说明换成产物阶段的提示格式（artifact_notes）。
     *
     * @param  list<string>  $notes
     * @return list<array<string, mixed>>
     */
    public static function issues(array $notes, string $code = 'doc_rules.note'): array
    {
        return array_map(static fn (string $m): array => [
            'level' => ValidationIssue::INFO,
            'code' => $code,
            'message' => $m,
            'path' => null,
            'hint' => null,
        ], $notes);
    }
}
