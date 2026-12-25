<?php

namespace App\Insight\Agent;

/**
 * 问数回答里模型自己写的链接和图片（RT4-5，口径同教程问答的 AnswerCheck）：
 *   - 图片 ![说明](地址)：去掉，只留说明文字——外站图片一律不加载（防止把数据拼进图片地址带出去）；
 *   - 链接 [文字](地址)、<http://…>：只留文字，地址不出现；
 *   - 裸露的 http(s) 地址：包成行内代码，只当文字显示，渲染器不会把它变成可点的链接；
 *   - 能带地址的 HTML 标签（<img src=…>、<a href=…> 之类）：去掉。「金额 < 100」「a<b 且 c>d」这种比较、<br> 不受影响。
 * ```jdy:…``` 结构化块原样保留：里面的数据来自工具结果，由 AnswerBlocks 回填，前端按数据渲染（当文字显示，不解析链接）。
 * 其它代码块、行内代码的内容照留，只把「](http」拆开：前端先换行内代码再认链接，`[点我](http://…)` 放进反引号里照样会变成可点的链接。
 * 块的开头、结尾的认法跟前端 utils/markdown.ts 对齐：开头只会比前端认得少，结尾只会比前端认得多，对不上时一律按正文过滤。
 */
final class AnswerLinks
{
    private const IMAGE = '~!\[([^\]\n]*)\]\((?:[^()\n]|\([^()\n]*\))*\)~u';

    /** 括号里得像个地址才算链接：「[未处理](3 条)」「a[1](2)」是正常文字，不动 */
    private const LINK = '~\[([^\]\n]*)\]\(\s*<?(?:(?:https?|ftp|mailto|javascript|vbscript|data|file|tel):|/|www\.)(?:[^()\n]|\([^()\n]*\))*\)~iu';

    private const AUTOLINK = '~<((?:https?|ftp|mailto):[^<>\s]+)>~iu';

    /** 只去能带地址的标签，而且要有「属性=」：「a<b 且 c>d」这种比较、表格里的 <br> 不动（别的标签前端一律当文字显示） */
    private const TAG_NAMES = '(?:a|area|audio|base|button|embed|form|frame|iframe|image|img|input|link|meta|object|picture|script|source|style|svg|track|video)';

    private const TAG = '~<'.self::TAG_NAMES.'[\s/][^<>\n]*=[^<>\n]*>|</'.self::TAG_NAMES.'\s*>~iu';

    private const URL = '~(?<![`\w/])(?:https?|ftp)://[^\s<>`"\'）)\]]+~iu';

    /** 正文 / 结构化块里 / 普通代码块里 */
    public const TEXT = 'text';

    public const BLOCK = 'block';

    public const CODE = 'code';

    /** 前端 trim() 会去掉的空白（比 PHP 的 trim 多全角空格、不换行空格等） */
    public const SPACE = '\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    public static function strip(string $answer): string
    {
        if ($answer === '' || ! preg_match('~[\[<]|://~', $answer)) {
            return $answer;
        }
        $mode = self::TEXT;
        $out = '';
        foreach (preg_split('/(?<=\n)/', str_replace(["\r\n", "\r"], "\n", $answer)) ?: [] as $line) {
            $out .= self::line($line, $mode);
        }

        return $out;
    }

    /** 过滤完整的一行（带不带行尾换行都行），$mode 是这一行开始时在哪种块里，处理完更新 */
    public static function line(string $line, string &$mode): string
    {
        if ($mode === self::BLOCK) {
            if (self::trimmed($line) === '```') {
                $mode = self::TEXT;
            }

            return $line;
        }
        if ($mode === self::TEXT && preg_match('/^[ \t]*```jdy:(kpi|table|chart)[ \t]*$/D', rtrim($line, "\n")) === 1) {
            $mode = self::BLOCK;

            return $line;
        }
        if (str_starts_with(self::trimmed($line), '```')) {
            $mode = $mode === self::CODE ? self::TEXT : self::CODE;

            return self::unlink($line);
        }

        return $mode === self::CODE ? self::unlink($line) : self::text($line);
    }

    /** 过滤一段正文（不看它是不是代码块的开头） */
    public static function text(string $text): string
    {
        return self::unlink(self::prose($text));
    }

    /** 不管在哪里，都不留下前端会认成链接的写法 */
    private static function unlink(string $text): string
    {
        return (string) preg_replace('~\]\((?=(?:https?|ftp)://)~i', '] (', $text);
    }

    private static function trimmed(string $line): string
    {
        // 不是合法 UTF-8 时 /u 会失败，退回按字节去空白
        return preg_replace('/^['.self::SPACE.']+|['.self::SPACE.']+$/u', '', $line) ?? trim($line);
    }

    private static function prose(string $text): string
    {
        // 行内代码先拿出来，不动里面的内容
        $codes = [];
        $text = (string) preg_replace_callback('/`[^`\n]+`/u', static function (array $m) use (&$codes): string {
            $codes[] = $m[0];

            return "\u{E000}".(count($codes) - 1)."\u{E001}";
        }, $text);

        $text = (string) preg_replace(self::IMAGE, '$1', $text);
        $text = (string) preg_replace(self::LINK, '$1', $text);
        $text = (string) preg_replace(self::AUTOLINK, '`$1`', $text);
        $text = (string) preg_replace(self::TAG, '', $text);
        $text = (string) preg_replace_callback(self::URL, static fn (array $m): string => '`'.$m[0].'`', $text);

        return (string) preg_replace_callback("/\u{E000}(\\d+)\u{E001}/u", static fn (array $m): string => $codes[(int) $m[1]] ?? '', $text);
    }
}
