<?php

namespace App\Domain\Generation\Precheck\Rules;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Precheck\PrecheckIssue;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\PrecheckRule;
use App\Domain\Rules\RuleChecker;

/**
 * 生成规则的机检结果进预检报告（契约 17 · A7「仍不合规在结果里标出」）。
 *
 * 一律是 warning：规则是企业 / 平台的约定，不是「导不进去」的硬伤，拦住发布只会让人绕开规则。
 * 字段阶段已经回灌模型修过一次，这里剩下的就是模型修不动、要人拿主意的。
 * 分组按违规落在哪里：表单 / 字段 → field，审批 → approval，目录 → outline，看板 / 自定义页面 → data_flow。
 */
class GenerationRulesCheck implements PrecheckRule
{
    /** @param  list<array<string, mixed>>  $rules */
    public function __construct(
        private readonly array $rules,
        private readonly int $customPages = 0,
    ) {}

    public function category(): string
    {
        return PrecheckIssue::CATEGORY_FIELD;
    }

    public function check(Blueprint $blueprint, PrecheckReport $report): void
    {
        if ($this->rules === []) {
            return;
        }

        $violations = RuleChecker::checkBlueprint($this->rules, $blueprint, $this->customPages);
        $report->stat('rule_violations', count($violations));

        foreach ($violations as $v) {
            [$category, $stage] = match ($v['type']) {
                'flow' => [PrecheckIssue::CATEGORY_APPROVAL, 'artifacts'],
                'dashboard', 'custom_page' => [PrecheckIssue::CATEGORY_DATA_FLOW, 'artifacts'],
                'naming', 'forbidden' => $v['column_key'] === null ? [PrecheckIssue::CATEGORY_OUTLINE, 'outline'] : [PrecheckIssue::CATEGORY_FIELD, 'fields'],
                default => [PrecheckIssue::CATEGORY_FIELD, 'fields'],
            };
            $report->add(PrecheckIssue::warning(
                $category,
                'rule.violated',
                '不符合生成规则「'.$v['rule_title'].'」：'.$v['message'],
                $v['rule_title'] === '平台统一要求'
                    ? '可以直接告诉 AI「按规则改」。'
                    : '可以直接告诉 AI「按规则改」，或在 AI 系统设置 → 生成规则里调整这条规则。',
                PrecheckIssue::locator($stage, array_filter(['column_key' => $v['column_key'], 'rule_id' => $v['rule_id']], static fn ($x): bool => $x !== null)),
            ));
        }
    }
}
