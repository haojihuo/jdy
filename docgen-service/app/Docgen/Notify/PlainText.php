<?php

namespace App\Docgen\Notify;

/**
 * 通知里的文字：只去掉真正的网页标签，普通的小于号、大于号原样留着（「库存<10」「裂缝<3mm」「a<b」）。
 * 网页和手机的消息页都按纯文本显示，留下来的「<」不会被当成网页执行。
 */
final class PlainText
{
    private const TAGS = 'a|abbr|address|article|aside|audio|b|base|big|blockquote|body|br|button|canvas|caption|center|cite|code|col|colgroup|dd|del|details|div|dl|dt|em|embed|fieldset|figcaption|figure|font|footer|form|frame|frameset|h[1-6]|head|header|hr|html|i|iframe|img|input|ins|kbd|label|legend|li|link|main|map|mark|math|meta|nav|noscript|object|ol|option|p|param|picture|pre|q|s|samp|script|section|select|small|source|span|strike|strong|style|sub|summary|sup|svg|table|tbody|td|template|textarea|tfoot|th|thead|title|tr|track|tt|u|ul|var|video|wbr';

    /** 标签里的属性：名字=值；没写值的只认这几个，免得把「a<b 而且 c>d」当成标签 */
    private const ATTR = '\s+(?:[A-Za-z_:@][\w:.\-]*\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'<>]+)|hidden|disabled|checked|selected|controls|autoplay|loop|muted|async|defer|readonly|required|allowfullscreen|nowrap|open)';

    public static function of(string $text): string
    {
        if (! str_contains($text, '<')) {
            return $text;
        }
        $tag = '(?:'.self::TAGS.')';
        for ($i = 0; $i < 5; $i++) {   // 去掉一层以后又拼出一个标签的，再去一遍
            $before = $text;
            $text = (string) preg_replace([
                '#<!--.*?-->#su',
                '#<(script|style)(?:'.self::ATTR.')*\s*/?>.*?(?:</\1\s*>|$)#isu',   // 里面是程序、样式，不是给人看的字
                '#</?'.$tag.'(?:'.self::ATTR.')*[\s/]*>#iu',
                '#</?'.$tag.'(?:'.self::ATTR.')+[\s/]*$#iu',                          // 到末尾都没写「>」的
                '#</?(?:script|style|iframe|img|svg|object|embed)\b[^<>]*(?:>|$)#iu', // 写法不规矩、但一看就是网页内容的
            ], '', $text);
            if ($text === $before) {
                break;
            }
        }

        return $text;
    }
}
