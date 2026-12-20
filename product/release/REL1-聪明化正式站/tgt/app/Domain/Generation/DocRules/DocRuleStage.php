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
    public static function run(Blueprint $blueprint, bool $seed): array
    {
        $doSeed = $seed && ! $blueprint->get('doc_rules_seeded', false);
        $bp = $blueprint;
        $inferred = [];
        $suggestions = [];

        if ($doSeed) {
            $existing = DocRules::all($bp);
            $have = [];
            foreach ($existing as $rule) {
                $have[(string) ($rule['source'] ?? '').'|'.(string) ($rule['target'] ?? '')] = true;
            }
            foreach (DocRuleInference::infer($bp) as $rule) {
                if (isset($have[$rule['source'].'|'.$rule['target']])) {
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

        [$settled, $notes] = DocRules::settle($bp);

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
            'doc_rule_notes' => $notes,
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
    public static function issues(array $notes): array
    {
        return array_map(static fn (string $m): array => [
            'level' => ValidationIssue::INFO,
            'code' => 'doc_rules.note',
            'message' => $m,
            'path' => null,
            'hint' => null,
        ], $notes);
    }
}
