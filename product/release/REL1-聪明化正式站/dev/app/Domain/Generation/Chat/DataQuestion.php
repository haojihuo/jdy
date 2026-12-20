<?php

namespace App\Domain\Generation\Chat;

use App\Domain\Generation\Artifacts\ReportSpec;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\FieldLocator;

/**
 * 工作台里问的是「数」而不是「系统」（W2）：「这个月哪个部门隐患最多」「上个月事故损失一共多少」「有几张证书快到期」。
 *
 * 搭系统的 AI 不读业务数据（也不该读），以前这类问题会被当成改系统、出一张莫名其妙的方案，或者答一句没用的话。
 * 现在规则直接认出来，不调模型：告诉他去「AI 问数」问（入口照平台实际），列出系统里已经能看到这个数的报表，
 * 再给一句「想固定成报表就这样说」。
 */
final class DataQuestion
{
    /** 问「数」的说法 */
    private const ASK = '/(哪个|哪些|哪家|哪位|谁).{0,10}(最多|最少|最高|最低|最大|最小|最长|最慢|最快|排第|靠前|靠后)|(最多|最少|最高|最低)的?是(哪|谁)|'
        .'(一共|总共|合计|累计|总计|共)(有)?(多少|几)|(有|是|发生了?|出了?|花了?|损失了?)(多少|几)(个|条|起|张|次|人|元|万|天|笔|单|项)?[？?]?$|'
        .'多少(个|条|起|张|次|人|钱|元|万|天|笔|单|项)|占比(是)?多少|(完成|闭环|合格|通过|超期|逾期)率(是)?多少|(快|将要?|马上)(要)?到期的?(有)?(几|多少|哪些)|(几|多少)(个|张|条|项|人|份)?.{0,8}(快|即将|将要?|马上)(要)?(到期|过期)/u';

    /** 时间、现状这类「问实际情况」的词 */
    private const NOW = '/这个月|本月|上个?月|今年|去年|本周|这周|上周|今天|昨天|最近|近\d+|目前|现在|当前|截至|至今|本季度?|上季度?|第.季度|\d+月份?/u';

    /** 改系统、问能力的说法：这些不是问数 */
    private const NOT = '/能不能|可不可以|可以吗|能否|支持|怎么(做|设|弄|配)|如何|加[个一上]|增加|新增|添加|做[个一]|改成|换成|删[掉除]|去掉|设置|配置|统计报表|看板上|驾驶舱|要能|帮我(加|做|改|建)|生成/u';

    /** 提需求的说法（「每个月看看…」「自动出个数」「要跟预算对一下」）：要做统计，不是问现在的数 */
    private const WANTS = '/每(个)?(月|周|天|日|季度?|年)|定期|自动|出个数|出个表|要跟|对一下|对比|比一比|看看|看一下|能看到|看得到|看得出|要能|想要|需要/u';

    public static function detect(string $text): bool
    {
        $text = trim($text);

        if ($text === '' || mb_strlen($text) > 60 || preg_match(self::NOT, $text) === 1 || preg_match(self::WANTS, $text) === 1) {
            return false;
        }

        if (preg_match(self::ASK, $text) !== 1 || preg_match('/字段|表单|填写项|审批|节点|模板|报表|页面|栏目|菜单/u', $text) === 1) {
            return false;
        }

        // 只认明确在问现在的数：带具体时间 / 「现在、目前」，或者是带问号的「哪个…最多？」。
        // 「哪个店问题最多」「各部门花了多少」不带时间、不带问号的，多半是在提「要做这个统计」的需求，交给后面按改系统处理
        return preg_match(self::NOW, $text) === 1
            || (preg_match('/[？?]\s*$/u', $text) === 1 && preg_match('/(哪个|哪些|哪家|哪位|谁|多少|几)/u', $text) === 1);
    }

    /**
     * 规则回复：去 AI 问数问 + 系统里已能看到的相关报表 + 想固定下来怎么说。
     */
    public static function reply(string $text, ?Blueprint $blueprint, bool $published): string
    {
        $lines = [];
        $lines[] = '这是在问系统里的实际数据。我是帮您搭系统、改系统的，不读也不改业务数据，所以这里答不了具体数字。';
        $lines[] = $published
            ? '查数请用「AI 问数」：在「AI 系统设置」里找到这套系统的卡片，点「AI问数」，直接问「'.mb_substr(trim($text), 0, 40).'」就行，它会去数据里算，还能出图。（套餐里要含 AI 问数）'
            : '这套系统还没发布，发布、有了数据之后，可以在「AI 系统设置」里这套系统的卡片上点「AI问数」直接这样问。';

        $related = $blueprint === null ? [] : self::relatedReports($text, $blueprint);

        if ($related !== []) {
            $lines[] = '系统里已经有能看到这个数的报表（在对应的统计页、看板上）：';

            foreach ($related as $flow) {
                $summary = ReportSpec::summary($flow);
                $lines[] = '- 「'.($flow['name'] ?? '').'」'.($summary !== '' ? '：'.$summary : '');
            }
        }

        $lines[] = '要是这个数想天天看，可以跟我说「加一张按部门统计隐患数的报表」这样的话，我把它做成固定报表放到看板上。';

        return implode("\n", $lines);
    }

    /** @return list<array<string, mixed>> 最多 3 张，按和问题的相似度 */
    private static function relatedReports(string $text, Blueprint $blueprint): array
    {
        $scores = [];

        foreach ($blueprint->dataFlows() as $i => $flow) {
            $described = ReportSpec::describe($flow);
            $haystack = (string) ($flow['name'] ?? '').' '.(string) ($flow['form_name'] ?? '').' '.implode(' ', $described['dimensions']).' '.implode(' ', $described['measures']);
            $score = FieldLocator::similarity($text, (string) ($flow['name'] ?? '')) + 0.5 * FieldLocator::similarity($text, $haystack);

            if ($score >= 6) {
                $scores[$i] = $score;
            }
        }

        arsort($scores);
        $flows = $blueprint->dataFlows();

        return array_values(array_map(static fn (int $i): array => $flows[$i], array_slice(array_keys($scores), 0, 3)));
    }
}
