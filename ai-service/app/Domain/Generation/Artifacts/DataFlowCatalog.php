<?php

namespace App\Domain\Generation\Artifacts;

/**
 * 数据流版式库。
 *
 * 和 PatternCatalog 的区别：这里一条内置的都没有。
 *
 * 「隐患整改闭环率怎么算」「证书提前几天预警」是行业口径，不是通用形状 —— 通用的
 * 「按某个字段分组计数」这种版式做出来谁都用不上，真正有价值的是「这个行业该盯哪
 * 几个数」。所以数据流版式只来自专家知识包，没挂专家的会话这一块就是空的，
 * 那也合理：不知道是什么行业的时候，本来就说不出该盯什么。
 */
class DataFlowCatalog
{
    /** @var array<string, array> code => definition */
    private array $flows = [];

    /**
     * 叠上专家知识包里的数据流版式。
     *
     * 和 PatternCatalog::withExpertTemplates 一样返回新实例：这个对象从容器里取，
     * 就地改会让某一次生成的行业版式渗到别的会话里。
     *
     * @param  array<string, array>  $flows
     */
    public function withExpertFlows(array $flows): self
    {
        if ($flows === []) {
            return $this;
        }

        $clone = clone $this;
        $clone->flows = array_replace($this->flows, $flows);

        return $clone;
    }

    /** @return array<string, array> code => definition，按 priority 升序 */
    public function all(): array
    {
        $flows = $this->flows;

        uasort($flows, static fn (array $a, array $b): int => ((int) ($a['priority'] ?? 999)) <=> ((int) ($b['priority'] ?? 999)));

        return $flows;
    }

    /**
     * 按 code 取版式。知识包里没有时再认通用的「按某一项排名」（RankingDataFlows，带后缀的也认）和自定义报表（ReportSpec）：
     * 对话里加的排名报表，产物阶段重新展开时要找得到，不然整次重展开会因「版式不存在」失败。
     */
    public function get(string $code): ?array
    {
        // 对话里按要求新搭的报表（report__xxxx）：版式在蓝图的 params.definition 里，这里给一个认得出的壳
        return $this->flows[$code] ?? RankingDataFlows::get($code) ?? (ReportSpec::isCustom($code) ? ReportSpec::stub($code) : null);
    }

    public function isEmpty(): bool
    {
        return $this->flows === [];
    }

    /**
     * 模型选型用的清单。
     *
     * 带上数据源表单 key 与它要用到的槽位：模型要判断「这套系统里有没有这张表」
     * 以及「表里有没有算得出这个指标的字段」，只给指标名字它判断不了。
     */
    public function menu(): string
    {
        $lines = [];

        foreach ($this->all() as $code => $flow) {
            $slots = [];

            foreach ((array) ($flow['source']['slots'] ?? []) as $slot => $spec) {
                $slots[] = $slot.'（'.(string) ($spec['label'] ?? $slot).'）';
            }

            $lines[] = sprintf(
                '- %s：%s —— %s｜数据源表单 %s｜槽位 %s',
                $code,
                (string) ($flow['name'] ?? $code),
                (string) ($flow['description'] ?? ''),
                (string) ($flow['source']['form_key'] ?? ''),
                $slots === [] ? '无' : implode('、', $slots),
            );
        }

        return implode("\n", $lines);
    }
}
