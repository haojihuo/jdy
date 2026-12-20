<?php

namespace App\Domain\Generation\Precheck\Rules;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRuleConditions;
use App\Domain\Generation\DocRules\DocRuleFields;
use App\Domain\Generation\DocRules\DocRules;
use App\Domain\Generation\Precheck\PrecheckIssue;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\PrecheckRule;

/**
 * 自动生成单据的条件不能自相矛盾（复测 F6 · S2）。
 *
 * 「进料结论 = 拒收 并且 进料结论 = 让步接收」导得进平台、启用也不报错，只是永远不会生成——
 * 这种「静默失效」只有机器能提前看出来，所以算 error：自检不能说「能正常用」。
 */
class DocRuleConditionRules implements PrecheckRule
{
    public function category(): string
    {
        return PrecheckIssue::CATEGORY_RELATION;
    }

    public function check(Blueprint $blueprint, PrecheckReport $report): void
    {
        foreach (DocRules::all($blueprint) as $rule) {
            $source = (string) ($rule['source'] ?? '');
            $conditions = array_values(array_filter(is_array($rule['conditions'] ?? null) ? $rule['conditions'] : [], 'is_array'));

            if ($conditions === [] || ! $blueprint->isFormColumn($source)) {
                continue;
            }

            $conflict = DocRuleConditions::conflict($conditions, DocRuleFields::byId(DocRuleFields::root($blueprint->fields($source))));

            if ($conflict !== null) {
                $name = (string) ($rule['name'] ?? (DocRules::formName($blueprint, $source).' → '.DocRules::formName($blueprint, (string) ($rule['target'] ?? ''))));
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'doc_rule.condition_conflict',
                    '自动生成「'.$name.'」的条件：'.$conflict.'。',
                    '跟 AI 说清楚什么情况下生成，例如「进料结论是拒收或让步接收时生成」。',
                    PrecheckIssue::locator('artifacts', ['column_key' => $source, 'doc_rule' => (string) ($rule['key'] ?? '')]),
                ));
            }
        }
    }
}
