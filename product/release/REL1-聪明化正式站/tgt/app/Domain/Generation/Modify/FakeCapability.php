<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Contract\FieldMutator;

/**
 * 不许用手填的东西冒充平台的自动能力。
 *
 * 实测里的两次：「整改快到期了提前一天告诉我」→ 加了一个「到期提醒：已提醒 / 未提醒」单选；
 * 「每个月自动给我出个数」→ 新建一张「月度门店问题排名」表，问题数量、名次都要人填。回复却说「已加自动提醒」「每月自动统计」。
 *
 * 这两类在补丁器里直接驳回，驳回原因回灌给模型：做不到就在 reply 里照实说，统计用报表（regenerate_data_flow）。
 */
final class FakeCapability
{
    /** 「已提醒 / 未提醒」「已通知」这类：靠人手点，不会提醒任何人 */
    private const REMINDER_OPTION = '/^(已|未|没有?|待)(提醒|通知|推送|催办|发送)$/u';

    private const REMINDER_LABEL = '/(到期提醒|提醒状态|是否(已)?提醒|是否(已)?通知|提醒情况|通知状态)/u';

    /** 手填的统计 / 排名表 */
    private const STATS_FORM = '/(排名|排行|自动统计|自动汇总|(每月|月度|每周|周度|按月)[^，。]{0,6}(统计|汇总|排名))/u';

    public static function assertFieldIsReal(array $field): void
    {
        $label = trim((string) ($field['label'] ?? ''));
        $options = FieldMutator::optionLabels($field);
        $reminderOptions = array_filter($options, static fn (string $o): bool => preg_match(self::REMINDER_OPTION, trim($o)) === 1);

        if ($reminderOptions !== [] || preg_match(self::REMINDER_LABEL, $label) === 1) {
            throw PatchRejectedException::of(
                '「'.$label.'」是一个要人手点的填写项，不会真的提醒任何人，不能拿它当自动提醒。',
                '对话修改配不了自动提醒：去掉这一项，在 reply 里照实说做不到，并告诉用户平台的「表单日期提醒」在「基础设置 → 消息推送设置」里配。',
            );
        }
    }

    public static function assertFormIsReal(string $name, string $purpose): void
    {
        if (preg_match(self::STATS_FORM, $name) === 1 || preg_match('/(自动统计|自动汇总|自动排名|每月自动)/u', $purpose) === 1) {
            throw PatchRejectedException::of(
                '「'.$name.'」是一张要人手填的表，做不到自动统计或排名。',
                '统计、排名用报表：regenerate_data_flow 从数据流菜单里选一个按表单数据汇总的版式；没有合适的版式就在 reply 里照实说，不要建手填表冒充。',
            );
        }
    }
}
