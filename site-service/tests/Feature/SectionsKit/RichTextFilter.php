<?php

namespace Tests\Feature\SectionsKit;

/**
 * S2 自测用富文本白名单过滤（S1 正式实现可用 HTMLPurifier；有 HTMLPurifier 时这里也优先用它）。
 * 允许：p br strong b em i u s h2 h3 h4 ul ol li blockquote a[href] img[src alt] table thead tbody tr th td span
 * 链接只允许 http(s)/站内相对路径；图片只允许 http(s)/站内路径；去掉全部事件属性、style、class、id。
 */
class RichTextFilter
{
    private const TAGS = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'h2', 'h3', 'h4', 'ul', 'ol', 'li',
        'blockquote', 'a', 'img', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'span'];
    private const ATTRS = ['a' => ['href', 'title'], 'img' => ['src', 'alt', 'width', 'height'], 'td' => ['colspan', 'rowspan'], 'th' => ['colspan', 'rowspan']];

    public static function clean(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        if (class_exists(\HTMLPurifier::class)) {
            $cfg = \HTMLPurifier_Config::createDefault();
            $cfg->set('Cache.DefinitionImpl', null);
            $cfg->set('HTML.Allowed', 'p,br,strong,b,em,i,u,s,h2,h3,h4,ul,ol,li,blockquote,a[href|title],img[src|alt|width|height],table,thead,tbody,tr,th[colspan|rowspan],td[colspan|rowspan],span');
            $cfg->set('URI.AllowedSchemes', ['http' => true, 'https' => true]);
            return (new \HTMLPurifier($cfg))->purify($html);
        }
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="__root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        $root = $doc->getElementById('__root');
        if (!$root) {
            return htmlspecialchars($html, ENT_QUOTES);
        }
        self::walk($root);
        $out = '';
        foreach ($root->childNodes as $c) {
            $out .= $doc->saveHTML($c);
        }
        return $out;
    }

    private static function walk(\DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof \DOMComment) {
                $node->removeChild($child);
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->nodeName);
            if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'form', 'input', 'textarea', 'button', 'select', 'link', 'meta', 'base'], true)) {
                $node->removeChild($child);
                continue;
            }
            if (!in_array($tag, self::TAGS, true)) {
                self::walk($child);
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }
            $allowed = self::ATTRS[$tag] ?? [];
            foreach (iterator_to_array($child->attributes) as $attr) {
                $name = strtolower($attr->nodeName);
                if (!in_array($name, $allowed, true)) {
                    $child->removeAttribute($attr->nodeName);
                    continue;
                }
                if (in_array($name, ['href', 'src'], true) && !self::okUrl($attr->nodeValue)) {
                    $child->removeAttribute($attr->nodeName);
                }
                if (in_array($name, ['width', 'height', 'colspan', 'rowspan'], true) && !ctype_digit((string) $attr->nodeValue)) {
                    $child->removeAttribute($attr->nodeName);
                }
            }
            if ($tag === 'a' && $child->hasAttribute('href') && preg_match('#^https?://#i', $child->getAttribute('href'))) {
                $child->setAttribute('rel', 'noopener nofollow');
            }
            self::walk($child);
        }
    }

    private static function okUrl(string $u): bool
    {
        $u = trim($u);
        if (preg_match('/[\x00-\x1f\x7f]/', $u)) {
            return false;
        }
        return (bool) preg_match('#^(https?://|/(?!/)|\#)#i', $u);
    }
}
