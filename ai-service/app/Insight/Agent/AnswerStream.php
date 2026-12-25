<?php

namespace App\Insight\Agent;

/**
 * 问数回答「逐字推送」时的外链 / 图片过滤（RT4-5 复测）：和 AnswerLinks 同一口径，只是按分片来。
 *
 * 做法：收到的文字先攒着，只把「已经确定不会再变」的那一段过滤后推出去：
 *   - 整行到齐的，按行交给 AnswerLinks::line（和最终回答同一段代码）；
 *   - 没到齐的半行，推到「可能还没写完的链接 / 图片 / 标签 / 行内代码 / 网址」开始之前，剩下的等后面的分片；
 *   - 行首可能是代码围栏（```）的半行先不推。
 * 每一段推出去的文字的起止都不在任何一个链接、图片、标签、行内代码或网址中间，所以分段过滤和整段过滤结果一样。
 */
final class AnswerStream
{
    private string $pending = '';

    private string $mode = AnswerLinks::TEXT;

    /** 当前这一行前面已经推出去了一部分（不再是行首） */
    private bool $midLine = false;

    /** 收到一段新文字，返回现在可以推给前端的文字（可能为空） */
    public function push(string $delta): string
    {
        $this->pending .= $delta;
        // 换行统一成 \n（和 AnswerLinks 一致）；末尾的 \r 可能是 \r\n 的一半，等下一片
        $half = str_ends_with($this->pending, "\r") ? "\r" : '';
        $this->pending = str_replace(["\r\n", "\r"], "\n", $half === '' ? $this->pending : substr($this->pending, 0, -1)).$half;
        $out = '';

        while (($nl = strpos($this->pending, "\n")) !== false) {
            $line = substr($this->pending, 0, $nl + 1);
            $this->pending = (string) substr($this->pending, $nl + 1);
            $out .= $this->line($line);
            $this->midLine = false;
        }

        if ($this->pending === '' || $this->mode !== AnswerLinks::TEXT) {
            return $out;
        }
        // 行首的半行可能是 ``` 围栏：等这一行到齐
        if (! $this->midLine && preg_match('/^(?:['.AnswerLinks::SPACE.']*$|['.AnswerLinks::SPACE.']*`)/u', $this->pending) !== 0) {
            return $out;
        }
        $cut = self::safeCut($this->pending);
        if ($cut > 0) {
            $out .= AnswerLinks::text(substr($this->pending, 0, $cut));
            $this->pending = (string) substr($this->pending, $cut);
            $this->midLine = true;
        }

        return $out;
    }

    /** 这一段说完了：把攒着的全部过滤后推出去 */
    public function flush(): string
    {
        $rest = str_replace("\r", "\n", $this->pending);
        $this->pending = '';
        $out = $rest === '' ? '' : $this->line($rest);
        $this->midLine = false;

        return $out;
    }

    /** 前端清掉了已显示的回答（answer_reset）：从头再来 */
    public function reset(): void
    {
        $this->pending = '';
        $this->mode = AnswerLinks::TEXT;
        $this->midLine = false;
    }

    private function line(string $line): string
    {
        return $this->midLine ? AnswerLinks::text($line) : AnswerLinks::line($line, $this->mode);
    }

    /** 半行里能放心推出去的长度（字节）：停在第一个「可能还没写完」的结构开头 */
    private static function safeCut(string $text): int
    {
        $cut = strlen($text);

        // 行内代码：反引号是单数，最后一个之后还没闭合
        if (substr_count($text, '`') % 2 === 1) {
            $cut = min($cut, (int) strrpos($text, '`'));
        }
        // 结尾的 \r、结尾的 ]：等下一个字
        if (preg_match('/[\]\r]$/', $text) === 1) {
            $cut = min($cut, strlen($text) - 1);
        }
        // 标签 / <网址>：最后一个 < 之后还没有 >
        $lt = strrpos($text, '<');
        if ($lt !== false && strpos($text, '>', $lt) === false) {
            $cut = min($cut, $lt);
        }
        // 链接 / 图片：从每个 [ 看，没写完的就停在它（图片停在前面的 !）
        $offset = 0;
        while (($open = strpos($text, '[', $offset)) !== false) {
            $offset = $open + 1;
            if (self::linkDone($text, $open)) {
                continue;
            }
            $start = $open > 0 && $text[$open - 1] === '!' ? $open - 1 : $open;
            $cut = min($cut, $start);
            break;
        }
        // 结尾一个 !：可能是图片的开头
        if (str_ends_with($text, '!')) {
            $cut = min($cut, strlen($text) - 1);
        }
        // 结尾一串像网址的字符（字母数字和 :/._-?=&%#~+ 等）：可能是网址还没写完
        if (preg_match('{[A-Za-z0-9:/._\-?=&%#~+@]+$}', $text, $m, PREG_OFFSET_CAPTURE)) {
            $cut = min($cut, (int) $m[0][1]);
        }

        // 不在一个汉字的中间切开（分片按字节到达时）
        for ($back = 0; $back < 4 && $cut > 0 && ! mb_check_encoding(substr($text, 0, $cut), 'UTF-8'); $back++) {
            $cut--;
        }

        return max(0, $cut);
    }

    /** 从 $open 处的 [ 开始的这一段已经能定下来了：要么不是链接，要么链接已经写完 */
    private static function linkDone(string $text, int $open): bool
    {
        $close = strpos($text, ']', $open);
        if ($close === false) {
            return false;
        }
        if ($close + 1 >= strlen($text)) {
            return false; // ] 后面还没来字，不知道是不是 (
        }
        if ($text[$close + 1] !== '(') {
            return true; // [1] 这种，不是链接
        }
        // 链接地址：括号配平（允许一层嵌套，和 AnswerLinks 一致）
        $depth = 0;
        for ($i = $close + 1, $n = strlen($text); $i < $n; $i++) {
            if ($text[$i] === '(') {
                $depth++;
            } elseif ($text[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return true;
                }
            }
        }

        return false;
    }
}
