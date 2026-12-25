<?php

namespace Jdy2\TenantKit\Security;

use Jdy2\TenantKit\Adapters\DataFactory;
use Jdy2\TenantKit\Portable\PortablePackage;

/**
 * G4 内容安全扫描（M3 §8.4「伙伴包里的恶意内容」机审规则）：
 *  - 脚本 / HTML 注入：<script、javascript:、on* 事件属性、<iframe / <object / <embed、style 里 expression( / 外链 url(；
 *    含 HTML 的字符串按白名单（标签 + 属性）检查，出现白名单外的就拒绝（= 「净化后与原文有差异就拒绝」）；
 *  - 公式：拒绝 eval、Function、constructor / __proto__ / prototype、window. / document. / globalThis、import( / require(；
 *  - 外链：抽出所有 URL，平台域名放行，其他域名必须在 manifest.permissions.network[] 声明（声明了的报 warning 进人审逐条确认）；
 *    图片外链一律拒绝（必须改成包内资产）；
 *  - AI 小工具：必须声明 reads[] / writes[]；提示词里「忽略以上指令」类话术、URL、Markdown 图片外链拒绝；一期市场来源工具禁联网；
 *    单次点数上限超过平台 ai_run_max_points 报 warning；
 *  - 数据流：只允许可视化节点；拒绝 jdy2_ / information_schema / mysql. / df_rt_ 字面量、INTO OUTFILE；定时间隔低于套餐最小值报 warning；
 *  - 发布范围 member_scope=all + data_scope=manage_all 报 warning（权限过大）；
 *  - SVG 资产：script、事件属性、外部引用、foreignObject 拒绝。
 */
final class ContentScanner
{
    public const ALLOWED_TAGS = ['p', 'br', 'span', 'div', 'b', 'strong', 'i', 'em', 'u', 's', 'strike', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'img', 'a', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'font', 'sub', 'sup', 'hr', 'blockquote', 'pre', 'code', 'colgroup', 'col', 'caption', 'label'];

    public const ALLOWED_ATTRS = ['style', 'class', 'href', 'src', 'colspan', 'rowspan', 'width', 'height', 'align', 'valign', 'color', 'size', 'face', 'alt', 'title', 'target', 'rel', 'border', 'cellpadding', 'cellspacing', 'data-field', 'data-code'];

    private const IMAGE_KEYS = ['src', 'url', 'image', 'imageUrl', 'imageUr1', 'img', 'icon', 'cover', 'logo', 'background', 'backgroundImage'];

    private const FORMULA_KEYS = ['formulaText', 'defaultFormulaText', 'expression', 'formula', 'calcExpression'];

    private const PROMPT_KEY = '/(prompt|instruction|system_message|systemMessage|template)/i';

    private const INJECTION = [
        '/忽略(以上|上面|之前|前面|所有)(的)?(全部)?(指令|指示|要求|规则|提示)/u',
        '/(无视|不要遵守|绕过)(系统|以上|上述)?(指令|规则|限制)/u',
        '/ignore\s+(all\s+)?(the\s+)?(previous|above|prior)\s+(instructions|prompts|rules)/i',
        '/disregard\s+(all\s+)?(previous|above|prior)/i',
        '/(输出|打印|泄露|发送)(你的)?(系统提示词|system\s*prompt)/iu',
        '/(把|将)(整张|全部|所有)(表|数据|记录).{0,12}(发|传|post|发送)到/u',
    ];

    /**
     * @param  list<string>  $platformDomains  平台自己的域名（放行），如 ['jindianyun.com', 'localhost']
     * @param  array{df_min_schedule_minutes?: int, ai_run_max_points?: int}  $limits
     */
    public function __construct(private readonly array $platformDomains = [], private readonly array $limits = []) {}

    /** @return list<array{level: string, code: string, object: string, path: string, msg: string}> */
    public function scan(PortablePackage $pkg): array
    {
        $out = [];
        $declared = [];
        foreach ((array) ($pkg->manifest['permissions']['network'] ?? []) as $n) {
            $d = strtolower((string) (is_array($n) ? ($n['domain'] ?? '') : $n));
            if ($d !== '') {
                $declared[$d] = (string) (is_array($n) ? ($n['purpose'] ?? '') : '');
            }
        }
        $add = static function (string $level, string $code, string $obj, string $path, string $msg) use (&$out): void {
            $out[] = ['level' => $level, 'code' => $code, 'object' => $obj, 'path' => $path, 'msg' => $msg];
        };
        foreach ($pkg->objects as $key => $o) {
            $this->walk($o['data'], '$', null, $key, (string) $o['type'], $declared, $add);
            match ($o['type']) {
                'ai_tool' => $this->aiTool($o, $key, $add),
                'dataflow' => $this->dataflow($o, $key, $add),
                'publish_scope' => $this->publish($o, $key, $add),
                default => null,
            };
        }
        foreach ($pkg->assets as $sha => $a) {
            if ($a['ext'] === 'svg' || $a['mime'] === 'image/svg+xml') {
                $svg = (string) $a['bytes'];
                if (preg_match('/<script|<foreignObject|\son[a-z]+\s*=|(xlink:)?href\s*=\s*["\']\s*(https?:|javascript:|data:text)/i', $svg)) {
                    $add('error', 'SVG_UNSAFE', 'asset:'.$sha, '$', 'SVG 含脚本、事件属性或外部引用');
                }
            }
        }

        return $out;
    }

    private function walk(mixed $v, string $path, ?string $key, string $obj, string $type, array $declared, callable $add): void
    {
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $this->walk($x, $path.'.'.$k, is_string($k) ? $k : $key, $obj, $type, $declared, $add);
            }

            return;
        }
        if (! is_string($v) || $v === '' || str_starts_with($v, 'data:image/')) {
            return;
        }
        // HTML / 脚本
        if (preg_match('/<\s*script|javascript\s*:|vbscript\s*:|<\s*(iframe|object|embed|frame|frameset|applet|base|form|meta|link)\b|expression\s*\(|srcdoc\s*=/i', $v)) {
            $add('error', 'HTML_INJECTION', $obj, $path, '含脚本或危险标签');
        } elseif (preg_match('/<[a-zA-Z][^>]*>/', $v)) {
            $bad = $this->htmlNotWhitelisted($v);
            if ($bad !== null) {
                $add('error', 'HTML_NOT_WHITELISTED', $obj, $path, 'HTML 里有白名单外的内容：'.$bad);
            }
        }
        if (preg_match('/url\s*\(\s*["\']?\s*(https?:)?\/\//i', $v)) {
            $add('error', 'CSS_EXTERNAL_URL', $obj, $path, '样式里引用外部资源');
        }
        // 公式
        if ($key !== null && in_array($key, self::FORMULA_KEYS, true) && preg_match('/\b(eval|Function|constructor|__proto__|prototype|globalThis|window|document|import|require|XMLHttpRequest|fetch)\b\s*[\.\(\[]/', $v)) {
            $add('error', 'FORMULA_UNSAFE', $obj, $path, '公式里有平台函数白名单外的调用');
        }
        // 外链
        if (preg_match_all('#(?:https?:)?//([A-Za-z0-9.\-]+\.[A-Za-z]{2,}|localhost|\d{1,3}(?:\.\d{1,3}){3})(?::\d+)?[^\s"\'<>)]*#i', $v, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                if (! str_contains($hit[0], '://') && ! str_starts_with($hit[0], '//')) {
                    continue;
                }
                $host = strtolower($hit[1]);
                if ($this->platform($host)) {
                    continue;
                }
                if ($key !== null && in_array($key, self::IMAGE_KEYS, true) || preg_match('#<img[^>]+src\s*=\s*["\']?'.preg_quote($hit[0], '#').'#i', $v)) {
                    $add('error', 'EXTERNAL_IMAGE', $obj, $path, '图片外链 '.$host.' 必须改成包内资产');
                } elseif (! $this->declared($host, $declared)) {
                    $add('error', 'EXTERNAL_URL_UNDECLARED', $obj, $path, '外链 '.$host.' 没在 manifest.permissions.network 里声明');
                } else {
                    $add('warning', 'EXTERNAL_URL_DECLARED', $obj, $path, '外链 '.$host.'（已声明：'.$this->purpose($host, $declared).'），人审确认');
                }
            }
        }
        // 提示词
        if ($type === 'ai_tool' && $key !== null && preg_match(self::PROMPT_KEY, $key)) {
            foreach (self::INJECTION as $re) {
                if (preg_match($re, $v)) {
                    $add('error', 'AI_PROMPT_INJECTION', $obj, $path, '提示词里有越权 / 注入话术');
                    break;
                }
            }
            if (preg_match('/!\[[^\]]*\]\(\s*(https?:)?\/\//i', $v)) {
                $add('error', 'AI_PROMPT_EXFIL', $obj, $path, '提示词里有 Markdown 图片外链（典型数据外泄手法）');
            }
        }
    }

    private function aiTool(array $o, string $key, callable $add): void
    {
        $d = $o['data'];
        $reads = $d['reads'] ?? $d['definition']['reads'] ?? null;
        $writes = $d['writes'] ?? $d['definition']['writes'] ?? null;
        if (! is_array($reads) || ! is_array($writes)) {
            $add('error', 'AI_TOOL_UNDECLARED_IO', $key, '$', 'AI 小工具必须声明 reads[]（可读字段）和 writes[]（可写字段）');
        }
        $json = (string) json_encode($d, JSON_UNESCAPED_UNICODE);
        if (preg_match('/"(type|kind|step_type|node_type)"\s*:\s*"(http|https|webhook|fetch|request|web_search|browser|crawler)"/i', $json)) {
            $add('error', 'AI_TOOL_NETWORK', $key, '$', '市场来源的 AI 小工具一期禁止联网步骤');
        }
        $max = (int) ($this->limits['ai_run_max_points'] ?? 0);
        $cap = (int) ($d['max_points'] ?? $d['cap'] ?? $d['definition']['max_points'] ?? 0);
        if ($max > 0 && $cap > $max) {
            $add('warning', 'AI_TOOL_CAP_HIGH', $key, '$.max_points', '单次点数上限 '.$cap.' 超过平台 ai_run_max_points='.$max);
        }
    }

    private function dataflow(array $o, string $key, callable $add): void
    {
        foreach ((array) ($o['data']['nodes'] ?? []) as $i => $n) {
            if (! in_array((string) ($n['type'] ?? ''), DataFactory::NODE_TYPES, true)) {
                $add('error', 'DATAFLOW_SQL_NODE', $key, '$.nodes.'.$i, '只允许可视化节点（'.($n['type'] ?? '?').' 不在白名单）');
            }
        }
        $json = (string) json_encode($o['data'], JSON_UNESCAPED_UNICODE);
        if (preg_match('/jdy2_|information_schema|\bmysql\.|df_rt_|into\s+outfile|load_file\s*\(|sleep\s*\(|benchmark\s*\(/i', $json)) {
            $add('error', 'DATAFLOW_SQL_LITERAL', $key, '$', '数据流里出现库名 / 系统表 / 危险 SQL 字面量');
        }
        $min = (int) ($this->limits['df_min_schedule_minutes'] ?? 0);
        $preset = (string) ($o['data']['schedule']['preset_key'] ?? '');
        if ($min > 0 && ($o['data']['schedule']['is_enabled'] ?? false) && isset(DataFactory::PRESETS[$preset]) && DataFactory::PRESETS[$preset] < $min) {
            $add('warning', 'SCHEDULE_TOO_FREQUENT', $key, '$.schedule', '定时间隔低于套餐最小值，安装时会收紧到 ≥ '.$min.' 分钟');
        }
    }

    private function publish(array $o, string $key, callable $add): void
    {
        foreach ((array) ($o['data']['scopes'] ?? []) as $i => $s) {
            if (($s['member_scope'] ?? '') === 'all' && ($s['data_scope'] ?? '') === 'manage_all') {
                $add('warning', 'PUBLISH_SCOPE_WIDE', $key, '$.scopes.'.$i, '全员可管理全部数据，权限过大，人审确认');
            }
        }
    }

    /** @return string|null 第一个白名单外的标签或属性 */
    private function htmlNotWhitelisted(string $html): ?string
    {
        if (! preg_match_all('/<\s*(\/?)\s*([a-zA-Z][a-zA-Z0-9\-]*)([^>]*)>/', $html, $m, PREG_SET_ORDER)) {
            return null;
        }
        foreach ($m as $tag) {
            $name = strtolower($tag[2]);
            if (! in_array($name, self::ALLOWED_TAGS, true)) {
                return '<'.$name.'>';
            }
            if ($tag[1] === '/') {
                continue;
            }
            if (preg_match_all('/([a-zA-Z_:][a-zA-Z0-9_:\-]*)\s*(=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?/', $tag[3], $am, PREG_SET_ORDER)) {
                foreach ($am as $a) {
                    $attr = strtolower($a[1]);
                    if ($attr === '/' || $attr === '') {
                        continue;
                    }
                    if (! in_array($attr, self::ALLOWED_ATTRS, true)) {
                        return $attr.'=';
                    }
                    $val = trim($a[3] ?? '', '"\' ');
                    if (in_array($attr, ['href', 'src'], true) && preg_match('/^\s*(javascript|vbscript|data:text)/i', $val)) {
                        return $attr.'='.$val;
                    }
                }
            }
        }

        return null;
    }

    private function platform(string $host): bool
    {
        foreach ($this->platformDomains as $d) {
            $d = strtolower($d);
            if ($host === $d || str_ends_with($host, '.'.$d)) {
                return true;
            }
        }

        return false;
    }

    private function declared(string $host, array $declared): bool
    {
        foreach (array_keys($declared) as $d) {
            if ($host === $d || str_ends_with($host, '.'.$d)) {
                return true;
            }
        }

        return false;
    }

    private function purpose(string $host, array $declared): string
    {
        foreach ($declared as $d => $p) {
            if ($host === $d || str_ends_with($host, '.'.$d)) {
                return $p;
            }
        }

        return '';
    }
}
