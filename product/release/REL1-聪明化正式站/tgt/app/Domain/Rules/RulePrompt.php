<?php

namespace App\Domain\Rules;

/**
 * 把规则写成一段给模型看的话，附在各阶段系统提示词的末尾。
 *
 * 平台强制规则与企业规则都写成「必须遵守」；平台的非强制规则写成「默认遵守」。
 * 能机检的规则会在产出后逐条校验（RuleChecker），所以这里也把机检口径写清楚，免得模型理解偏了白修一轮。
 */
final class RulePrompt
{
    /** @param  list<array<string, mixed>>  $rules */
    public static function text(array $rules): string
    {
        if ($rules === []) {
            return '';
        }

        $lines = ["【生成规则（平台与企业设定，优先级高于行业惯例；和用户在对话里的明确要求冲突时以用户为准，但「必须」项不能违反）】"];
        foreach (array_values($rules) as $i => $rule) {
            $must = $rule['scope'] === 'company' || $rule['mandatory'] ? '必须' : '默认';
            $line = ($i + 1).'. ['.$must.'·'.(RuleTypes::all()[$rule['type']]['label'] ?? $rule['type']).'] '.$rule['title'];
            $content = trim((string) $rule['content']);
            if ($content !== '' && $content !== $rule['title']) {
                $line .= '：'.$content;
            }
            $check = self::checkHint($rule);
            if ($check !== '') {
                $line .= '（机检口径：'.$check.'）';
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    public static function checkHint(array $rule): string
    {
        if (! RuleTypes::checkable($rule)) {
            return '';
        }
        $p = $rule['params'];
        $target = ['form' => '表单名', 'field' => '字段名', 'app' => '系统名'];

        return match ($rule['type']) {
            RuleTypes::NAMING => ($target[$p['target'] ?? 'form'] ?? '名称')
                .(isset($p['max_length']) ? "不超过 {$p['max_length']} 个字" : '')
                .(isset($p['prefix']) ? "，以「{$p['prefix']}」开头" : '')
                .(isset($p['suffix']) ? "，以「{$p['suffix']}」结尾" : '')
                .(isset($p['forbid_chars']) ? "，不含「{$p['forbid_chars']}」里的字符" : ''),
            RuleTypes::REQUIRED_FIELD => (match ($p['applies_to'] ?? 'all') {
                'flow_form' => '每张流程表单',
                'form' => '每张普通表单',
                default => '每张表单',
            }).(isset($p['form_name_contains']) ? "（名称含「{$p['form_name_contains']}」的）" : '')
                ."都有名为「{$p['label']}」的字段".(isset($p['field_type']) ? "，类型 {$p['field_type']}" : ''),
            RuleTypes::FIELD_TYPE => "名称含「{$p['label_contains']}」的字段类型必须是 {$p['field_type']}",
            RuleTypes::FLOW => "有名称含「{$p['field_label_contains']}」字段的流程表单，审批流至少 ".($p['min_approval_nodes'] ?? 2).' 个审批节点',
            RuleTypes::DASHBOARD => \App\Support\Text::trim((isset($p['min_dashboards']) ? "仪表盘至少 {$p['min_dashboards']} 个；" : '').(isset($p['min_charts']) ? "图表合计至少 {$p['min_charts']} 张" : ''), '；'),
            RuleTypes::FORBIDDEN => '名称里不出现：'.implode('、', $p['words']),
            RuleTypes::CUSTOM_PAGE => ! empty($p['disallow']) ? '不使用自定义页面' : "自定义页面不超过 {$p['max_pages']} 个",
            default => '',
        };
    }
}
