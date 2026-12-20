<?php

namespace App\Domain\Generation\Turn;

/**
 * 追问卡摆着时，客户在对话框里打的那句话是什么意思。
 *
 * 狠测 P5：「别的都按你说的来，返修…别另开」「怎么又问一遍。。我说了按你说的来，直接弄吧」每次都被当成补充，
 * 重新理解、重出一张卡（每次 2 次调用），不点「就按你说的办」永远出不了目录。
 *
 * 一句话拆成几段：
 *  - 点头的（按你说的来 / 直接弄吧 / 就这样 / 你定 / 都行 / 开始吧）→ adopt：按卡片默认的推荐往下走；
 *  - 抱怨的（怎么又问一遍 / 别问了）→ 不算内容；
 *  - 其余是内容（「返修就在原来那张单上记 别另开」）→ rest，并进需求里，由范围约束（ScopeLimits）兜住。
 * 话里正好念到了卡上某个选项（「材料不用记」）→ answers，按他打的字选，其余题用推荐。
 *
 * 纯规则，不调模型。
 */
final class ClarifyReply
{
    private const NAG = '/^(?:我|我们)?(?:不是|都|早就?|刚才|已经|前面|上面)*(?:说|讲)(?:过|了)+(?:的)?/u';

    private const OTHERS = '/^(?:别的|其他的?|其它的?|其余的?|剩下的?|其他那些|别的那些|剩下那些)(?:都|也|就)?/u';

    private const AGREE_BODY = '/^(?:那|那就|就|都|全|全部|先|嗯+|哦|噢|好吧?|好的|行吧?|可以吧?|ok|同意|确定|确认|都行|都可以|都好|看着办|看着来|随便|随意|听你的?|听您的?|没问题|没意见|这样|这么办|这么着|按|照|用|采用|你|您|系统|专家|推荐|建议|默认|说的|定|决定|来|办|做|弄|搞|建|生成|开始|执行|直接|赶紧|快|吧|了|啊|呀|啦|的|吗|嘛|呢|哈|就行|就好|即可|行|们|这个|这些|那些|常规|一般|通常|往下|往前|走|继续|下一步|推进|干|整|处理|规划|出目录|目录)+$/iu';

    private const AGREE_CORE = '/按|照|推荐|建议|默认|常规|往下|继续|下一步|推进|出目录|你定|您定|你决定|您决定|看着办|看着来|随便|随意|听你|听您|都行|都可以|都好|这样|这么办|直接|开始|没问题|没意见|同意|可以|确定|行|好|ok/iu';

    /** 狠测 K1：「这些我也说不太清」—— 不是内容，是让我们定 */
    private const DONT_KNOW = '/^(?:哎|唉|嗯|额|呃)*(?:这些|这个|那些|这块)?(?:我|我们)?(?:也|都)?(?:说不(?:太|大)?清(?:楚)?|不(?:太|大)?清楚|不(?:太|大)?懂|不知道|搞不清|拿不准|没想好)(?:了|啊|呀|哈)?$/u';

    private const COMPLAINT = '/^(?:怎么|咋|为啥|为什么|又|还)*(?:又|还|老|一直|总)(?:问|出|来|是)|问(?:了|过)(?:好几|几|一|两|三)?遍|别(?:再)?问了?|不要(?:再)?问了?|^烦|啰嗦|墨迹|磨叽|^(?:哎|唉|啊|额|呃)+$/u';

    /**
     * @param  array<int, array<string, mixed>>  $questions  卡上的题（key / type / options[key,label]）
     * @param  array<string, mixed>  $answered  已经答过的
     * @return array{adopt: bool, rest: string, answers: array<string, list<string>>}
     */
    public static function read(string $text, array $questions = [], array $answered = []): array
    {
        $clauses = array_values(array_filter(array_map('trim', preg_split('/[，,。.；;！!？?\n…~～、]+|\s+/u', trim($text)) ?: []), static fn (string $c): bool => $c !== ''));
        $adopt = false;
        $rest = [];

        foreach ($clauses as $clause) {
            if (self::agrees($clause)) {
                $adopt = true;

                continue;
            }

            if (preg_match(self::COMPLAINT, $clause) === 1 || preg_match(self::DONT_KNOW, $clause) === 1) {
                continue;
            }

            $rest[] = $clause;
        }

        $restText = implode('，', $rest);

        return [
            'adopt' => $adopt,
            'rest' => $restText,
            'answers' => self::typedAnswers($restText, $questions),
        ];
    }

    /** 这一段整段是在点头 */
    public static function agrees(string $clause): bool
    {
        $said = preg_replace('/[\s\p{P}\p{S}]+/u', '', $clause) ?? '';
        $said = preg_replace(self::NAG, '', $said, 1) ?? $said;
        $said = preg_replace(self::OTHERS, '', $said, 1) ?? $said;

        if ($said === '') {
            return false;
        }

        return preg_match(self::AGREE_BODY, $said) === 1 && preg_match(self::AGREE_CORE, $said) === 1;
    }

    /**
     * 他打的字里念到了哪道题的哪个选项。一道题只认一个最长的、没有歧义的；念不到就不替他选。
     *
     * @param  array<int, array<string, mixed>>  $questions
     * @return array<string, list<string>>
     */
    public static function typedAnswers(string $text, array $questions): array
    {
        $said = preg_replace('/[\s\p{P}\p{S}]+/u', '', $text) ?? '';

        if ($said === '') {
            return [];
        }

        $out = [];

        foreach ($questions as $question) {
            $key = (string) ($question['key'] ?? '');
            $best = null;
            $bestLength = 0;
            $tie = false;

            foreach (is_array($question['options'] ?? null) ? $question['options'] : [] as $option) {
                $label = preg_replace('/[\s\p{P}\p{S}]+/u', '', (string) ($option['label'] ?? '')) ?? '';
                $length = mb_strlen($label);

                // 「要 / 不要 / 有 / 没有」这类选项到处都能撞上（「什么库存的都不要」），不拿来认
                if ($length < 2 || preg_match('/^(?:不?要|不?需要|是|否|有|没有|对|不对|会|不会|可以|不可以|不用)$/u', $label) === 1 || ! str_contains($said, $label)) {
                    continue;
                }

                if ($length > $bestLength) {
                    [$best, $bestLength, $tie] = [(string) ($option['key'] ?? ''), $length, false];
                } elseif ($length === $bestLength) {
                    $tie = true;
                }
            }

            if ($key !== '' && $best !== null && $best !== '' && ! $tie) {
                $out[$key] = [$best];
            }
        }

        return $out;
    }
}
