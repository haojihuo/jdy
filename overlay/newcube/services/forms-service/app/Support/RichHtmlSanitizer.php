<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * 富文本保存前的白名单清理（安全整改 S05-03）。
 *
 * 同一份文件放在 forms-service、company-service、partner-service、market-service 四处，内容必须一字不差，改一份就整份复制过去；
 * 规则和前端 overlay/vueweb/src/utils/jdy2-rich-html.ts、mobile-h5/utils/core/rich-html.js 一致，改一处要三处一起改。
 *
 * 两步：
 *   1. 严格核对：整段逐个标签核对，标签、属性、地址、样式全在白名单内、写法也规整 → 原样返回，一个字都不变。
 *      这一步只「放行」，不做任何删改；拿不准就转第 2 步。编辑器自己产出的内容都走这里。
 *   2. 重建：交给 DOM 解析，再按白名单重新写出来。文字和属性值一律重新转义，所以不管原文怎么构造
 *      （没闭合、嵌套、编码、注释），输出里都不会有白名单以外的东西。
 *
 * 属性值里的双引号要处理掉：网页编辑器取内容时把 src / alt / poster / 链接原样拼进 HTML（不转义），
 * 值里带引号的「安全」属性会在那一步变成真的事件属性。
 */
final class RichHtmlSanitizer
{
    private const TAGS = 'p br hr span div h1 h2 h3 h4 h5 h6 strong b em i u s del ins strike sub sup small big mark font center tt kbd samp var abbr cite q '
        .'address time wbr blockquote pre code ul ol li dl dt dd table caption colgroup col thead tbody tfoot tr td th a img figure figcaption '
        .'video audio source iframe input section article header footer main aside nav details summary ruby rt rp bdi bdo';

    /** 这些标签连里面的内容一起去掉；其余不认识的标签只去掉标签、留下文字 */
    private const DROP = 'script style template noscript textarea select svg math head title object embed applet frame frameset link meta base xmp noembed noframes plaintext iframe input video audio source';

    private const VOID = 'br hr wbr img col source input';

    private const GLOBAL_ATTRS = 'style title align dir lang width height class data-w-e-type data-w-e-is-void data-w-e-is-inline';

    private const TAG_ATTRS = [
        'a' => 'href target rel',
        'img' => 'src alt data-href border hspace vspace loading referrerpolicy',
        'table' => 'border cellpadding cellspacing bgcolor bordercolor frame rules summary',
        'thead' => 'valign bgcolor', 'tbody' => 'valign bgcolor', 'tfoot' => 'valign bgcolor', 'tr' => 'valign bgcolor',
        'td' => 'colspan rowspan valign nowrap bgcolor scope headers', 'th' => 'colspan rowspan valign nowrap bgcolor scope headers',
        'col' => 'span valign', 'colgroup' => 'span valign',
        'ol' => 'start type reversed', 'ul' => 'type', 'li' => 'value type',
        'font' => 'color size face', 'hr' => 'size color noshade',
        'video' => 'src poster controls loop muted autoplay preload playsinline webkit-playsinline controlslist',
        'audio' => 'src controls loop muted autoplay preload', 'source' => 'src type media',
        'iframe' => 'src scrolling border frameborder framespacing allowfullscreen marginwidth marginheight',
        'input' => 'type checked disabled', 'details' => 'open', 'time' => 'datetime',
    ];

    private const CSS_PROPS = 'color opacity visibility display float clear direction unicode-bidi writing-mode vertical-align '
        .'background background-color background-image background-size background-position background-repeat background-clip background-origin '
        .'font font-size font-family font-weight font-style font-variant font-stretch line-height letter-spacing word-spacing word-break word-wrap '
        .'overflow-wrap line-break white-space hyphens tab-size quotes '
        .'text-align text-align-last text-decoration text-decoration-line text-decoration-color text-decoration-style text-decoration-thickness '
        .'text-indent text-transform text-overflow text-shadow text-underline-offset text-emphasis text-justify text-wrap '
        .'width height min-width min-height max-width max-height aspect-ratio object-fit object-position box-sizing box-shadow '
        .'overflow overflow-x overflow-y margin margin-top margin-right margin-bottom margin-left margin-block margin-inline '
        .'margin-block-start margin-block-end margin-inline-start margin-inline-end '
        .'padding padding-top padding-right padding-bottom padding-left padding-block padding-inline padding-inline-start padding-inline-end '
        .'outline outline-width outline-style outline-color outline-offset '
        .'list-style list-style-type list-style-position table-layout caption-side empty-cells '
        .'flex flex-direction flex-wrap flex-flow flex-grow flex-shrink flex-basis order justify-content align-items align-self align-content gap row-gap column-gap '
        .'columns column-count column-width page-break-before page-break-after page-break-inside break-before break-after break-inside orphans widows '
        .'-webkit-text-size-adjust -webkit-text-stroke -webkit-text-stroke-width -webkit-tap-highlight-color font-variant-ligatures font-variant-caps '
        .'font-variant-numeric font-variant-east-asian font-variant-alternates font-variant-position font-feature-settings font-kerning font-optical-sizing '
        .'font-size-adjust font-variation-settings text-decoration-skip-ink text-rendering';

    private const QUOTED_CSS = 'font font-family background background-image quotes font-feature-settings font-variation-settings';

    /** 允许嵌入的视频播放器域名（完全相等才算） */
    private const IFRAME_HOSTS = 'player.bilibili.com www.bilibili.com v.qq.com player.youku.com open.iqiyi.com www.ixigua.com open.douyin.com player.vimeo.com www.youtube.com www.youtube-nocookie.com';

    /**
     * 解码之后仍然长得像「引号 / 冒号 / 换行」实体的文字（原文写了两层编码，如 &amp;colon;）：
     * 编辑器把值原样拼回 HTML 后会再被解一层，变成真的冒号或引号
     */
    private const ENTITY_AGAIN = '/&(?=#x?[0-9a-f]|(?:colon|tab|newline);|quot(?![a-z0-9=]))/i';

    private const MAX_DEPTH = 200;

    /** @var array<string, array<string, true>> */
    private static array $sets = [];

    /** @param list<string>|null $onlyTags 只想放更少的标签时传（必须是总白名单的子集） */
    public static function clean(string $html, ?array $onlyTags = null): string
    {
        if (! str_contains($html, '<')) {
            return $html;
        }
        $tags = $onlyTags === null ? self::set(self::TAGS) : array_intersect_key(array_fill_keys($onlyTags, true), self::set(self::TAGS));
        if (mb_check_encoding($html, 'UTF-8') && self::isClean($html, $tags)) {
            return $html;
        }

        return self::rebuild(mb_scrub($html, 'UTF-8'), $tags);
    }

    // ---------------------------------------------------------------- 第 1 步：严格核对 ----------------------------------------------------------------

    /** @param array<string, true> $tags */
    private static function isClean(string $html, array $tags): bool
    {
        $at = 0;
        $len = strlen($html);
        while (($at = strpos($html, '<', $at)) !== false) {
            $next = $at + 1 < $len ? $html[$at + 1] : ' ';
            if (! ctype_alpha($next) && ! in_array($next, ['/', '!', '?'], true)) {
                $at++; // 「a < b」：浏览器也把它当文字

                continue;
            }
            if (preg_match('~\G</([a-z][a-z0-9]*)>~i', $html, $m, 0, $at) === 1) {
                if (! isset($tags[strtolower($m[1])])) {
                    return false;
                }
                $at += strlen($m[0]);

                continue;
            }
            if (preg_match('~\G<([a-z][a-z0-9]*)(?=[ \n/>])~i', $html, $m, 0, $at) !== 1 || ! isset($tags[$tag = strtolower($m[1])])) {
                return false;
            }
            $at += strlen($m[0]);
            $attrs = [];
            while (preg_match('~\G[ \n]+([a-z][a-z0-9-]*)(?:="([^"]*+)")?(?=[ \n/>])~i', $html, $m, 0, $at) === 1) {
                $name = strtolower($m[1]);
                $value = self::decodeStrict($m[2] ?? '');
                if ($value === null || isset($attrs[$name]) || self::attr($tag, $name, $value) !== $value) {
                    return false;
                }
                $attrs[$name] = $value;
                $at += strlen($m[0]);
            }
            if (preg_match('~\G[ \n]*/?>~', $html, $m, 0, $at) !== 1 || ! self::elementOk($tag, $attrs)) {
                return false;
            }
            $at += strlen($m[0]);
        }

        return true;
    }

    /** 属性值解码；有写法不规整、浏览器和这里可能解得不一样的实体时返回 null（转去重建） */
    private static function decodeStrict(string $raw): ?string
    {
        if (preg_match('/[<>\x00-\x08\x0B-\x1F\x7F]/', $raw) === 1) {
            return null;
        }
        if (! str_contains($raw, '&')) {
            return $raw;
        }
        $rest = preg_replace('/&[a-z][a-z0-9]*;/i', '', $raw);
        if ($rest === null || str_contains($rest, '&#') || preg_match('/&(?:quot|amp|lt|gt)/i', $rest) === 1) {
            return null;
        }

        return html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    // ---------------------------------------------------------------- 第 2 步：重建 ----------------------------------------------------------------

    /** @param array<string, true> $tags */
    private static function rebuild(string $html, array $tags): string
    {
        $html = (string) preg_replace('/[\x00-\x08\x0B\x0E-\x1F]/', '', $html);
        // 「a < b」这种不是标签的尖括号先转义，免得被解析器吃掉后面的文字
        $html = (string) preg_replace('~<(?![a-z/!?])~i', '&lt;', $html);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (! $ok || $doc->documentElement === null) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        }

        return self::children($doc->documentElement, $tags, 0);
    }

    /** @param array<string, true> $tags */
    private static function children(DOMNode $node, array $tags, int $depth): string
    {
        $out = '';
        for ($child = $node->firstChild; $child !== null; $child = $child->nextSibling) {
            if ($child instanceof DOMText) {
                // CDATA 和 script 里的内容也是 DOMText 的子类 / 同类，一律按文字转义
                $out .= str_replace("\u{A0}", '&nbsp;', htmlspecialchars($child->data, ENT_NOQUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'));
            } elseif ($child instanceof DOMElement) {
                $out .= self::element($child, $tags, $depth);
            }
        }

        return $out;
    }

    /** @param array<string, true> $tags */
    private static function element(DOMElement $el, array $tags, int $depth): string
    {
        $tag = strtolower($el->nodeName);
        if ($depth > self::MAX_DEPTH) {
            return htmlspecialchars($el->textContent, ENT_NOQUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        }
        if (! isset($tags[$tag])) {
            return isset(self::set(self::DROP)[$tag]) ? '' : self::children($el, $tags, $depth + 1);
        }
        $attrs = [];
        $html = '<'.$tag;
        foreach ($el->attributes ?? [] as $a) {
            $name = strtolower($a->nodeName);
            $value = self::attr($tag, $name, (string) $a->nodeValue);
            if ($value === null || isset($attrs[$name])) {
                continue;
            }
            $attrs[$name] = $value;
            $html .= ' '.$name.'="'.htmlspecialchars($value, ENT_COMPAT | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8').'"';
        }
        if (! self::elementOk($tag, $attrs)) {
            // 地址不能用的链接只去掉标签、留下文字：光去掉地址的话，编辑器里一点就刷新页面、丢掉没保存的内容
            return $tag === 'a' ? self::children($el, $tags, $depth + 1) : '';
        }
        $inner = self::children($el, $tags, $depth + 1);

        return isset(self::set(self::VOID)[$tag]) ? $html.'>'.$inner : $html.'>'.$inner.'</'.$tag.'>';
    }

    // ---------------------------------------------------------------- 规则 ----------------------------------------------------------------

    /** @param array<string, string> $attrs */
    private static function elementOk(string $tag, array $attrs): bool
    {
        return match ($tag) {
            'iframe' => isset($attrs['src']),
            'a' => self::bare($attrs['href'] ?? '') !== '',
            'input' => strtolower($attrs['type'] ?? '') === 'checkbox',
            default => true,
        };
    }

    /** 返回处理后的属性值（已解码的文字）；null = 去掉这个属性 */
    private static function attr(string $tag, string $name, string $value): ?string
    {
        if (! isset(self::set(self::GLOBAL_ATTRS)[$name]) && ! isset(self::set(self::TAG_ATTRS[$tag] ?? '')[$name])) {
            return null;
        }
        switch ($name) {
            case 'style':
                $style = self::style($value);

                return $style === '' && trim($value) !== '' ? null : $style;
            case 'class':
                $all = preg_split('/\s+/', $value) ?: [];
                $kept = array_values(array_filter($all, fn (string $c): bool => preg_match('/^(?:language|lang|w-e|hljs|token)(?:-[\w+#-]+)?$/', $c) === 1));
                if ($kept === []) {
                    return trim($value) === '' ? $value : null;
                }

                return count($kept) === count($all) ? $value : implode(' ', $kept);
            case 'href':
                return self::urlOk($value, 'link') ? self::encodeUrl($value) : null;
            case 'src':
                if ($tag === 'iframe') {
                    return self::iframeOk($value) ? $value : null;
                }

                return self::urlOk($value, $tag === 'img' ? 'image' : 'media') ? self::encodeUrl($value) : null;
            case 'poster':
                return self::urlOk($value, 'image') ? self::encodeUrl($value) : null;
            case 'data-href':
                // 编辑器读它时会先 decodeURIComponent 一遍，所以按解码后的值判断；解不开的会让编辑器报错，也不要
                if (preg_match('/%(?![0-9a-f]{2})/i', $value) === 1) {
                    return null;
                }
                $decoded = rawurldecode($value);

                return ! mb_check_encoding($decoded, 'UTF-8') || preg_match('/["<>]/', $decoded) === 1 || preg_match(self::ENTITY_AGAIN, $decoded) === 1
                    || ! self::urlOk($decoded, 'link') || ! self::urlOk($value, 'link') ? null : $value;
            case 'alt':
                return (string) preg_replace(self::ENTITY_AGAIN, '', str_replace('"', "'", $value));
            case 'title':
                return $value;
            case 'target':
                return $value === '' || preg_match('/^_(?:blank|self|parent|top)$/Di', $value) === 1 ? $value : null;
            case 'width':
            case 'height':
                return $value === '' || preg_match('/^(?:auto|\d{1,5}(?:\.\d{1,4})?(?:px|%|em|rem|vw|vh|pt|cm|mm|in)?)$/Di', trim($value)) === 1 ? $value : null;
            default:
                return preg_match('/["<>]/', $value) === 1 || preg_match(self::ENTITY_AGAIN, $value) === 1 ? null : $value;
        }
    }

    /** 去掉浏览器认地址前会忽略的空白和不可见字符 */
    private static function bare(string $url): string
    {
        return (string) preg_replace('/[\x{0000}-\x{0020}\x{007F}-\x{00A0}\x{200B}-\x{200F}\x{2028}\x{2029}\x{FEFF}]/u', '', $url);
    }

    private static function scheme(string $url): ?string
    {
        return preg_match('/^([a-z][a-z0-9+.\-]*):/i', self::bare($url), $m) === 1 ? strtolower($m[1]) : null;
    }

    private static function urlOk(string $url, string $kind): bool
    {
        $scheme = self::scheme($url);
        if ($scheme === null || $scheme === 'http' || $scheme === 'https') {
            return true;
        }
        if ($kind === 'link') {
            return $scheme === 'mailto' || $scheme === 'tel';
        }
        if ($scheme === 'blob') {
            return true;
        }

        return $scheme === 'data' && preg_match($kind === 'image' ? '~^\s*data:image/~i' : '~^\s*data:(?:video|audio)/~i', $url) === 1;
    }

    private static function encodeUrl(string $url): string
    {
        return (string) preg_replace(self::ENTITY_AGAIN, '%26', strtr($url, ['"' => '%22', '<' => '%3C', '>' => '%3E', '`' => '%60']));
    }

    private static function iframeOk(string $url): bool
    {
        if (preg_match('/[\x00-\x20\\\\"<>]/', $url) === 1 || preg_match('~^(?:https?:)?//([a-z0-9.\-]+)(?:[/?#]|$)~i', $url, $m) !== 1) {
            return false;
        }

        return isset(self::set(self::IFRAME_HOSTS)[strtolower($m[1])]);
    }

    private static function style(string $css): string
    {
        $decls = array_values(array_filter(self::declarations($css), fn (string $d): bool => trim($d) !== ''));
        $kept = array_values(array_filter($decls, self::declarationOk(...)));

        return count($kept) === count($decls) ? $css : implode(' ', array_map(fn (string $d): string => trim($d).';', $kept));
    }

    /** 按分号拆声明；引号、括号里的分号不算 @return list<string> */
    private static function declarations(string $css): array
    {
        $out = [];
        $quote = '';
        $depth = 0;
        $from = 0;
        for ($i = 0, $n = strlen($css); $i < $n; $i++) {
            $c = $css[$i];
            if ($quote !== '') {
                $quote = $c === $quote ? '' : $quote;
            } elseif ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($c === ';' && $depth === 0) {
                $out[] = substr($css, $from, $i - $from);
                $from = $i + 1;
            }
        }
        // 引号或括号没配对：后半段归属说不清，不要
        $out[] = $quote === '' && $depth === 0 ? substr($css, $from) : '\\';

        return $out;
    }

    private static function declarationOk(string $decl): bool
    {
        $at = strpos($decl, ':');
        if ($at === false) {
            return false;
        }
        $prop = strtolower(trim(substr($decl, 0, $at)));
        $value = trim(substr($decl, $at + 1));
        if ($prop === 'position') {
            return preg_match('/^(?:static|relative)$/Di', $value) === 1;
        }
        if (! isset(self::set(self::CSS_PROPS)[$prop]) && preg_match('/^(?:border(?:-[a-z]+)*|mso-[a-z-]+)$/D', $prop) !== 1) {
            return false;
        }
        if (preg_match('~[\\\\<>{}@`\x00-\x08\x0E-\x1F]|/\*|expression|javascript:|vbscript:~i', $value) === 1) {
            return false;
        }
        if (str_contains($value, '"') && ! isset(self::set(self::QUOTED_CSS)[$prop])) {
            return false;
        }
        $rest = (string) preg_replace_callback('/url\(\s*(?:"([^"]*+)"|\'([^\']*+)\'|([^"\'()\s]*+))\s*\)/i',
            fn (array $m): string => self::urlOk($m[3] ?? $m[2] ?? $m[1] ?? '', 'image') ? '' : $m[0], $value);

        return preg_match('/url\s*\(|image-set|&/i', $rest) !== 1;
    }

    /** @return array<string, true> */
    private static function set(string $words): array
    {
        return self::$sets[$words] ??= $words === '' ? [] : array_fill_keys(explode(' ', $words), true);
    }
}
