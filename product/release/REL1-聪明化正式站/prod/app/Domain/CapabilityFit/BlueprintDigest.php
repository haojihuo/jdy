<?php

namespace App\Domain\CapabilityFit;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 把蓝图压成给能力匹配 / 需求书模型看的一段文字：目录、每张表单的字段（逻辑键 + 名称 + 类型）、已经生成的产物。
 * 字段的逻辑键（code）要原样给：需求书的「数据来源」要引用它，发布后页面 AI 靠名称和它对上平台里的真实字段。
 */
final class BlueprintDigest
{
    /** 每张表单最多列多少个字段 */
    private const MAX_FIELDS = 30;

    public static function text(Blueprint $blueprint, bool $withFields = true): string
    {
        $lines = ['系统：'.$blueprint->appName()];
        $byKey = $blueprint->columnsByKey();

        $lines[] = '【目录（key｜类型｜名称｜上级｜用途）】';
        foreach ($blueprint->columns() as $c) {
            $type = (string) ($c['node_type'] ?? '');
            $lines[] = sprintf('- %s｜%s｜%s｜%s｜%s', (string) ($c['key'] ?? ''), $type, (string) ($c['name'] ?? ''), (string) ($c['parent_key'] ?? '-'), mb_substr((string) ($c['purpose'] ?? ''), 0, 60));
        }

        if ($withFields) {
            $lines[] = '【表单字段（表单 key：字段 code=名称(类型)）】';
            foreach ($blueprint->formColumns() as $c) {
                $key = (string) ($c['key'] ?? '');
                $fields = [];
                foreach (array_slice($blueprint->fields($key), 0, self::MAX_FIELDS) as $f) {
                    if (($f['parentId'] ?? null) !== null || in_array((string) ($f['type'] ?? ''), ['divider', 'description', 'grid', 'tabs'], true)) {
                        continue;
                    }
                    $fields[] = (string) ($f['code'] ?? '').'='.(string) ($f['label'] ?? '').'('.(string) ($f['type'] ?? '').')';
                }
                $lines[] = "- {$key}《".(string) ($c['name'] ?? $key).'》：'.($fields === [] ? '（字段未生成）' : implode('，', $fields));
            }
        }

        $flows = array_map(static fn (array $f): string => '《'.(string) ($f['form_name'] ?? $f['__columnKey'] ?? '').'》', $blueprint->approvalFlows());
        $prints = array_map(static fn (array $p): string => '《'.(string) ($p['form_name'] ?? $p['name'] ?? $p['__columnKey'] ?? '').'》', $blueprint->printTemplates());
        $dataFlows = array_map(static fn (array $f): string => (string) ($f['name'] ?? ''), $blueprint->dataFlows());
        $dashboards = array_map(static fn (array $d): string => (string) ($d['name'] ?? ''), $blueprint->dashboards());
        $pages = array_map(static fn (array $p): string => (string) ($p['name'] ?? ''), $blueprint->aggregatePages());
        $lines[] = '【已生成的产物】';
        $lines[] = '- 审批流：'.($flows === [] ? '无' : implode('、', $flows));
        $lines[] = '- 打印模板：'.($prints === [] ? '无' : implode('、', $prints));
        $lines[] = '- 数据工厂报表：'.($dataFlows === [] ? '无' : implode('、', $dataFlows));
        $lines[] = '- 仪表盘：'.($dashboards === [] ? '无' : implode('、', $dashboards));
        $lines[] = '- 聚合页：'.($pages === [] ? '无' : implode('、', $pages));

        return implode("\n", $lines);
    }

    /** 澄清阶段的问答 */
    public static function answers(Blueprint $blueprint): string
    {
        $questions = [];
        foreach ($blueprint->questions() as $q) {
            if (is_array($q) && isset($q['key'])) {
                $questions[(string) $q['key']] = (string) ($q['title'] ?? $q['question'] ?? $q['key']);
            }
        }
        $lines = [];
        foreach ($blueprint->answers() as $key => $answer) {
            $value = is_array($answer) ? ($answer['value'] ?? $answer['text'] ?? $answer) : $answer;
            $value = is_array($value) ? implode('、', array_map('strval', array_filter($value, 'is_scalar'))) : (string) $value;
            if (trim($value) === '') {
                continue;
            }
            $lines[] = '- '.($questions[(string) $key] ?? (string) $key).'：'.mb_substr($value, 0, 200);
        }

        return $lines === [] ? '（无）' : implode("\n", $lines);
    }
}
