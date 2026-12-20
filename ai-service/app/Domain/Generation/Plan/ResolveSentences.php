<?php

namespace App\Domain\Generation\Plan;

/**
 * 处理会失效项 = 客户说了一句固定的话（契约 43 · 5.3）。句子由服务端按模板拼，前端不传自由文本。
 */
final class ResolveSentences
{
    /** @param array<string, mixed> $item PlanInvalids::build 的一项 */
    public static function for(array $item, string $choice, callable $formName): string
    {
        $form = $formName((string) $item['form']);
        $label = (string) $item['label'];
        $who = $item['item'] !== null ? $form.'的「'.$label.'」' : $label;
        $source = self::source($item, $formName);

        return match ($choice) {
            'drop' => match ((string) $item['edge_kind']) {
                'approval_member' => $who.'里，审批人不再从单子上取，这一步改成提交人的直属上级审批。',
                'approval_condition' => $who.'里，去掉按'.$source.'判断的那个条件。',
                default => $who.'也一起删掉。',
            },
            'manual' => match ((string) $item['edge_kind']) {
                'formula' => $who.'留着，不再自动计算，改成手填，已有内容保留。',
                'select_data' => $who.'留着，不再从那张单里选，改成手写一行字。',
                default => $who.'留着，不再从'.$source.'带，改成手写，已有内容保留。',
            },
            'retarget' => match ((string) $item['edge_kind']) {
                'approval_member' => $who.'里，审批人改成从单子上另一个选人的项里取。',
                default => $who.'里，改成按单子上另一项来判断。',
            },
            'keep_source' => $source.'不删了，保留原样，'.$who.'也不变。',
            default => throw new \InvalidArgumentException('unknown choice'),
        };
    }

    private static function source(array $item, callable $formName): string
    {
        $text = (string) ($item['cause']['text'] ?? '');
        // cause 文案形如「因为巡检单的「备注」删了」：取中间那段
        if (preg_match('/^因为(.+?)(整张删了|删了|挪走了|改了)$/u', $text, $m) === 1) {
            return $m[1];
        }

        return $formName((string) ($item['cause']['form'] ?? ''));
    }
}
