<?php

namespace App\Site\Render;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;

/**
 * 模板安全检查（S1-接口 §4.1，按 S2 实际写法定的白名单）：
 *   - {!! !!} 只能输出白名单表达式：$h->rich(…) / $rich( / $nl2br( / $srcset(、骨架的 $css $head_extra $header $content $footer $body $head $foot、
 *     图标表 $__ic[$ic_name]、品牌覆盖 implode(";", $__ov)（主题骨架里，值已按 #RRGGBB / 字体枚举校验）
 *   - 不写 <script>（唯一例外：themes/_base/script.blade.php，发布时被抽成 _assets 外链）、on* 事件属性、javascript:、<iframe>/<object>/<embed>/<base>
 *   - @include 只能引 sections:: / themes:: / site-pages::；不 @inject、不 {{-- --}} 之外的 <?php
 *   - 不引外部资源（src/href 写死 http(s):// 或 //）
 */
final class TemplateLint
{
    private const RAW_ALLOWED = [
        '/^\$h->rich\(/', '/^\$rich\(/', '/^\$nl2br\(/', '/^\$srcset\(/',
        '/^\$(css|head_extra|header|content|footer|body|head|foot)( \?\? \'\')?$/',
        '/^\$__ic\[\$ic_name\]$/',
        '/^implode\(";", \$__ov\)$/',
        // Q2 服务商区块的桥接文件（KitBladeBridge::stub 生成，键已按同样的正则校验；模板本体由受限 Mustache 渲染器解释执行）
        "/^\\\\App\\\\SitePartnerKit\\\\Render\\\\KitBladeBridge::render\\('pk\\d{1,10}_[a-z][a-z0-9_]{1,19}_\\d{1,6}', '[a-z][a-z0-9_-]{0,31}', get_defined_vars\\(\\)\\)$/",
    ];

    /** @return list<string> */
    public static function run(SectionRegistry $sections, ThemeRegistry $themes): array
    {
        $files = [];
        foreach ($sections->all() as $def) {
            foreach (glob($def['dir'].'/{,*/}*.blade.php', GLOB_BRACE) ?: [] as $f) {
                $files[$f] = 'section';
            }
        }
        foreach ((array) config('site.section_paths', []) as $root) {
            foreach (glob(rtrim((string) $root, '/').'/_shared/*.blade.php') ?: [] as $f) {
                $files[$f] = 'section';
            }
        }
        foreach ((array) config('site.theme_paths', []) as $root) {
            foreach (glob(rtrim((string) $root, '/').'/*/*.blade.php') ?: [] as $f) {
                // _kit 和模板目录里的版式文件按区块的严格规则查；只有骨架 layout 能输出 $css / $content 这些变量
                $files[$f] = basename($f) === 'layout.blade.php' || str_contains($f, '/_base/') ? 'theme' : 'section';
            }
        }
        foreach (glob(resource_path('views/site-pages/*.blade.php')) ?: [] as $f) {
            $files[$f] = 'page';
        }
        $problems = [];
        foreach ($files as $f => $kind) {
            foreach (self::check((string) file_get_contents($f), $kind, str_ends_with($f, '/_base/script.blade.php')) as $p) {
                $problems[] = self::rel($f).': '.$p;
            }
        }

        return $problems;
    }

    /** @return list<string> */
    public static function check(string $src, string $kind, bool $scriptFile = false): array
    {
        $out = [];
        $code = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $src);
        if (preg_match_all('/\{!!\s*(.*?)\s*!!\}/s', $code, $m) > 0) {
            foreach ($m[1] as $expr) {
                $ok = false;
                foreach (self::RAW_ALLOWED as $re) {
                    if (preg_match($re, $expr) === 1) {
                        $ok = true;
                    }
                }
                if ($ok && $kind === 'section' && preg_match('/^\$(css|head_extra|header|content|footer|body|head|foot)\b/', $expr) === 1) {
                    $ok = false;   // 区块里不该出现骨架变量
                }
                if ($ok && str_starts_with($expr, 'implode') && $kind !== 'theme') {
                    $ok = false;
                }
                if (! $ok) {
                    $out[] = '{!! '.mb_substr($expr, 0, 60).' !!} 不在白名单';
                }
            }
        }
        if (! $scriptFile && preg_match('/<script\b/i', $code) === 1) {
            $out[] = '不能写 <script>';
        }
        if (preg_match('/<(iframe|object|embed|base|meta\s+http-equiv)\b/i', $code) === 1) {
            $out[] = '不能写 iframe / object / embed / base / meta http-equiv';
        }
        if (preg_match('/\son[a-z]{3,20}\s*=/i', (string) preg_replace('/<script\b.*?<\/script>/is', '', $code)) === 1) {
            $out[] = '不能写 on* 事件属性';
        }
        if (stripos($code, 'javascript:') !== false) {
            $out[] = '不能写 javascript:';
        }
        if (preg_match('/<\?php|@inject|@eval|\beval\(|\bfile_get_contents\(|\bshell_exec\(|\bexec\(|\bsystem\(|\bDB::|\bapp\(|\bconfig\(|\benv\(/i', $code) === 1) {
            $out[] = '不能写 PHP 标签 / 读文件 / 调容器、数据库、配置';
        }
        if (preg_match_all('/@(include|extends|component|each)\w*\(\s*[\'"]([^\'"]+)[\'"]/', $code, $inc) > 0) {
            foreach ($inc[2] as $view) {
                // 'sections::' . $type … 这种拼出来的名字：前缀对就行（命名空间之外的视图拼不出来）
                if (preg_match('/^(sections|themes|site-pages)::[A-Za-z0-9_.\-]*$/', $view) !== 1) {
                    $out[] = '@include 只能引 sections:: / themes:: / site-pages::（'.$view.'）';
                }
            }
        }
        // 外部资源：src 一律不许；href 只许备案查询这类纯跳转链接（<a>，不加载任何东西）
        $codeNoBeian = (string) preg_replace('~<a\s[^>]*href\s*=\s*["\']https://beian\.(miit|mps)\.gov\.cn/(?:[^"\'\s<>{]|\{\{[^}]*\}\})*["\']~i', '<a', $code);
        if (preg_match('/\b(src|href)\s*=\s*["\'](https?:)?\/\//i', $codeNoBeian) === 1) {
            $out[] = '不能写死外部资源地址';
        }

        return array_values(array_unique($out));
    }

    private static function rel(string $f): string
    {
        $base = rtrim(base_path(), '/').'/';

        return str_starts_with($f, $base) ? substr($f, strlen($base)) : $f;
    }
}
