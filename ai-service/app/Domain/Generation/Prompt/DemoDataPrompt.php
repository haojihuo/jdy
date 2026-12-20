<?php

namespace App\Domain\Generation\Prompt;

use App\Domain\Generation\DemoData\DemoDataPlan;

/**
 * 给一张表单编几行像样的演示数据。
 *
 * 要的是「打开系统就像已经用了半年」的那种数据：名字是真实行业里会出现的名字，
 * 数字之间互相说得通，状态有新有旧，日期散在最近半年。不是 lorem ipsum。
 *
 * 字段按 code 取值。关联字段不编文字，填一个序号指向我们给出的父表样例 ——
 * 由网关把序号换成真正的关联对象。
 */
final class DemoDataPrompt
{
    public function system(): string
    {
        return <<<'TEXT'
你是企业管理软件的演示数据生成器。给你一张表单的字段清单和业务背景，你要编出若干行真实可信的演示数据，只输出 JSON。

取值规则（按字段 type）：
- input_text / textarea：符合该行业、该字段含义的真实中文内容；编码类字段（含「编码/编号/代码」）用规整的大写字母+数字格式，同一列不重复。不要超过 max_length。
- number：数字（不要字符串），小数位不超过 precision；percent=true 的填 0~100 的百分数值；金额、数量、单价之间要互相说得通（金额 ≈ 数量×单价）。
- date_time：按 format 给字符串，日期落在「今天」之前的 6 个月内；像「交期/到期日」这种面向未来的字段可以晚于今天 1~2 个月。
- date_range：["开始", "结束"] 两个日期字符串，格式 YYYY-MM-DD，结束不早于开始。
- select / radio：必须是 options 里的某一个 label，一个字都不能差。多行之间状态要有分布（不要全是同一个），但偏向常见状态。
- multi_select / checkbox：options 里若干个 label 组成的数组。
- select_data：填整数序号 n（1 ≤ n ≤ 该字段 samples 的条数），表示引用第 n 条父表样例。结合样例里的名称把本行其它字段编得前后一致（比如选了某物料，规格字段就要写那个物料的规格）。
- subforms：每个子表给 1~4 行，子表行的字段同样按上面的规则取值。
- 没列出的字段不要出现；不要编造字段 code。

输出格式：
{"rows":[{"values":{"<code>":<值>,...},"subforms":{"<subform_id>":[{"<code>":<值>,...},...]}},...]}
行数按要求给足。只输出 JSON。
TEXT;
    }

    /**
     * @param  array<string, mixed>  $form  DemoDataPlan 里的一张表单
     * @param  array<string, mixed>  $context  {app, today, count, parent_samples: {formKey: [{label...}]}, siblings_hint}
     */
    public function user(array $form, array $context): string
    {
        $app = is_array($context['app'] ?? null) ? $context['app'] : [];
        $samples = is_array($context['parent_samples'] ?? null) ? $context['parent_samples'] : [];

        $lines = [];
        $lines[] = '业务背景：'.trim(($app['name'] ?? '').'　'.($app['domain'] ?? '').'　'.($app['description'] ?? ''));
        $lines[] = '今天：'.($context['today'] ?? date('Y-m-d'));
        $lines[] = '表单：「'.$form['name'].'」'.($form['purpose'] !== '' ? '（'.$form['purpose'].'）' : '').
            ($form['node_type'] === 'flow_form' ? '　这是需要审批的单据' : '　这是基础资料/台账');
        $lines[] = '需要行数：'.(int) ($context['count'] ?? 6);
        $lines[] = '';
        $lines[] = '主表字段：';

        foreach ($form['fields'] as $field) {
            $lines[] = $this->fieldLine($field, $samples);
        }

        foreach ($form['subforms'] as $subform) {
            $lines[] = '';
            $lines[] = '子表「'.$subform['label'].'」 subform_id='.$subform['id'].'：';

            foreach ($subform['fields'] as $field) {
                $lines[] = $this->fieldLine($field, $samples);
            }
        }

        // W2：报表 / 看板要用到的列，提醒模型编出有起伏、像真的一样的数
        $report = array_values(array_filter(array_map(static fn (array $f): string => in_array((string) $f['code'], (array) ($form['report_fields'] ?? []), true) ? '「'.$f['label'].'」' : '', $form['fields'])));

        if ($report !== []) {
            $lines[] = '';
            $lines[] = '统计报表会用到：'.implode('、', $report).'。这些列要像这个行业真实用了半年的数据：'
                .'分类 / 等级有多有少（常见的多、严重的少），金额、损失有大有小（多数小额、少数大额），'
                .'描述写具体（地点、设备、问题，例如「二车间反应釜东侧爬梯护栏松动」这类），不要每行雷同。';
        }

        $hint = trim((string) ($context['hint'] ?? ''));

        if ($hint !== '') {
            $lines[] = '';
            $lines[] = '补充要求：'.$hint;
        }

        $lines[] = '';
        $lines[] = '请输出 JSON。';

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, array<int, array<string, mixed>>>  $samples
     */
    private function fieldLine(array $field, array $samples): string
    {
        $type = (string) $field['type'];
        $line = '- '.$field['code'].'　「'.$field['label'].'」　type='.$type;

        if (in_array($type, DemoDataPlan::GATEWAY_FILLED, true)) {
            return $line.'　（系统自动填企业成员/部门，你不用给）';
        }

        if (! empty($field['required'])) {
            $line .= '　必填';
        }

        if (isset($field['options'])) {
            $line .= '　options='.json_encode(array_values($field['options']), JSON_UNESCAPED_UNICODE);
        }

        if ($type === 'number') {
            $line .= '　precision='.(int) ($field['precision'] ?? 0).(! empty($field['percent']) ? '　percent=true' : '');
        }

        if ($type === 'date_time') {
            $line .= '　format='.($field['format'] ?? 'YYYY-MM-DD');
        }

        if ($type === 'input_text') {
            $line .= '　max_length='.(int) ($field['max_length'] ?? 50);
        }

        if ($type === 'select_data') {
            $target = (string) ($field['target_form_key'] ?? '');
            $list = $target !== '' ? ($samples[$target] ?? []) : [];

            if ($target === '' || $list === []) {
                return $line.'　（暂无可引用的父表数据，留空不要填）';
            }

            $line .= '　引用「'.($field['target_form_name'] ?? $target).'」，samples（填序号）：';

            foreach (array_values($list) as $index => $sample) {
                $line .= "\n    ".($index + 1).'. '.$this->sampleText($sample);
            }
        }

        if (! empty($field['description'])) {
            $line .= '　说明：'.$field['description'];
        }

        return $line;
    }

    /** @param array<string, mixed> $sample */
    private function sampleText(array $sample): string
    {
        $parts = [];

        foreach ($sample as $label => $value) {
            if (is_scalar($value) && (string) $value !== '') {
                $parts[] = $label.'='.$value;
            }
        }

        return implode('，', array_slice($parts, 0, 6));
    }

    public function options(): array
    {
        // 留一轮修复：线上 66 张表单跑下来，偶尔有一张会因为 JSON 截断 / 格式不对而 502，
        // 重问一次就能过，比整张表单空着强
        // 复测 F11：宽表 10 行 6144 不够（会话 77 整改单截断）；DeepSeek 输出上限 8K
        return ['temperature' => 0.7, 'max_tokens' => 8192, 'max_repair_rounds' => 1];
    }
}
