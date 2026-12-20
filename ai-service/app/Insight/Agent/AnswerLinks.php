<?php

namespace App\Insight\Agent;

/**
 * 问数回答里模型自己写的链接和图片（RT4-5，口径同教程问答的 AnswerCheck）：
 *   - 图片 ![说明](地址)：去掉，只留说明文字——外站图片一律不加载（防止把数据拼进图片地址带出去）；
 *   - 链接 [文字](地址)、<http://…>：只留文字，地址不出现；
 *   - 裸露的 http(s) 地址：包成行内代码，只当文字显示，渲染器不会把它变成可点的链接；
 *   - HTML 标签（<img>、<a> 之类，必须是「< + 字母」开头）：去掉。「金额 < 100」这种比较不受影响。
 * ```jdy:…``` 结构化块和其它代码块原样保留：里面的数据来自工具结果，由 AnswerBlocks 回填，前端按数据渲染。
 */
final class AnswerLinks
{
    private const IMAGE = '~!\[([^\]\n]*)\]\((?:[^()\n]|\([^()\n]*\))*\)~u';

    private const LINK = '~\[([^\]\n]*)\]\((?:[^()\n]|\([^()\n]*\))*\)~u';

    private const AUTOLINK = '~<((?:https?|ftp|mailto):[^<>\s]+)>~iu';

    private const TAG = '~</?[A-Za-z][A-Za-z0-9-]*(?:\s[^<>\n]{0,300})?/?>~u';

    private const URL = '~(?<![`\w/])(?:https?|ftp)://[^\s<>`"\'）)\]]+~iu';

    public static function strip(string $answer): string
    {
        if ($answer === '' || ! preg_match('~[\[<]|://~u', $answer)) {
            return $answer;
        }
        // 按代码围栏切开，只处理围栏外的叙述
        $parts = preg_split('/(^```[^\n]*\R.*?^```[ \t]*$)/msu', $answer, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $answer;
        }
        foreach ($parts as $i => $part) {
            if (str_starts_with($part, '```')) {
                continue;
            }
            $parts[$i] = self::prose($part);
        }

        return implode('', $parts);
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
