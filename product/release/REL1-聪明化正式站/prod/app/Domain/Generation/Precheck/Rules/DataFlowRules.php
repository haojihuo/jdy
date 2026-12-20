<?php

namespace App\Domain\Generation\Precheck\Rules;

use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Precheck\PrecheckIssue;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\PrecheckRule;

/**
 * 数据流规则。
 *
 * 数据工厂那边的发布校验相当严，而它发生在「同步到系统」跑到一半的时候 —— 表单
 * 建完了、审批配好了，卡在建数据流这一步。那种半截状态最难收拾，所以这里把
 * 能提前判的全判掉：输入节点指向的表单还在不在、要取的字段有没有被删、
 * 输出数据集有没有重名。
 */
class DataFlowRules implements PrecheckRule
{
    /** 平台 df_flows.flow_name 上限 */
    private const MAX_NAME = 128;

    public function category(): string
    {
        return PrecheckIssue::CATEGORY_DATA_FLOW;
    }

    public function check(Blueprint $blueprint, PrecheckReport $report): void
    {
        $flows = $blueprint->dataFlows();
        $report->stat('data_flows', count($flows));

        $names = [];
        $datasets = [];

        foreach ($flows as $index => $flow) {
            $columnKey = (string) ($flow['__columnKey'] ?? '');
            $locator = PrecheckIssue::locator('artifacts', [
                'column_key' => $columnKey,
                'artifact_kind' => 'data_flow',
                'artifact_index' => $index,
            ]);

            $name = (string) ($flow['name'] ?? '');

            if (! $blueprint->isFormColumn($columnKey)) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'data_flow.column_missing',
                    "数据流「{$name}」从栏目 {$columnKey} 取数，但它不是一张表单。",
                    '删掉这条数据流，或者把它改到别的表单上。',
                    $locator,
                ));

                continue;
            }

            if ($name === '') {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'data_flow.name_empty',
                    '有一条数据流没有名称。',
                    '给这条数据流起个名字。',
                    $locator,
                ));
            } elseif (mb_strlen($name) > self::MAX_NAME) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'data_flow.name_too_long',
                    "数据流名「{$name}」超过 ".self::MAX_NAME.' 个字符。',
                    '缩短数据流名称。',
                    $locator,
                ));
            } elseif (isset($names[$name])) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'data_flow.name_duplicate',
                    "有两条数据流都叫「{$name}」。",
                    '给其中一条改名。',
                    $locator,
                ));
            }

            $names[$name] = true;

            $dataset = (string) ($flow['dataset_name'] ?? '');

            if ($dataset !== '' && isset($datasets[$dataset])) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'data_flow.dataset_duplicate',
                    "有两条数据流都输出到数据集「{$dataset}」，后跑的会把先跑的覆盖掉。",
                    '给其中一条换个输出数据集名称。',
                    $locator,
                ));
            }

            $datasets[$dataset] = true;

            if (! in_array((string) ($flow['schedule'] ?? ''), DataFlowBuilder::SCHEDULES, true)) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'data_flow.schedule_unknown',
                    "数据流「{$name}」的调度周期不是数据工厂认识的预设。",
                    '改成每小时 / 每天 / 每周里的一种。',
                    $locator,
                ));
            }

            $data = is_array($flow['data'] ?? null) ? $flow['data'] : [];

            foreach (DataFlowBuilder::validate($data, $name)->errors() as $issue) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    $issue->code,
                    $issue->message,
                    '回到产物阶段让 AI 重新生成这条数据流。',
                    $locator,
                ));
            }

            $this->checkSources($data, $name, $blueprint->fields($columnKey), $locator, $report);
        }
    }

    /**
     * 输入节点要取的字段还在不在。
     *
     * 字段被删掉之后这条流照样能建、能发布，只是那一列永远是空的 —— 和打印模板
     * 绑了不存在的 fieldCode 是同一类静默失败。
     *
     * @param  array<int, array>  $fields
     * @param  array<string, mixed>  $locator
     */
    private function checkSources(array $data, string $flowName, array $fields, array $locator, PrecheckReport $report): void
    {
        $available = [];

        foreach ($fields as $field) {
            if (($field['parentId'] ?? null) === null) {
                $available[(string) ($field['code'] ?? '')] = true;
            }
        }

        foreach ($data['nodes'] ?? [] as $node) {
            if (($node['type'] ?? '') !== 'input') {
                continue;
            }

            foreach ($node['config']['select_field_codes'] ?? [] as $code) {
                if (isset($available[(string) $code])) {
                    continue;
                }

                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'data_flow.field_missing',
                    "数据流「{$flowName}」要取的字段 {$code} 在这张表单里已经不存在了。",
                    '回到产物阶段重新生成这条数据流，或者把它删掉。',
                    $locator,
                ));
            }
        }
    }
}
