<?php

namespace App\Domain\Expert;

/**
 * 一张表单在日常工作里的分量：天天要填的业务单据和台账在前，计划、目标、制度、统计在后。
 *
 * 蓝本按业务逻辑排（先计划、后执行），照着顺序取第一张，拿到的多半是一年填一次的计划。
 * 只看名称和是否走审批，企业自己写的专家资料也适用，不用给每份资料补标记。
 */
final class FormDuty
{
    /** 定规矩、定指标、写方案的：没有它们系统照样能用起来 */
    private const PLANNING = '/计划(?!与应收)|规划|目标|制度|规程|策略|规则|统计|指标|标准|方案|机构|预算|配置|会议|考核|奖惩|日历|口径|告知|公开|责任清单|需求清单|方法|评价$|迁移|历史|同步日志|导入批次/u';

    /** 主流程之外的：退、改、补、借，或者正式单据之前的询价、请购 */
    private const SIDE = '/退货|退换|调拨|盘点|管理人员|变更|更正|返工|暂停|协议|督办|报价|请购|外部|投诉|补勘|借阅|返还|归档|过程控制|评估与改进/u';

    /** 发现问题之后的下一步，少了它问题只登记不解决 */
    private const FOLLOW_UP = '/整改|复查|复验/u';

    private const RECORD = '/(?:单|记录|登记|许可证|作业票|日报|报工|随手拍)$/u';

    private const LEDGER = '/(?:台账|台帐|档案|主体)$/u';

    public static function weight(string $name, bool $isFlow): int
    {
        if (preg_match(self::PLANNING, $name) === 1) {
            return -25;
        }

        if (preg_match(self::SIDE, $name) === 1) {
            return 0;
        }

        $weight = match (true) {
            $isFlow, preg_match(self::RECORD, $name) === 1 => 15,
            preg_match(self::LEDGER, $name) === 1 => 10,
            default => 3,
        };

        return $weight + (preg_match(self::FOLLOW_UP, $name) === 1 ? 12 : 0);
    }

    /** 单号字段说的是哪张单据：「来源订单号」「原发货单号」→「订单」「发货单」。不是单号回 null */
    public static function sourceDocument(string $label): ?string
    {
        return preg_match('/^(?:来源|原|关联|对应)?(.{1,8}单)(?:编)?号$/u', FormConcept::fold($label), $m) === 1 && mb_strlen($m[1]) >= 2 ? $m[1] : null;
    }

    /** 「采购单」说的就是「采购订单」（按顺序都含这几个字）；「应收应付单」说的是「应收单」和「应付单」 */
    public static function abbreviates(string $short, string $name): bool
    {
        $stem = (string) preg_replace('/单$/u', '', FormConcept::fold($name));

        if ($stem !== FormConcept::fold($name) && mb_strlen($stem) >= 2 && str_contains($short, $stem)) {
            return true;
        }

        $pattern = implode('.*', array_map(static fn (string $c): string => preg_quote($c, '/'), mb_str_split($short)));

        return preg_match('/^.*'.$pattern.'$/u', FormConcept::fold($name)) === 1;
    }
}
