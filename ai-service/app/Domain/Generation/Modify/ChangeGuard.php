<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 破坏性改动先确认。
 *
 * 算破坏性的：删表、删字段、删审批步骤、整条审批换掉丢了步骤、删报表，以及悄悄推翻用户前面定下来的东西（需求锁）。
 * 这些改动执行前要用业务话列出「会丢掉什么」，等用户说「可以」再落地。
 *
 * 用户这句话里点名要删（「把备注删掉」「复查那步不要了」），就是他自己确认过的，不再多问一遍。
 * 整条审批换掉不算点名：用户说的是「批的人太多了」，不是「把分派、老板、复查都去掉」。
 */
final class ChangeGuard
{
    private const KIND_NOUNS = [
        'form_removed' => '/(表单|单据|单子|这张表|整张表)/u',
        'data_flow_removed' => '/(报表|统计)/u',
        'field_removed' => '/(字段|这一项|这项|这一列|这列|填写项)/u',
        'node_removed' => '/(这一步|步骤|环节|节点)/u',
    ];

    private const DELETE_VERBS = '/(删|去掉|拿掉|弄掉|划掉|不要|不用|不需要|取消|撤掉|移除|砍掉|减掉|去除)/u';

    /** 名字后面这些尾巴不算「点名」的必要部分：「完工啥的」点到了「完工时间」「完工照片」 */
    private const LABEL_TAILS = '/(名称|名字|信息|情况|记录|编号|人员|字段|这一项|审批|审核|时间|日期|照片|图片|附件|说明|策略|档案|登记|管理|单据|单|表)$/u';

    /** 只念了尾巴的两个字也算点名（「师傅」之于「维修师傅」），但这些太泛的尾巴不算（「状态」点不到「单据状态」） */
    private const GENERIC_TAILS = ['时间', '日期', '金额', '状态', '备注', '说明', '名称', '照片', '图片', '附件', '编号', '类型', '数量', '单价', '地址', '电话', '内容', '记录', '信息', '情况', '人员', '档案', '登记', '管理', '单据'];

    /**
     * @return array{losses: list<string>, overridden: list<string>}
     *                                                                losses：要确认的；overridden：用户点名改掉的锁（照做，回复里说一声）
     */
    public static function inspect(Blueprint $before, Blueprint $after, ChangeDiff $diff, RequirementLocks $locks, string $instruction, ?PatternCatalog $patterns = null, array $selection = []): array
    {
        $losses = [];
        $deleteAsked = preg_match(self::DELETE_VERBS, $instruction) === 1;
        // 选中了它再说「不要了」，和点名是一回事
        $selected = array_flip(array_filter(array_map('strval', [
            ...(is_array($selection['ids'] ?? null) ? $selection['ids'] : []),
            (string) ($selection['flowCode'] ?? ''),
        ])));

        $all = preg_match('/(都|全部|所有|这些|全都|统统|其他|其余|剩下|别的)/u', $instruction) === 1;
        $perKind = array_count_values(array_column($diff->losses(), 'kind'));

        foreach ($diff->losses() as $item) {
            $kind = (string) $item['kind'];
            // 没念名字但说了「这张表单 / 第一张报表 / 这些报表都」：只删了一项，或者说了「都」，也算点名
            $byNoun = isset(self::KIND_NOUNS[$kind]) && preg_match(self::KIND_NOUNS[$kind], $instruction) === 1
                && ($all || ($perKind[$kind] ?? 0) === 1);
            $named = $kind !== 'flow_replaced' && $deleteAsked
                && ($byNoun || self::namedTarget($instruction, $item) || ($item['ref'] !== '' && isset($selected[$item['ref']])));

            if (! $named) {
                $losses[] = self::tidy((string) $item['loss']);
            }
        }

        $overridden = [];

        foreach ($locks->violations($before, $after, $instruction, $patterns) as $v) {
            // 字段、步骤整个删掉的，上面已经列过
            if ($v['silent']) {
                $losses[] = self::tidy((string) $v['text']);
            } else {
                $overridden[] = $v['text'];
            }
        }

        // 空的丢失项不许上卡：卡上出现「会丢掉这些：」下面却是空的，用户只会更糊涂
        $losses = array_values(array_filter(array_unique($losses), static fn (string $l): bool => $l !== ''));

        return ['losses' => $losses, 'overridden' => array_values(array_unique($overridden))];
    }

    /**
     * 这次改动本身的指纹：改了什么、丢了什么，和谁说的、怎么说的无关。
     *
     * 卡片出的时候记下它，同意时重算一遍：一样就说明执行的正是卡上写的那次改动，用户点「同意」/ 说「行」
     * 就是确认过了，不再拿原话重新判断「点没点名」（出卡和同意时拿来比对的原话不一样，会永远对不上）。
     * 中间系统被改过、改动变了，指纹就对不上，再按丢失项逐条比。
     */
    public static function changeFingerprint(ChangeDiff $diff, RequirementLocks $locks, Blueprint $before, Blueprint $after, ?PatternCatalog $patterns = null): string
    {
        $parts = array_map(static fn (array $i): string => $i['kind'].'|'.$i['ref'].'|'.$i['text'].'|'.(string) ($i['loss'] ?? ''), $diff->items);
        $parts[] = '--chains';
        foreach ($diff->chains as $form => $chain) {
            $parts[] = $form.'|'.$chain;
        }
        $parts[] = '--locks';
        foreach ($locks->violations($before, $after, '', $patterns) as $v) {
            $parts[] = (string) $v['text'];
        }

        return md5(implode("\n", $parts));
    }

    /** 拼丢失项时偶尔会留下空括号（「整张单据（）会一起没有」），去掉 */
    private static function tidy(string $loss): string
    {
        return trim((string) preg_replace('/（\s*）|\(\s*\)/u', '', $loss));
    }

    /** 这句话是不是在说删（「其他删」「删吧」「弄掉」）；「不要漏掉」「不用改」这类不算 */
    public static function asksToDelete(string $text): bool
    {
        $text = (string) preg_replace('/不要(?:漏|忘|少|太|超)|不用(?:改|动|管|担心)/u', '', $text);

        return preg_match(self::DELETE_VERBS, $text) === 1;
    }

    /** @param list<string> $losses */
    public static function fingerprints(array $losses): array
    {
        return array_values(array_map(static fn (string $l): string => md5($l), $losses));
    }

    /**
     * @param  list<string>  $losses
     * @param  list<string>  $acknowledged  用户已经确认过的指纹
     * @return list<string>
     */
    public static function unacknowledged(array $losses, array $acknowledged): array
    {
        return array_values(array_filter($losses, static fn (string $l): bool => ! in_array(md5($l), $acknowledged, true)));
    }

    /** @param list<string> $losses */
    public static function confirmText(array $losses, ChangeDiff $diff, Blueprint $after): string
    {
        $lines = ['这样改会丢掉下面这些，先跟您确认一下：'];

        // 复测 D4 · N5：同一处丢失只列一遍
        foreach (array_values(array_unique(array_map(static fn (string $l): string => self::tidy($l), $losses))) as $i => $loss) {
            $lines[] = ($i + 1).'. '.$loss;
        }

        // 和卡片上的条目（ModifyService::parkForConfirmation 取前 12 条）一样多；再多的说一声，不悄悄省掉
        $all = array_values(array_unique($diff->lines()));
        $changes = array_slice($all, 0, 12);

        if ($changes !== []) {
            $lines[] = '';
            $lines[] = '改完会是这样：';

            foreach ($changes as $change) {
                $lines[] = '- '.$change;
            }

            if (count($all) > 12) {
                $lines[] = '- …另外还有 '.(count($all) - 12).' 处小改动，右边能看到';
            }

            foreach ($diff->chainLines($after) as $chain) {
                $lines[] = '- '.$chain;
            }
        }

        $lines[] = '';
        $lines[] = '确定这样改，回一句「可以」；不想丢，说「算了」，或者告诉我哪些要留着。';

        return implode("\n", $lines);
    }

    private static function namedTarget(string $instruction, array $item): bool
    {
        // names 的最后一个是被删的那一项（第一个是所在表单）
        $names = $item['names'];
        $target = (string) end($names);

        if (RequirementLocks::mentions($instruction, $target)) {
            return true;
        }

        $wholeTable = in_array($item['kind'], ['form_removed', 'data_flow_removed'], true);

        // 删的是表里的一项时，先把表名本身从话里拿掉：「报修单上…弄掉」里的「报修」不是在点「报修时间」
        if (! $wholeTable && count($names) > 1) {
            $form = (string) $names[0];
            $instruction = str_replace(array_filter([$form, (string) preg_replace(self::LABEL_TAILS, '', $form)], static fn (string $s): bool => mb_strlen($s) >= 2), '', $instruction);
        }

        return self::mentionsLoosely($instruction, $target, $wholeTable);
    }

    /**
     * 小白不念全名：「派单时间 师傅 完工啥的」说的是「派单时间」「维修师傅」「完工时间」「完工照片」；
     * 「价格折扣 仓库库位」说的是「价格与折扣策略」「仓库与库位」两张表。
     *
     * 只在这句话本来就在说删的时候用（调用方先判 DELETE_VERBS），所以放宽一点不会误删。
     */
    public static function mentionsLoosely(string $text, string $label, bool $wholeTable = false): bool
    {
        $text = (string) preg_replace('/\s+/u', '', $text);
        $label = trim($label);

        if (mb_strlen($label) < 2) {
            return false;
        }

        // 去掉尾巴：「完工时间」→「完工」
        $core = (string) preg_replace(self::LABEL_TAILS, '', $label);
        if (mb_strlen($core) >= 2 && $core !== $label && mb_strpos($text, $core) !== false) {
            return true;
        }

        // 只念了最后两个字：「师傅」→「维修师傅」；太泛的尾巴不算
        $tail = mb_substr($label, -2);
        if (mb_strlen($label) >= 4 && ! in_array($tail, self::GENERIC_TAILS, true) && mb_strpos($text, $tail) !== false) {
            return true;
        }

        if (! $wholeTable) {
            return false;
        }

        // 整张表：「价格与折扣策略」拆成「价格」「折扣」，每段都念到了才算
        $parts = array_values(array_filter(array_map(
            static fn (string $p): string => (string) preg_replace(self::LABEL_TAILS, '', trim($p)),
            preg_split('/[与和及、\/（）()]+/u', $label) ?: [],
        ), static fn (string $p): bool => mb_strlen($p) >= 2));

        if (count($parts) < 1) {
            return false;
        }

        foreach ($parts as $part) {
            if (mb_strpos($text, $part) === false) {
                return false;
            }
        }

        return true;
    }
}
