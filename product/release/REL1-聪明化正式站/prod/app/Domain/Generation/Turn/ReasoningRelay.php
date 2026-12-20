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
                ($this->said ? str_repeat("\n", $this->breaks) : '').str_replace($odd ? ['**', '`', '"'] : ['**', '`'], '', $text),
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
        if ($this->mixesForeignWords($sentence) || $this->quotesSystem($sentence)) {
            return false;
        }
        $plain = self::normalize($sentence);

        return ! $this->copies($plain, $this->system, self::SYSTEM_OVERLAP)
            && ! $this->copies($plain, $this->task, self::TASK_OVERLAP);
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
