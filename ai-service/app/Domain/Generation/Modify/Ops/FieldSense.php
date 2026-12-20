<?php

namespace App\Domain\Generation\Modify\Ops;

/**
 * 对话里加项时按名字补类型（W3 · 表单聪明化）。
 *
 * 模型偶尔漏写 type，或者把「现场照片」「整改费用」「完成日期」写成单行文本：照片传不上、金额算不了、日期排不了序。
 * 只在名字说得很清楚时纠正，而且只纠正两种情况：
 *  - 没写 type：按名字猜（人、部门也猜）；
 *  - 写的是单行文本：只改照片 / 附件 / 日期 / 金额 / 数量这几种一看就不该手打的（人名可能是外单位的人，不动）。
 * 写了别的类型的一律照写的来。
 */
final class FieldSense
{
    /** @var list<array{0: string, 1: array<string, mixed>, 2: bool}> 名字规则 → 类型；第三项 = 单行文本也纠正 */
    private const RULES = [
        ['/(照片|图片|相片|截图|拍照|影像|签字照)$|^(拍照|现场照片)/u', ['type' => 'image_upload'], true],
        ['/(附件|文件|扫描件|报告原件|证书文件)$/u', ['type' => 'attachment'], true],
        ['/(日期|时间|到期日|截止日)$/u', ['type' => 'date_time'], true],
        ['/(金额|费用|单价|总价|价格|成本|预算|罚款|赔偿|报价|合计金额|总额)$/u', ['type' => 'number', 'semantic' => 'money'], true],
        ['/(数量|人数|次数|天数|台数|件数|个数|时长|工时|小时数|分数|得分|评分)$/u', ['type' => 'number'], true],
        ['/(负责人|责任人|检查人|审批人|审核人|整改人|验收人|申请人|经办人|处理人|监护人|操作人|填报人|维修人|执行人)$/u', ['type' => 'member_picker'], false],
        ['/(部门|科室|车间|班组)$/u', ['type' => 'department_picker'], false],
    ];

    /** @param array<string, mixed> $spec */
    /** 选项里有一对互相排斥的（X / 不X、未X、非X，是 / 否，通过 / 不通过，合格 / 不合格） */
    public static function exclusive(array $options): bool
    {
        $labels = array_values(array_filter(array_map(static fn ($o): string => trim(is_array($o) ? (string) ($o['label'] ?? $o['value'] ?? '') : (string) $o), $options)));
        if (count($labels) < 2) {
            return false;
        }
        $set = array_flip($labels);
        foreach ($labels as $l) {
            $core = (string) preg_replace('/^(已|已经)/u', '', $l);
            foreach (['不', '未', '非', '没有', '无'] as $neg) {
                if (isset($set[$neg.$core]) || isset($set[$core.$neg.'通过']) || isset($set[$neg.$l])) {
                    return true;
                }
            }
            if (preg_match('/^(.{1,6})(?:不通过|未通过|不合格)$/u', $l, $m) === 1 && (isset($set['已'.$m[1]]) || isset($set[$m[1].'通过']) || isset($set[$m[1].'合格']))) {
                return true;
            }
        }

        return isset($set['是'], $set['否']);
    }

    public static function refine(array $spec): array
    {
        $label = trim((string) ($spec['label'] ?? ''));
        $type = trim((string) ($spec['type'] ?? ''));

        if (is_array($spec['children'] ?? null)) {
            $spec['children'] = array_map(static fn ($c) => is_array($c) ? self::refine($c) : $c, $spec['children']);
        }

        // 复测 F6 · 轻微：复选框配了互斥的几项（已复核 / 复核不通过 / 需重新围堵）—— 勾上两个就自相矛盾。
        // 「已X」「是否X」这种打勾项只留一项「X」（客户点名要复选框，类型不动）；其它的改成单选
        if (in_array($type, ['checkbox', 'checkbox_group'], true) && is_array($spec['options'] ?? null) && self::exclusive($spec['options'])) {
            if (preg_match('/^(已|是否)/u', $label) === 1) {
                $spec['options'] = [preg_replace('/^是否/u', '已', $label)];
            } else {
                $spec['type'] = 'radio';
            }

            return $spec;
        }

        if ($label === '' || ($type !== '' && $type !== 'input_text') || isset($spec['options']) || isset($spec['options_from'])) {
            return $spec;
        }

        foreach (self::RULES as [$pattern, $set, $fixText]) {
            if (preg_match($pattern, $label) === 1) {
                if ($type === 'input_text' && ! $fixText) {
                    return $spec;
                }

                return $set + $spec;
            }
        }

        return $type === '' ? ['type' => 'input_text'] + $spec : $spec;
    }
}
