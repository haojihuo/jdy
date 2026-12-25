<?php

namespace App\Domain\Generation\Publishing;

/**
 * 这句话是不是在说「发布」这件事。只用规则，不调模型。
 *
 * 判断办法：先看有没有发布类的说法，再把句子里属于这件事的词全部去掉，一个字都不剩才算。
 * 「加个手机号字段然后发布」「发布公告怎么提交不了」「怎么自动同步库存」都会剩下别的内容，照旧交给原来的理解。
 */
final class PublishIntent
{
    public const PUBLISH = 'publish';

    public const WHY = 'why';

    public const WHAT = 'what';

    public const STATUS = 'status';

    public const HOLD = 'hold';

    private const VERB = '(?:发布|发上去|发出去|上线|同步|发吧|发了吧|给我发|直接发|发不|没发|未发)';

    /** 属于「发布这件事」的词，长的在前 */
    private const VOCAB = [
        '继续发布', '重新发布', '发布按钮', '发布到', '发布', '同步', '上线', '发上去', '发出去', '发', '补齐', '补上',
        '点不了', '点不动', '灰的', '灰色', '按钮', '没反应', '建成功', '建成', '建好', '建出来', '建完', '建', '做成', '做好', '做完', '生成',
        '正式系统', '系统', '线上', '正式', '应用', '东西', '表单', '单据', '表', '报表', '审批流', '审批', '打印模板', '看板', '页面', '栏目', '菜单', '规则', '地方', '部分',
        '为什么', '为啥', '为何', '怎么回事', '怎么', '咋回事', '咋', '什么原因', '原因', '是什么', '什么', '哪里', '哪儿', '哪些', '哪几个', '哪几张', '哪几项', '哪一步', '哪步', '哪个', '哪', '啥', '多少', '几个', '几张', '几项',
        '怎么样', '怎样', '如何', '出去', '过去', '成功', '失败', '报错', '错误', '出错', '错', '问题', '卡住', '卡', '不出去', '不上去', '不成', '不了', '不能', '没法', '没办法', '无法', '不行', '不', '没有', '没', '未', '还差', '差', '剩下的', '剩下', '剩',
        '能不能', '可不可以', '可以', '能', '是不是', '有没有', '到', '进度', '状态', '情况', '现在', '目前', '刚才', '上次', '这次', '最近', '一直', '老是', '总是', '又', '还是', '还在', '还', '已经', '已', '正在', '在', '都', '全部', '全', '所有', '一下子', '一下', '一次', '一版', '一遍', '先', '再', '试试', '试', '直接', '赶紧', '赶快', '马上', '立刻', '快点', '快', '继续', '重新', '开始', '确认', '确定',
        '我的', '我们的', '咱们的', '我们', '咱们', '我', '您', '你', '帮忙', '帮', '给', '请', '麻烦', '把', '将', '这个', '这套', '这一版', '这版', '那个', '那', '这', '整套', '整个', '它', '改动', '修改', '改的', '内容', '需要', '要', '想', '吗', '呢', '吧', '啊', '呀', '啦', '了', '的', '嘛', '么', '哈', '哦', '呗', '好', '行', '嗯', 'ok', '是', '有', '就', '也', '里', '上', '去', '来', '完', '个', '张', '项', '条', '看看', '看', '告诉', '说说', '说', '急着', '暂时', '别', '用', '点',
    ];

    /**
     * @param  list<string>  $names  这套系统里的栏目名、填写项名：话里提到带「发布 / 同步」的名字时，说的是那张单子
     */
    public static function match(string $text, array $names = []): ?string
    {
        $said = self::compact($text);
        if ($said === '' || mb_strlen($said) > 36 || ! self::aboutPublish($said)) {
            return null;
        }
        foreach ($names as $name) {
            $name = self::compact($name);
            if (mb_strlen($name) >= 3 && str_contains($said, $name) && preg_match('/发布|同步|上线/u', $name) === 1) {
                return null;
            }
        }
        if (self::residue($said) !== '') {
            return null;
        }

        return match (true) {
            preg_match('/^(?:那|就|我|先|好的?|嗯)*(?:别|不要|不用|暂时不|先不|不急着?|不)(?:急着|要)*(?:先)?(?:发布|上线|同步|发)(?:了|吧|啊|呀|啦)*$/u', $said) === 1 => self::HOLD,
            preg_match('/哪(?!里能|儿能)|(?<!为)(?:什么|啥)没|还差|剩下?(?:什么|哪|啥|多少|几)/u', $said) === 1
                && preg_match('/没|未|差|剩|失败|错|问题|不/u', $said) === 1 => self::WHAT,
            preg_match('/为什么|为啥|为何|怎么(?!样)|咋|原因|不了|不出去|不上去|不成|失败|报错|出错|没成功|没反应|点不|灰|卡|不能(?!不)|没法|没办法|无法/u', $said) === 1
                && preg_match('/能不能/u', $said) !== 1 => self::WHY,
            preg_match('/吗|么$|没$|没有$|了没|进度|状态|情况|怎么样|如何|哪|什么|能不能|可不可以|是不是|有没有|多少|呢$/u', $said) === 1 => self::STATUS,
            preg_match('/^(?:还|都)?没|已经|正在|还在/u', $said) === 1 => self::STATUS,
            default => self::PUBLISH,
        };
    }

    /**
     * 单看听不出、要看前后文的话：上一条就是发布的结果，或者正在发布、刚失败时才算。
     */
    public static function matchInContext(string $text): ?string
    {
        $said = self::compact($text);

        return match (true) {
            $said === '' || mb_strlen($said) > 14 => null,
            preg_match('/^(?:那|就|是|到底)*(?:哪里?|哪儿|哪个|哪些|哪几个|什么|啥)(?:地方|东西)?(?:出|有|里)?(?:错|错误|问题|不对|毛病|没建|没成)(?:了|吗|呢|啊|呀|的)*$/u', $said) === 1,
            preg_match('/^(?:还|现在还)(?:差|剩|缺)(?:什么|啥|哪些|哪几个|多少|几个|几项)(?:呢|啊|呀|没建)*$/u', $said) === 1 => self::WHAT,
            preg_match('/^(?:这|这是|那)?(?:为什么|为啥|怎么|咋)(?:回事|了|又?失败了?|又?不行了?|还是不行|没成功?|没成|会这样)(?:呢|啊|呀)*$/u', $said) === 1,
            preg_match('/^什么(?:情况|原因)(?:啊|呢|呀)*$/u', $said) === 1 => self::WHY,
            preg_match('/^(?:现在)?(?:都|全)?(?:好|行|成|成功|完|完成|弄好|做好|建好|搞定)了?(?:吗|没|没有|么)$/u', $said) === 1,
            preg_match('/^(?:现在)?(?:到)?(?:哪一?步|哪|什么进度|进度)(?:了|怎么样|如何|呢)*$/u', $said) === 1 => self::STATUS,
            preg_match('/^(?:那|那就|就|你|帮我|好的?)*(?:再|重新|重)(?:来|试|试试|弄|点)(?:一次|一下|一遍|试)?(?:吧|啊|呀)*$/u', $said) === 1,
            preg_match('/^(?:那|那就|就|你|帮我|好的?)*继续(?:吧|啊|呀|做|弄)*$/u', $said) === 1 => self::PUBLISH,
            default => null,
        };
    }

    /** 发布卡摆着时的点头：按钮还是要他自己点 */
    public static function nods(string $text): bool
    {
        return preg_match('/^(?:那|就|你|可以|好|好的|行|嗯+|对|是的|ok|确认|确定|同意|没问题|来|发|开始|直接|吧|啊|呀|了|的|弄|做)+$/iu', self::compact($text)) === 1;
    }

    private static function aboutPublish(string $said): bool
    {
        if (preg_match('/'.self::VERB.'/u', $said) === 1) {
            return true;
        }

        // 「哪里没建成」「还差哪几张没建好」：没说发布两个字，说的也是这件事
        return preg_match('/(?:哪|什么|啥|多少|几).*(?:没|未|没有)(?:建|做)(?:成|好|出来|完|成功)|(?:没|未|没有)(?:建|做)(?:成|好|出来|完|成功)的?(?:是|有)?(?:哪|什么|啥|多少|几)|补齐报表|系统.*(?:建好|建成|做好)了?(?:吗|没|没有|么)$/u', $said) === 1;
    }

    private static function residue(string $said): string
    {
        static $sorted = null;
        if ($sorted === null) {
            $sorted = self::VOCAB;
            usort($sorted, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        }

        return str_replace($sorted, '', $said);
    }

    private static function compact(string $text): string
    {
        return mb_strtolower(preg_replace('/[\s\p{P}\p{S}]+/u', '', $text) ?? '');
    }
}
