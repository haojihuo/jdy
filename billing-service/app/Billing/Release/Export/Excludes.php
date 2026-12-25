<?php

namespace App\Billing\Release\Export;

/**
 * 整包导出现在「不包含哪些」（契约 67 §18.11）。全平台只有这一份：接口、页面、包里的说明都用它。
 * 以后补上一样，就从这里去掉一样。每次导出会存下当时的名单，旧包显示旧名单。
 */
final class Excludes
{
    /** 这一期不做导出的 */
    private const SAVE = '清除后找不回来，请先自己截图或导出留底';

    /** @return list<array{code: string, label: string, note: string}> */
    public static function now(): array
    {
        return [
            ['code' => 'DESIGN', 'label' => '表单设计、打印模板、单据规则、数据流和提醒的设置，还有菜单和权限的设置', 'note' => self::SAVE],
            ['code' => 'AI_CHAT', 'label' => 'AI 对话（包括做系统时和 AI 的讨论）和小工具', 'note' => self::SAVE],
            ['code' => 'WEIXIN', 'label' => '公众号的菜单、粉丝和消息记录', 'note' => self::SAVE],
            ['code' => 'CONTACT', 'label' => '员工的手机号、邮箱和头像', 'note' => self::SAVE],
            ['code' => 'LOGS', 'label' => '单据修改历史、操作记录和运行记录', 'note' => self::SAVE],
            ['code' => 'INVOICE', 'label' => '账单和发票', 'note' => '请到账单页下载，不会被清除'],
        ];
    }

    /** 某一次导出当时的名单；没存过的回 null，不拿现在的冒充 @return list<array{code: string, label: string, note: string}>|null */
    public static function of(object $e): ?array
    {
        $a = json_decode((string) ($e->excludes ?? ''), true);

        return is_array($a) ? $a : null;
    }

    /** @param list<array{code: string, label: string, note: string}> $list */
    public static function text(array $list): string
    {
        $by = [];
        foreach ($list as $x) {
            $by[$x['note']][] = $x['label'];
        }
        $out = "★ 这个包里不包含下面这些\r\n";
        foreach ($by as $note => $labels) {
            $out .= '  '.implode('、', $labels).'：'.$note."。\r\n";
        }

        return $out;
    }
}
