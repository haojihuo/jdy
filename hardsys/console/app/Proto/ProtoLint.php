<?php

namespace App\Proto;

/**
 * 原型源码静态红线（纯 PHP 正则，构建前跑；通不过就回喂模型修，不进 vite）。
 * 管的是「不能做的事」：发请求、写死颜色、外链资源、留 TODO、绕过壳；写得好不好交给 vue-tsc 与打分模型。
 */
final class ProtoLint
{
    /** @var array<string, array{0: string, 1: string}> rule => [pattern, message] */
    private const FORBIDDEN = [
        'no-axios' => ['/\baxios\b/', '禁止 axios：原型只能从 @/proto/data 取数'],
        'no-fetch' => ['/\bfetch\s*\(/', '禁止 fetch()：原型不发请求'],
        'no-xhr' => ['/\bXMLHttpRequest\b/', '禁止 XMLHttpRequest'],
        'no-api' => ['/\bapi\.(get|post|put|patch|delete|del)\s*[<(]/', '禁止调用 api.get/post…：原型没有后端'],
        'no-url' => ['#https?://(?!www\.w3\.org)[^\s\'"`)]+#', '禁止外链 URL（字体 / 图片 / CDN / 接口）'],
        'no-console' => ['/\bconsole\.(log|debug|info)\s*\(/', '不要留 console.log'],
        'no-todo' => ['/\b(TODO|FIXME|XXX)\b/', '不要留 TODO'],
        'no-eval' => ['/\b(eval|Function)\s*\(\s*[\'"`]/', '禁止 eval / new Function'],
        'no-dom-escape' => ['/\b(window\.(top|parent|opener)|postMessage|document\.cookie)\b/', '禁止直接操作父窗口 / cookie，壳已经处理'],
        // SFC 自己的 <script setup> 要放行，其它 script 标签（含 <script src>）一律不要
        'no-iframe' => ['/<(iframe|link|object|embed)\b|<script\b(?![^>]*\bsetup\b)/i', '禁止 iframe / script / link 标签'],
        'no-inline-img-url' => ['/<img[^>]+src\s*=\s*["\']https?:/i', '禁止外链图片'],
    ];

    /**
     * @param  list<string>  $files  相对路径（只检查 src/pages/**、src/components/**）
     * @return array{ok: bool, errors: list<array{file: string, line: int, rule: string, text: string}>}
     */
    public function check(string $webDir, array $files, ?string $pageFile = null): array
    {
        $errors = [];
        foreach (array_unique($files) as $rel) {
            if (! ProtoFiles::modelMayWrite($rel)) {
                continue;
            }
            $content = ProtoFiles::read($webDir, $rel);
            if ($content === null) {
                $errors[] = ['file' => $rel, 'line' => 0, 'rule' => 'missing', 'text' => '文件不存在'];

                continue;
            }
            array_push($errors, ...$this->checkContent($rel, $content, $rel === $pageFile));
        }

        return ['ok' => $errors === [], 'errors' => array_slice($errors, 0, 40)];
    }

    /** @return list<array{file: string, line: int, rule: string, text: string}> */
    public function checkContent(string $rel, string $content, bool $isPage = false): array
    {
        $errors = [];
        $isVue = str_ends_with($rel, '.vue');
        if ($isVue && ! preg_match('/<script\s+setup\s+lang=["\']ts["\']|<script\s+lang=["\']ts["\']\s+setup/', $content)) {
            $errors[] = ['file' => $rel, 'line' => 1, 'rule' => 'script-setup-ts', 'text' => '必须用 <script setup lang="ts">'];
        }
        if ($isPage && ! preg_match('/<HsPage\b/', $content)) {
            $errors[] = ['file' => $rel, 'line' => 1, 'rule' => 'hs-page', 'text' => '页面根必须是 <HsPage title=...>'];
        }
        if (substr_count($content, "\n") > 600) {
            $errors[] = ['file' => $rel, 'line' => 600, 'rule' => 'too-long', 'text' => '文件超过 600 行，拆成子组件'];
        }
        $stripped = $this->stripComments($content);
        foreach (self::FORBIDDEN as $rule => [$pattern, $message]) {
            // TODO 多半写在注释里，这条要看原文；其它规则看去掉注释后的
            $subject = $rule === 'no-todo' ? $content : $stripped;
            if (preg_match($pattern, $subject, $m, PREG_OFFSET_CAPTURE)) {
                $line = substr_count(substr($subject, 0, $m[0][1]), "\n") + 1;
                $errors[] = ['file' => $rel, 'line' => $line, 'rule' => $rule, 'text' => $message.'：'.mb_substr(trim($m[0][0]), 0, 80)];
            }
        }
        // 写死颜色：只看样式上下文（<style> 块、style 属性、color/background 等属性），避免 #default 插槽名之类误报
        $styleCtx = '';
        preg_match_all('#<style\b[^>]*>(.*?)</style>#s', $stripped, $blocks);
        $styleCtx .= implode("\n", $blocks[1]);
        preg_match_all('/:?style\s*=\s*(["\'])(.*?)\1/s', $stripped, $attrs);
        $styleCtx .= "\n".implode("\n", $attrs[2]);
        preg_match_all('/\b(color|background(?:-color)?|border(?:-color)?|fill|stroke|box-shadow)\s*:[^\n;]{0,60}/i', $stripped, $props);
        $styleCtx .= "\n".implode("\n", $props[0]);
        if (preg_match('/#[0-9a-fA-F]{3}(?:[0-9a-fA-F]{3})?\b/', $styleCtx, $m)) {
            $errors[] = ['file' => $rel, 'line' => 0, 'rule' => 'no-hex', 'text' => '禁止写死十六进制颜色，用 Element Plus CSS 变量（var(--el-color-primary) 等）：'.$m[0]];
        }
        if (preg_match('/\b(rgba?|hsla?)\s*\(/', $styleCtx, $m)) {
            $errors[] = ['file' => $rel, 'line' => 0, 'rule' => 'no-rgb', 'text' => '禁止写死 rgb/hsl 颜色：'.$m[0]];
        }

        return $errors;
    }

    /** 去掉注释（保留换行，行号不变），避免注释里的 URL / 颜色误报 */
    private function stripComments(string $s): string
    {
        $keep = fn (array $m): string => preg_replace('/[^\n]/', ' ', $m[0]) ?? '';
        $s = preg_replace_callback('#/\*.*?\*/#s', $keep, $s) ?? $s;
        $s = preg_replace_callback('#<!--.*?-->#s', $keep, $s) ?? $s;
        $s = preg_replace_callback('#(?<![:\'"`\w])//[^\n]*#', $keep, $s) ?? $s;

        return $s;
    }

    /** 把错误压成给模型看的文本 @param list<array{file: string, line: int, rule: string, text: string}> $errors */
    public static function describe(array $errors): string
    {
        return implode("\n", array_map(fn (array $e): string => "- {$e['file']}:{$e['line']} [{$e['rule']}] {$e['text']}", $errors));
    }
}
