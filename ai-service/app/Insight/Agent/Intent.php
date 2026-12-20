<?php

namespace App\Insight\Agent;

/**
 * 问题意图 → 这一轮怎么跑（快慢双模）。
 *
 * 规则分类，零成本、零延迟：简单查数 / 明细 / 闲聊走「快」档（不开服务端思考、token 上限小、
 * 工具预算小、回答骨架精简），对比走低档思考，归因分析走高档，报告走最高档。
 * 分错也不会答错——只是慢一点或简洁一点；模型仍然能调全部工具。
 */
final class Intent
{
    public const CHAT = 'chat';

    public const LOOKUP = 'lookup';

    public const DETAIL = 'detail';

    public const COMPARE = 'compare';

    public const ANALYSIS = 'analysis';

    public const REPORT = 'report';

    private const LABELS = [
        self::CHAT => '闲聊',
        self::LOOKUP => '快速查数',
        self::DETAIL => '明细',
        self::COMPARE => '对比',
        self::ANALYSIS => '深度分析',
        self::REPORT => '报告',
    ];

    public function __construct(
        public readonly string $kind,
        /** 开不开服务端深度思考 */
        public readonly bool $thinking,
        /** low / high / max（thinking 为 true 时有效） */
        public readonly string $effort,
        /** 单次回复 token 上限 */
        public readonly int $maxTokens,
    ) {}

    public static function classify(string $question, bool $fastThinking = false): self
    {
        $q = mb_strtolower(trim($question));

        if (preg_match('/^(你好|您好|hi|hello|嗨|在吗|在不在|谢谢|多谢|辛苦了|早上好|下午好|晚上好|你是谁|你能做什么|你会什么|能做什么|怎么用|帮助)[\s!！?？。~～,，]*$/iu', $q) === 1) {
            return new self(self::CHAT, false, 'low', 1024);
        }
        // 不用 max：实测 max 会把输出额度全花在思考上；篇幅长就多给输出额度
        if (preg_match('/报告|周报|月报|日报|简报|总结一下|汇报|复盘/u', $q) === 1) {
            return new self(self::REPORT, true, 'high', 12288);
        }
        // 明确要原因 / 建议的，哪怕句子里也有「比上月」也按分析走
        if (preg_match('/为什么|为何|原因|归因|分析|建议|评估|风险|复盘/u', $q) === 1) {
            return new self(self::ANALYSIS, true, 'high', 8192);
        }
        // 「列出 / 明细」优先于「异常」这类词：「列出本周所有异常处理单」是看明细，不是做分析
        if (preg_match('/列出|列一下|明细|清单|名单|哪些|哪几|有几|具体是|每一条|逐条|记录|详情|详细|看看都有|都有什么|都有哪/u', $q) === 1) {
            return new self(self::DETAIL, $fastThinking, 'low', 4096);
        }
        if (preg_match('/对比|比较|环比|同比|比上|相比|比去年|比上月|比上周|比昨天|[和跟与].{1,8}比|变化|增长|增幅|下降|降幅|涨|跌|\bvs\b|差多少|多了|少了/u', $q) === 1) {
            return new self(self::COMPARE, true, 'low', 6144);
        }
        if (preg_match('/怎么看|怎么样|如何|趋势|走势|异常|健康|值得关注|有什么问题|哪里有问题|情况/u', $q) === 1) {
            return new self(self::ANALYSIS, true, 'high', 8192);
        }
        if (mb_strlen($q) <= 40 && preg_match('/多少|几个|几台|几条|几次|几单|几人|合计|总共|一共|数量|总数|总量|总额|最高|最低|最多|最少|排名|排行|排序|前\s*\d+|top\s*\d*|第一|最大|最小|平均|均值|占比/u', $q) === 1) {
            return new self(self::LOOKUP, $fastThinking, 'low', 4096);
        }

        return new self(self::ANALYSIS, true, 'high', 8192);
    }

    public function label(): string
    {
        return self::LABELS[$this->kind] ?? $this->kind;
    }

    /** 快档（不开思考） */
    public function isFast(): bool
    {
        return ! $this->thinking;
    }

    /** 附在系统提示词末尾的本轮模式说明 */
    public function hint(): string
    {
        return match ($this->kind) {
            self::CHAT => '# 本轮模式：闲聊。用一两句话自然回应即可，不查数据、不套回答骨架、不出现具体数字。',
            self::LOOKUP => '# 本轮模式：快速查数。用户只想要一个数或一个排名：先 resolve_time（如有时间短语），直接 aggregate 取数，'
                .'回答 = 一句结论 + 一个 jdy:kpi 或 jdy:table 块（排名 / 分组加一个 jdy:chart），最后一行口径。'
                .'不做环比、不做归因、不写建议，除非用户问到。整轮尽量不超过 3 次工具调用。',
            self::DETAIL => '# 本轮模式：看明细。用 query_rows 取记录（挑 3～6 个最有信息量的字段，limit 50），'
                .'回答 = 一句结论（共多少条、最值得注意的一条）+ 一个 jdy:table 块 + 口径。不做环比和归因，不写建议。',
            self::COMPARE => '# 本轮模式：对比。核心是 compare_periods（或两次 aggregate）：回答 = 结论（变化幅度与方向）+ jdy:kpi（本期 / 上期 / 变化）+ 一个 jdy:table 或 jdy:chart + 简短归因（变化最大的那一组）+ 口径。建议最多一条。',
            self::REPORT => '# 本轮模式：报告式回答。按完整骨架写，多查几张相关表，归因和建议要具体；篇幅可以长一些。',
            default => '# 本轮模式：分析。按完整骨架写：结论 → 数据 → 变化与归因 → 建议 → 口径。',
        };
    }

    /** @return array{kind: string, label: string, thinking: bool, effort: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'label' => $this->label(), 'thinking' => $this->thinking, 'effort' => $this->effort];
    }
}
