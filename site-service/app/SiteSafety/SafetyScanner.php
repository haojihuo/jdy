<?php

namespace App\SiteSafety;

use Illuminate\Support\Facades\DB;

/**
 * 发布前检查：敏感词 + 外链（契约 28 S5；方案 27 §7 / §9）。纯计算，不写库。
 *
 *   - 文本：遍历整份站点配置的所有字符串（richtext 先去标签），按词库（site_safety_words，enabled）不区分大小写子串匹配；
 *   - 外链：所有 http(s):// 开头的值，以及 richtext 里 href / src 的 http(s) 地址，取主机名：
 *       平台自己的域名 / site_admin.safety_trusted_hosts → 放行；site_safety_domains deny（含子域名）→ block；allow → 放行；
 *       其余按 site_admin.safety_link_mode：review_unknown（缺省）转人工 / deny_only 放行 / off 不查外链；
 *   - 跳过：source / lead_form / analytics（表单 id、统计 id，校验器已管格式）、custom_css（只有平台 / 代建能写）、
 *           page: / asset: / static: / tel: / mailto: / # 这类站内引用。
 * 结论：没有命中 = pass；有命中 = review（有 block 级命中时 verdict = block，审核人放行要写备注）。
 */
final class SafetyScanner
{
    private const SKIP_KEYS = ['source', 'lead_form', 'analytics', 'custom_css'];

    /** @var list<array{word: string, level: string}>|null */
    private ?array $words = null;

    /** @var array{allow: list<string>, deny: list<string>}|null */
    private ?array $domains = null;

    /**
     * @param  array<string, mixed>  $config
     * @return array{verdict: string, hits: list<array{kind: string, level: string, value: string, where: string, excerpt: string}>}
     */
    public function scanConfig(array $config): array
    {
        $hits = [];
        $this->walk($config, '', $hits);

        return $this->finish($hits);
    }

    /** 「试一试」：一段文字（可含链接） */
    public function scanText(string $text): array
    {
        $hits = [];
        $this->checkString(mb_substr($text, 0, 20000), 'text', $hits, true);

        return $this->finish($hits);
    }

    /** @param  list<array<string, string>>  $hits */
    private function finish(array $hits): array
    {
        $seen = [];
        $out = [];
        foreach ($hits as $h) {
            $k = $h['kind'].'|'.$h['value'].'|'.$h['where'];
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = $h;
            if (count($out) >= (int) config('site_admin.safety_max_hits', 200)) {
                break;
            }
        }
        $verdict = 'pass';
        foreach ($out as $h) {
            $verdict = $h['level'] === 'block' ? 'block' : ($verdict === 'block' ? 'block' : 'review');
        }

        return ['verdict' => $verdict, 'hits' => $out];
    }

    /** @param  list<array<string, string>>  $hits */
    private function walk(mixed $node, string $path, array &$hits): void
    {
        if (is_array($node)) {
            foreach ($node as $k => $v) {
                if (is_string($k) && in_array($k, self::SKIP_KEYS, true)) {
                    continue;
                }
                $p = $path === '' ? (string) $k : (is_int($k) ? $path.'['.$k.']' : $path.'.'.$k);
                $this->walk($v, $p, $hits);
            }

            return;
        }
        if (is_string($node) && $node !== '') {
            $this->checkString($node, $path, $hits, false);
        }
    }

    /** @param  list<array<string, string>>  $hits */
    private function checkString(string $s, string $where, array &$hits, bool $freeText): void
    {
        // 站内引用不查
        if (! $freeText && preg_match('/^(page:|asset:|lib:|static:|tel:|mailto:|#)/i', $s) === 1) {
            return;
        }
        // 链接
        $urls = [];
        if (preg_match('#^https?://#i', $s) === 1 && ! str_contains($s, ' ') && ! str_contains($s, '<')) {
            $urls[] = $s;
        }
        if (str_contains($s, '<') || $freeText) {
            if (preg_match_all('#(?:href|src)\s*=\s*["\']?(https?://[^"\'\s>]+)#i', $s, $m) > 0) {
                array_push($urls, ...$m[1]);
            }
        }
        if ($freeText && preg_match_all('#https?://[^\s"\'<>]+#i', $s, $m2) > 0) {
            array_push($urls, ...$m2[0]);
        }
        foreach (array_unique($urls) as $u) {
            $level = $this->linkLevel((string) $u);
            if ($level !== null) {
                $hits[] = ['kind' => 'link', 'level' => $level, 'value' => mb_substr((string) parse_url((string) $u, PHP_URL_HOST) ?: (string) $u, 0, 100), 'where' => $where, 'excerpt' => mb_substr((string) $u, 0, 120)];
            }
        }
        // 敏感词（richtext 去标签；只查可见文字）
        $plain = str_contains($s, '<') ? html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $s;
        if ($plain === '') {
            return;
        }
        $lower = mb_strtolower($plain);
        foreach ($this->words() as $w) {
            $pos = mb_strpos($lower, mb_strtolower($w['word']));
            if ($pos === false) {
                continue;
            }
            $start = max(0, $pos - 15);
            $hits[] = [
                'kind' => 'word',
                'level' => $w['level'],
                'value' => $w['word'],
                'where' => $where,
                'excerpt' => mb_substr($plain, $start, mb_strlen($w['word']) + 30),
            ];
        }
    }

    private function linkLevel(string $url): ?string
    {
        $mode = (string) config('site_admin.safety_link_mode', 'review_unknown');
        if ($mode === 'off') {
            return null;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $host = rtrim($host, '.');
        if ($host === '') {
            return 'review';
        }
        foreach ($this->trustedHosts() as $t) {
            if (self::hostMatches($host, $t)) {
                return null;
            }
        }
        $d = $this->domains();
        foreach ($d['deny'] as $x) {
            if (self::hostMatches($host, $x)) {
                return 'block';
            }
        }
        foreach ($d['allow'] as $x) {
            if (self::hostMatches($host, $x)) {
                return null;
            }
        }

        return $mode === 'review_unknown' ? 'review' : null;
    }

    public static function hostMatches(string $host, string $rule): bool
    {
        $rule = strtolower(trim($rule, ". \t"));

        return $rule !== '' && ($host === $rule || str_ends_with($host, '.'.$rule));
    }

    /** @return list<string> */
    private function trustedHosts(): array
    {
        $out = (array) config('site_admin.safety_trusted_hosts', []);
        foreach ([(string) config('site.public_base', ''), (string) config('app.url', '')] as $u) {
            $h = (string) parse_url($u, PHP_URL_HOST);
            if ($h !== '' && $h !== 'localhost') {
                $out[] = $h;
            }
        }
        $bd = (string) config('site.base_domain', '');
        if ($bd !== '') {
            $out[] = $bd;
        }
        // 白名单统计代码（S1 CSP 里也只放这两个）
        $out[] = 'hm.baidu.com';
        $out[] = 'js.users.51.la';

        return array_values(array_unique(array_filter(array_map('strtolower', array_map('strval', $out)))));
    }

    /** @return list<array{word: string, level: string}> */
    private function words(): array
    {
        if ($this->words === null) {
            $this->words = DB::table('site_safety_words')->where('enabled', true)->orderBy('id')->limit(20000)->get(['word', 'level'])
                ->map(fn ($r) => ['word' => (string) $r->word, 'level' => $r->level === 'block' ? 'block' : 'review'])
                ->filter(fn ($w) => $w['word'] !== '')->values()->all();
        }

        return $this->words;
    }

    /** @return array{allow: list<string>, deny: list<string>} */
    private function domains(): array
    {
        if ($this->domains === null) {
            $rows = DB::table('site_safety_domains')->get(['domain', 'kind']);
            $this->domains = [
                'allow' => $rows->where('kind', 'allow')->pluck('domain')->map(fn ($d) => (string) $d)->values()->all(),
                'deny' => $rows->where('kind', 'deny')->pluck('domain')->map(fn ($d) => (string) $d)->values()->all(),
            ];
        }

        return $this->domains;
    }
}
