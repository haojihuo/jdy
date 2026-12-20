<?php

namespace App\Domain\Generation\Precheck\Rules;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Precheck\PrecheckIssue;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\PrecheckRule;

/**
 * 通用模式（没挂专家）的质量门槛（契约 17 · A6：「字段、流程、看板都要有」）。
 *
 * 字段数量在字段阶段已经卡了（少于 4 个回灌重来）、流程表单没审批流 ApprovalRules 已经报了，
 * 这里补「整套系统一个看板都没有」「一张流程表单都没有」两条。只给 warning：通用模式下需求本身可能就很简单。
 */
class GenericQualityRule implements PrecheckRule
{
    public function category(): string
    {
        return PrecheckIssue::CATEGORY_DATA_FLOW;
    }

    public function check(Blueprint $blueprint, PrecheckReport $report): void
    {
        if ($blueprint->formColumns() === []) {
            return;
        }

        if ($blueprint->dashboards() === []) {
            $report->add(PrecheckIssue::warning(
                $this->category(),
                'generic.no_dashboard',
                '这套系统还没有统计看板：通用模式按表单里的「分类 / 状态」下拉字段推导看板，现在的表单里没有可以分组统计的字段。',
                '告诉 AI「给 XX 表单加一个状态下拉字段并生成看板」，或在表单里补一个分类字段后重新生成。',
                PrecheckIssue::locator('artifacts', ['artifact_kind' => 'dashboard']),
            ));
        }

        if (count($blueprint->formColumns()) >= 4 && $blueprint->flowFormColumns() === []) {
            $report->add(PrecheckIssue::warning(
                PrecheckIssue::CATEGORY_APPROVAL,
                'generic.no_flow_form',
                '这套系统没有一张流程表单（需要审批的单据）。',
                '如果有需要审核、签字确认的单据，告诉 AI 把它改成流程表单。',
                PrecheckIssue::locator('outline'),
            ));
        }
    }
}
