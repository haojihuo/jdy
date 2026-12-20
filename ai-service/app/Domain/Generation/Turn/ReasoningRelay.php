<?php

namespace App\Domain\Generation\Turn;

/**
 * 把模型真实的思考过程（reasoning 流）过滤后推给当前回合（契约 30 · 2.4，用户打开「深度思考」时）。
 *
 * 模型思考时会复述系统提示词（里面有平台规则）、列 JSON 结构、念字段编码，这些不能给用户看，也没人看得懂。
 * 所以按句攒：凑够一句再判断，整句放行或整句丢弃，不做逐字转发。丢弃：
 *   1. 和系统提示词有一长段原文重合的（用户自己说过的话、附件里的内容不算）；和任务说明有更长一段重合的；
 *   2. 提到提示词 / JSON / 字段编码这类技术内容，或本身就是代码、结构化数据的；
 *   3. 像密钥的、以外文为主的、夹着外文单词的（「But …」「Q2 why: …」这类草稿残句，读起来不成话）；
 *   4. 加引号引用了系统提示词里的说法，哪怕只有几个字。
 *   5. 自言自语和半句话（F3，会话 63）：「太好了」「开始写」「字段新建」「清单：」这类不到 5 个字的、以冒号收尾的、
 *      带箭头的草稿，以及在盘算输出本身的（篇幅、截断、开始写、程序核对……）。
 *   6. F4（HK4）：第三人称揣摩（「他是想把…」）、给自己派活（「我直接删掉就行」）、问自己的问句、
 *      起草看板时的草稿行（「- 本月拒收批数?」「"本月终检不合格数量" 9」）。
 * 宁可少显示几句，也不冒险。全被过滤掉时不算「有真实思考」，前端看到的仍是模型写在结果里的那段简述。
 */
final class ReasoningRelay
{
    /** 归一化（去标点空白）后连续重合多少个字算照抄 */
    private const SYSTEM_OVERLAP = 12;

    private const TASK_OVERLAP = 24;

    /** 一直没有断句时，攒到多少字也判断一次 */
    private const MAX_SENTENCE = 160;

    private const TECHNICAL = '/提示词|系统提示|代码块|数组|枚举|布尔|数据结构|占位符'
        .'|json|schema|prompt|markdown|snake|camel|undefined'
        .'|(?<![a-z])(?:key|keys|id|ids|api|token|tokens|null|true|false|string|array|object|type|scope)(?![a-z])'
        .'|[a-z]+_[a-z_]+|[{}\[\]<>]|=>|::|"\s*:/iu';

    /** 盘算输出本身、或纯语气的自言自语 */
    private const SELF_TALK = '/开始写|现在写|写吧|再写|开始输出|输出长度|篇幅|截断|总长度|让我|我这样写|这样写|程序核对|太好了|好了|算了|等等|嗯|呃|字段新建|逐个设计|先这样|就这样吧|没问题吧|可行[？?]|对吧|吧[？?]$/u';

    /**
     * F4（HK4 N3）：第三人称揣摩客户、自己给自己派活的话（「他是想把…」「我直接删掉就行」），
     * 以及起草时的草稿行（「- 本月拒收批数?」「"本月终检不合格数量" 9」「"本月来料检验批数"(8)」）
     */
    private const MUSING = '/^(?:他|她)(?:是|应该是|大概是|可能是)?(?:想|要|希望|的意思)|^(?:客户|用户|对方)(?:是|应该是|大概是|可能是)(?:想|要)|我(?:直接|就|先|得|需要|要不要|来)|就行了?[。！]?$|就可以了[。！]?$/u';

    /**
     * F5（HK5 H2）：没开深度思考时那段简述用的窄一点的版本：第三人称揣摩、「我直接改就行」这类派活；
     * 「我先看看供应商」这种正常的开场白照放（简述本来就只放一两句）
     */
    private const BRIEF_MUSING = '/^(?:他|她)(?:是|应该是|大概是|可能是)?(?:想|要|希望|的意思)|^(?:客户|用户|对方)(?:是|应该是|大概是|可能是)(?:想|要)|我(?:就|打算|准备|可以)?直接|就行了?[。！]?$|就可以了[。！]?$'
        // 复测 F5 · G2：揣摩客户为什么又说一遍、自己给自己下结论（「用户又原样说了一遍，说明他要的就是这条规则，不必再问」「上一轮我解释过…」）
        .'|(?:用户|客户|他|她)又(?:原样|重新|再)?(?:说|提|讲|发)了?一遍|说明(?:他|她|用户|客户)(?:要的|想要的|就是|是想|就想)|(?:不必|不用|无需|没必要)再(?:问|确认)|^(?:上一?轮|上次|刚才)我(?:按|已经|解释|说过|跟他|跟用户)/u';

    private const DRAFT_LINE = '/^\s*(?:[-*•·]|\d+[.、)）])\s*\S.*[?？]\s*$|["“「『][^"“”「」『』]{1,30}["”」』]\s*[（(]?\d{1,3}[)）]?\s*$|[?？]\s*$/u';

    /** F5（HK5 H2）：内部用语，思考里换成白话（模型从提示词里学来的「蓝本」） */
    private const INTERNAL_WORDS = ['行业蓝本' => '行业常见做法', '专家蓝本' => '行业常见做法', '蓝本' => '行业常见做法'];

    private const SECRET = '/(?:sk-|bearer\s+)[a-z0-9._\-]{6,}|[a-z0-9_\-]{28,}|https?:\/\//i';

    /** 中文里常见、不算夹外文的单词；CRM、ERP 这类全大写缩写本来就放行 */
    private const COMMON_WORDS = ['excel', 'word', 'app', 'pdf', 'kimi', 'deepseek'];

    private string $buffer = '';

    /** 已经放出去过内容；放出去之后模型换过几行（0 / 1 / 2），下一句前面补上，不然几段会粘成一大坨 */
    private bool $said = false;

    private int $breaks = 0;

    private readonly string $system;

    private readonly string $task;

    private readonly string $own;

    /** @param  array<int, array{role?: string, content?: mixed}>  $messages  这次发给模型的消息，用来认出照抄 */
    public function __construct(
        private readonly TurnStream $turn,
        array $messages,
        private readonly ?string $scope = null,
        private readonly ?string $label = null,
    ) {
        $system = '';
        $task = '';
        $own = (string) $turn->session()->intent_text;

        foreach ($messages as $message) {
            $content = is_string($message['content'] ?? null) ? $message['content'] : '';
            if (($message['role'] ?? '') === 'system') {
                $system .= "\n".$content;

                continue;
            }
            // 用户原话（三引号里）和附件 / 调研内容（reference_data 里）是他自己的东西，思考里引用很正常
            $task .= "\n".preg_replace_callback('/"""(.*?)"""|<reference_data[^>]*>(.*?)<\/reference_data>/su', static function (array $m) use (&$own): string {
                $own .= "\n".($m[1] !== '' ? $m[1] : ($m[2] ?? ''));

                return "\n";
            }, $content);
        }

        $this->system = self::normalize($system);
        $this->task = self::normalize($task);
        $this->own = self::normalize($own);
    }

    public function push(string $text): void
    {
        if ($text === '') {
            return;
        }
        $this->buffer .= $text;

        while (preg_match('/^(.*?(?:[。！？；!?]+[”」』）]*|\.(?=\s|\p{Han})|\n+))/su', $this->buffer, $m) === 1) {
            $this->buffer = substr($this->buffer, strlen($m[1]));
            $this->judge($m[1]);
        }

        if (mb_strlen($this->buffer) >= self::MAX_SENTENCE) {
            $this->finish();
        }
    }

    /** 思考说完了：把没有句号的最后半句也判断掉。可以重复调用 */
    public function finish(): void
    {
        $rest = $this->buffer;
        $this->buffer = '';

        if (trim($rest) !== '') {
            $this->judge($rest);
        }
    }

    private function judge(string $sentence): void
    {
        $text = trim($sentence, "\n");
        if (trim($text) === '') {
            $this->breaks = min(2, $this->breaks + substr_count($sentence, "\n"));

            return;
        }
        if ($this->allowed($text)) {
            // 半截引号是前后句被丢掉后剩下的
            $odd = substr_count($text, '"') % 2 === 1;
            $this->turn->reasoningDelta(
                ($this->said ? str_repeat("\n", $this->breaks) : '').self::plainWords(str_replace($odd ? ['**', '`', '"'] : ['**', '`'], '', $text)),
                $this->scope,
                $this->label,
            );
            $this->said = true;
            $this->breaks = 0;
        }
        $this->breaks = min(2, $this->breaks + strlen($sentence) - strlen(rtrim($sentence, "\n")));
    }

    private function allowed(string $sentence): bool
    {
        if (preg_match_all('/\p{Han}/u', $sentence) <= preg_match_all('/[a-z]/i', $sentence)
            || preg_match(self::TECHNICAL, $sentence) === 1
            || preg_match(self::SECRET, $sentence) === 1) {
            return false;
        }
        if ($this->selfTalk($sentence) || $this->mixesForeignWords($sentence) || $this->quotesSystem($sentence)) {
            return false;
        }
        $plain = self::normalize($sentence);

        return ! $this->copies($plain, $this->system, self::SYSTEM_OVERLAP)
            && ! $this->copies($plain, $this->task, self::TASK_OVERLAP);
    }

    /**
     * F5（HK5 H2）：没开深度思考时，模型写在结果开头的那段简述（「判断意图」等）也按句过一遍：
     * 自言自语、第三人称揣摩、给自己派活、草稿行、技术内容、像密钥的一律不放。修改阶段和目录阶段同一套。
     */
    public static function briefAllowed(string $sentence): bool
    {
        $text = trim($sentence);

        if ($text === ''
            || preg_match_all('/\p{Han}/u', $text) <= preg_match_all('/[a-z]/i', $text)
            || preg_match(self::TECHNICAL, $text) === 1
            || preg_match(self::SECRET, $text) === 1) {
            return false;
        }

        return ! (preg_match_all('/\p{Han}/u', $text) < 5
            || preg_match('/[：:]\s*$/u', $text) === 1
            || preg_match('/→|->|⇒/u', $text) === 1
            || preg_match(self::SELF_TALK, $text) === 1
            || preg_match(self::BRIEF_MUSING, $text) === 1
            || preg_match(self::DRAFT_LINE, $text) === 1);
    }

    /** F5（HK5 H2）：没选过深度思考的老会话：不截短、不管句子长短，只滤第三人称揣摩、「我直接改就行」、草稿行和技术内容 */
    public static function notMusing(string $sentence): bool
    {
        $text = trim($sentence);

        return preg_match(self::BRIEF_MUSING, $text) !== 1
            && preg_match(self::DRAFT_LINE, $text) !== 1
            && preg_match(self::TECHNICAL, $text) !== 1
            && preg_match(self::SECRET, $text) !== 1;
    }

    /** F5（HK5 H2）：思考里的内部用语换成白话 */
    public static function plainWords(string $text): string
    {
        $text = strtr($text, self::INTERNAL_WORDS);
        // 复测 F6 · 轻微：思考是说给客户看的，「用户这次是要…用户明确说」改成对他说话；
        // 只换说的是这位客户本人的几种说法（「让用户填」「用户量」这类说系统使用者的不动）
        // F8（复测 F7）：「【判断意图】用户要把…」「用户想…」「用户已…」这类说客户本人的也换（句首 / 标签后才换）
        // 复测 F10（会话 65 #4637「不过用户明确说了口径」）：句中的也换，只要前面不是「让 / 给 / 的 / 每个 / 普通…」这类说系统使用者的
        $text = (string) preg_replace('/(^|[。！？；，,\n】：:]\s*|，|那就|现在|既然|(?<![让给供由叫请的个些位名多新老通端有每]))用户(?=这次|这句话|明确说|明确要|刚才|之前说|前面说|要把|要的是|要在|要给|要改|要加|要删|要做|要求|想要|想把|想在|希望|已经|已确认|没有|是想|的意思|说的|提到|问的|在问|说|让|选了|选的|觉得|的需求|的要求|的原话|原话|关心|只要|又要|还要|也要|并没有|不需要|需要)/u', '$1您', $text);
        // 字面的「\n」（模型把换行写成了两个字符）换成真换行
        return str_replace(['\\n\\n', '\\n'], ["\n\n", "\n"], $text);
    }

    private function selfTalk(string $sentence): bool
    {
        $text = trim($sentence);

        return preg_match_all('/\p{Han}/u', $text) < 5
            || preg_match('/[：:]\s*$/u', $text) === 1
            || preg_match('/→|->|⇒/u', $text) === 1
            || preg_match(self::SELF_TALK, $text) === 1
            || preg_match(self::MUSING, $text) === 1
            || preg_match(self::DRAFT_LINE, $text) === 1;
    }

    private function mixesForeignWords(string $sentence): bool
    {
        preg_match_all('/[a-z]{2,}/i', $sentence, $m);

        foreach ($m[0] as $word) {
            $lower = strtolower($word);
            if ($word !== strtoupper($word) && ! in_array($lower, self::COMMON_WORDS, true) && ! str_contains($this->own, $lower)) {
                return true;
            }
        }

        return false;
    }

    /** 引号里的话出自系统提示词、又不是用户自己说过的 */
    private function quotesSystem(string $sentence): bool
    {
        preg_match_all('/["“「『]([^"“”「」『』]{4,})["”」』]/u', $sentence, $m);

        foreach ($m[1] as $quoted) {
            $plain = self::normalize($quoted);
            if (mb_strlen($plain) >= 4 && str_contains($this->system, $plain) && ! str_contains($this->own, $plain)) {
                return true;
            }
        }

        return false;
    }

    /** 这句话里有没有连续 $length 个字原样出现在 $source 里（同时也是用户自己说过的就不算） */
    private function copies(string $plain, string $source, int $length): bool
    {
        if ($source === '') {
            return false;
        }
        $last = mb_strlen($plain) - $length;

        for ($i = 0; $i <= $last; $i++) {
            $piece = mb_substr($plain, $i, $length);
            if (str_contains($source, $piece) && ! str_contains($this->own, $piece)) {
                return true;
            }
        }

        return false;
    }

    private static function normalize(string $text): string
    {
        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $text) ?? '');
    }
}
