<?php

namespace App\Sources;

/**
 * 数据源清单（config/custops.php 的 sources；C0 §2）。
 * 「已接入」= 地址和统计口令（custops.stats_token，X3 / E4 独立口令）都配了，ai 另要 X-Ai-Internal-Token；
 * 任一为空 = 未接入：不发请求，页签区块显示「未接入」。
 */
final class SourceRegistry
{
    /** @return list<string> */
    public function names(): array
    {
        return array_keys((array) config('custops.sources', []));
    }

    public function has(string $service): bool
    {
        return is_array(config('custops.sources.'.$service));
    }

    public function configured(string $service): bool
    {
        $s = config('custops.sources.'.$service);

        if (! is_array($s) || ($s['url'] ?? '') === '' || (string) config('custops.stats_token', '') === '') {
            return false;
        }
        foreach ((array) ($s['extra_headers'] ?? []) as $v) {
            if (! is_string($v) || $v === '') {
                return false;
            }
        }

        return true;
    }

    public function hasInventory(string $service): bool
    {
        return (bool) config('custops.sources.'.$service.'.inventory', false);
    }

    /** customer-stats 下的相对路径 → 完整 URL（$rel 以 / 开头或为空） */
    public function url(string $service, string $rel = ''): string
    {
        $s = (array) config('custops.sources.'.$service, []);

        return ($s['url'] ?? '').($s['prefix'] ?? '').'/customer-stats'.$rel;
    }

    /** @return array<string, string> */
    public function headers(string $service): array
    {
        $s = (array) config('custops.sources.'.$service, []);

        $h = [(string) config('custops.stats_header', 'X-Customer-Stats-Token') => (string) config('custops.stats_token', '')];
        foreach ((array) ($s['extra_headers'] ?? []) as $k => $v) {
            $h[(string) $k] = (string) $v;
        }

        return $h + ['X-Service-Name' => 'custops', 'Accept' => 'application/json'];
    }

    /** 定义查看的路径模板：kind → 'forms/{id}/schema'；没有返回 null */
    public function definitionPath(string $service, string $kind): ?string
    {
        $defs = (array) config('custops.sources.'.$service.'.definitions', []);
        $tpl = $defs[$kind] ?? null;

        return is_string($tpl) ? $tpl : null;
    }
}
