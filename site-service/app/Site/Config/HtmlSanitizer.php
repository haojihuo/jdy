<?php

namespace App\Site\Config;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * 富文本白名单（H7）：平台里没有现成的 HTML 过滤器，这里用 DOMDocument 重建一遍——只输出白名单里的标签和属性，
 * 文本一律重新转义，所以不管输入怎么构造（未闭合、嵌套注释、编码绕过），输出里都不会出现白名单以外的东西。
 *   标签：p br strong b em i u s h3 h4 ul ol li blockquote a span
 *   属性：只有 a 的 href（按 link 规则：http(s) / tel / mailto / page: / #锚点）、target（只认 _blank，自动补 rel）
 *   script style iframe object embed template noscript textarea select svg math 连内容一起删；其它不认识的标签去掉、保留文字。
 */
final class HtmlSanitizer
{
    private const ALLOWED = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'h3', 'h4', 'ul', 'ol', 'li', 'blockquote', 'a', 'span'];

    private const DROP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'template', 'noscript', 'textarea', 'select', 'svg', 'math', 'head', 'title', 'frameset', 'frame', 'applet', 'link', 'meta', 'base', 'form', 'input', 'button'];

    private const MAX_DEPTH = 20;

    /** @param  (callable(string): ?string)|null  $linkResolver  站内链接（page:xx）在渲染时换成相对地址；保存时传 null 原样留着 */
    public static function clean(string $html, ?callable $linkResolver = null): string
    {
        $html = Formats::stripControl($html, true);
        if (trim($html) === '') {
            return '';
        }
        if (! str_contains($html, '<') && ! str_contains($html, '&')) {
            return htmlspecialchars($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $doc = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        // 前缀强制按 UTF-8 解析；包一层 div 方便取出来
        $doc->loadHTML('<?xml encoding="UTF-8"?><!DOCTYPE html><html><body><div id="__root">'.$html.'</div></body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->getElementById('__root');
        if ($root === null) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return self::children($root, $linkResolver, 0);
    }

    private static function children(DOMNode $node, ?callable $resolver, int $depth): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= self::node($child, $resolver, $depth);
        }

        return $out;
    }

    private static function node(DOMNode $node, ?callable $resolver, int $depth): string
    {
        if ($node instanceof DOMText) {
            return htmlspecialchars((string) $node->nodeValue, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if (! $node instanceof DOMElement) {
            return '';   // 注释、处理指令、CDATA
        }
        $tag = strtolower($node->tagName);
        if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
            return '';
        }
        if ($depth >= self::MAX_DEPTH) {
            return htmlspecialchars($node->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $inner = self::children($node, $resolver, $depth + 1);
        if (! in_array($tag, self::ALLOWED, true)) {
            // div / font / h1 之类：去掉标签留内容；块级的补个换行感
            return in_array($tag, ['div', 'h1', 'h2', 'h5', 'h6', 'section', 'article', 'header', 'footer', 'tr'], true) && $inner !== '' ? '<p>'.$inner.'</p>' : $inner;
        }
        if ($tag === 'br') {
            return '<br>';
        }
        $attrs = '';
        if ($tag === 'a') {
            $href = trim((string) $node->getAttribute('href'));
            if ($href !== '' && Formats::link($href)) {
                $final = $resolver !== null ? $resolver($href) : $href;
                if ($final !== null && $final !== '') {
                    $attrs .= ' href="'.htmlspecialchars($final, ENT_QUOTES | ENT_HTML5, 'UTF-8').'"';
                }
                if (Formats::isExternal($href) || strtolower(trim((string) $node->getAttribute('target'))) === '_blank') {
                    $attrs .= ' target="_blank" rel="noopener noreferrer nofollow"';
                }
            }
        }

        return '<'.$tag.$attrs.'>'.$inner.'</'.$tag.'>';
    }
}
