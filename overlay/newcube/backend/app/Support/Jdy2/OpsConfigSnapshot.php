<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 功能配置总览的快照读取（overlay 新增文件，平台后台 W4；方案 product/admin-plan/A4 §2.3、§2.6）。
 *
 * 快照由 root 的 /opt/jdy2/bin/config-status.sh 生成（server/33-config-status.sh），那边已经只输出 SET/EMPTY/MISSING 与白名单值、
 * 并用 jdy2.conf 的密钥回扫过。这里再兜两道，任何一道出事都不把内容交出去：
 *  1. 按固定结构重新投影：只留认识的字段，字符串截断；secret=true 或键名像密钥的项一律去掉 value（bool 值 true/false 除外）；
 *  2. 用网关自己 config 里所有「键名像口令 / 密钥 / 令牌」的值再扫一遍投影结果，命中就整份拒绝（state=scan_failed，记 critical 日志，只记键名）。
 * 快照不存在、读不了、格式不对、超过 stale_seconds 没更新：照样返回 200，但 state 不是 ok、fresh=false，前端显示「状态未知」（fail-closed）。
 */
final class OpsConfigSnapshot
{
    /** 键名像密钥（与 config-status.sh 的 SECRET_NAME 同口径） */
    public const SECRET_NAME = '/(PASS|SECRET|TOKEN|KEY|SALT|PRIVATE|CREDENTIAL)/i';

    private const STATUSES = ['red', 'yellow', 'green', 'off', 'absent', 'na', 'unknown'];

    private const LEVELS = ['red', 'yellow'];

    /** @var list<array{0: string, 1: string}>|null 网关 config 里的密钥值（键路径, 值），按进程缓存 */
    private static ?array $gatewaySecrets = null;

    /**
     * @return array<string, mixed>  state: ok | stale | missing | unreadable | invalid | scan_failed | secret_scan_failed
     */
    public static function load(): array
    {
        $file = (string) config('jdy2_ops_config.status_file', '/opt/jdy2/run/config-status.json');
        $stale = (int) config('jdy2_ops_config.stale_seconds', 900);
        $base = ['state' => 'missing', 'fresh' => false, 'age_seconds' => null, 'stale_after_seconds' => $stale,
            'probe_pending' => self::probePending(), 'modules' => [], 'summary' => (object) [], 'groups' => [], 'pages' => (object) [], 'sources' => []];

        clearstatcache(true, $file);
        if (! is_file($file)) {
            return $base;
        }
        $size = @filesize($file);
        if ($size === false || $size > (int) config('jdy2_ops_config.max_bytes', 2097152)) {
            return ['state' => 'invalid'] + $base;
        }
        $raw = @file_get_contents($file);
        if (! is_string($raw)) {
            return ['state' => 'unreadable'] + $base;
        }
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return ['state' => 'invalid'] + $base;
        }
        if (! is_array($data)) {
            return ['state' => 'invalid'] + $base;
        }

        $out = self::project($data);
        $age = isset($out['generated_ts']) ? max(0, time() - (int) $out['generated_ts']) : null;
        $out['age_seconds'] = $age;
        $out['stale_after_seconds'] = $stale;
        $out['probe_pending'] = $base['probe_pending'];
        if (isset($data['error'])) {
            $out['state'] = $data['error'] === 'secret_scan_failed' ? 'secret_scan_failed' : 'invalid';
            $out['fresh'] = false;
            $out['modules'] = [];

            return $out;
        }
        $out['state'] = ($age !== null && $age <= $stale) ? 'ok' : 'stale';
        $out['fresh'] = $out['state'] === 'ok';

        $hits = self::scan(json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
        if ($hits !== []) {
            Log::critical('jdy2_ops_config.snapshot_secret_hit', ['keys' => $hits]);

            return ['state' => 'scan_failed', 'generated_ts' => $out['generated_ts'] ?? null] + $base;
        }

        return $out;
    }

    /** 触发文件还在 = 上一次「立即探测」还没被 root 的 cron 处理 */
    public static function probePending(): bool
    {
        $f = rtrim((string) config('jdy2_ops_config.probe_dir', ''), '/').'/request';

        return $f !== '/request' && (is_file($f) || is_link($f));
    }

    /**
     * 「立即探测」：在触发目录建空文件 request。返回 queued | pending | unavailable。
     * 目录不是真目录（软链）或写不了一律 unavailable；文件已在说明上一个还没处理，不重复建。
     */
    public static function requestProbe(): string
    {
        $dir = rtrim((string) config('jdy2_ops_config.probe_dir', ''), '/');
        if ($dir === '' || is_link($dir) || ! is_dir($dir)) {
            return 'unavailable';
        }
        $f = $dir.'/request';
        if (is_file($f) || is_link($f)) {
            return 'pending';
        }
        $h = @fopen($f, 'x');   // O_CREAT|O_EXCL：已存在（含软链）就失败，不会写到别处
        if ($h === false) {
            return (is_file($f) || is_link($f)) ? 'pending' : 'unavailable';
        }
        fclose($h);

        return 'queued';
    }

    /**
     * 按固定结构投影快照（纯函数，测试直接调）。
     *
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    public static function project(array $d): array
    {
        $out = [
            'schema' => (int) ($d['schema'] ?? 0),
            'registry_version' => self::str($d['registry_version'] ?? '', 40),
            'generated_ts' => isset($d['generated_ts']) ? (int) $d['generated_ts'] : null,
            'generated_at' => self::str($d['generated_at'] ?? '', 40),
            'duration_ms' => (int) ($d['duration_ms'] ?? 0),
            'groups' => [],
            'pages' => [],
            'sources' => [],
            'summary' => [],
            'modules' => [],
        ];
        foreach (self::rows($d['groups'] ?? []) as $g) {
            $out['groups'][] = ['id' => self::id($g['id'] ?? ''), 'title' => self::str($g['title'] ?? '', 40)];
        }
        foreach ((is_array($d['pages'] ?? null) ? $d['pages'] : []) as $k => $v) {
            if (is_string($k) && preg_match('/^sys-[a-z0-9-]{1,30}$/', $k) === 1) {
                $out['pages'][$k] = self::str($v, 40);
            }
        }
        $out['pages'] = (object) $out['pages'];
        foreach (self::rows($d['sources'] ?? []) as $s) {
            $out['sources'][] = [
                'id' => self::id($s['id'] ?? ''), 'label' => self::str($s['label'] ?? '', 60),
                'state' => ($s['state'] ?? '') === 'present' ? 'present' : 'missing',
                'mtime' => isset($s['mtime']) ? (int) $s['mtime'] : null,
            ];
        }
        foreach ((is_array($d['summary'] ?? null) ? $d['summary'] : []) as $k => $v) {
            if (in_array($k, self::STATUSES, true)) {
                $out['summary'][$k] = (int) $v;
            }
        }
        $out['summary'] = (object) $out['summary'];
        foreach (self::rows($d['modules'] ?? []) as $m) {
            $out['modules'][] = self::projectModule($m);
        }

        return $out;
    }

    /** @param array<string, mixed> $m @return array<string, mixed> */
    private static function projectModule(array $m): array
    {
        $status = in_array($m['status'] ?? '', self::STATUSES, true) ? $m['status'] : 'unknown';
        $o = [
            'id' => self::id($m['id'] ?? ''),
            'title' => self::str($m['title'] ?? '', 60),
            'group' => self::id($m['group'] ?? ''),
            'kind' => in_array($m['kind'] ?? '', ['env', 'db', 'code', 'excluded'], true) ? $m['kind'] : 'env',
            'page' => is_string($m['page'] ?? null) && preg_match('/^sys-[a-z0-9-]{1,30}$/', $m['page']) === 1 ? $m['page'] : null,
            'note' => isset($m['note']) ? self::str($m['note'], 300) : null,
            'status' => $status,
            'conclusion' => self::str($m['conclusion'] ?? '', 20),
            'enabled' => isset($m['enabled']) ? (bool) $m['enabled'] : null,
            'messages' => [],
            'switch' => null,
            'keys' => [],
            'probes' => [],
            'actions' => [],
            'configure' => ['how' => null, 'script' => null, 'link' => null],
        ];
        foreach (self::rows($m['messages'] ?? []) as $x) {
            $o['messages'][] = ['level' => in_array($x['level'] ?? '', self::LEVELS, true) ? $x['level'] : 'yellow', 'text' => self::str($x['text'] ?? '', 200)];
        }
        if (is_array($m['switch'] ?? null)) {
            $o['switch'] = ['label' => self::str($m['switch']['label'] ?? '', 20), 'on' => (int) ($m['switch']['on'] ?? 0), 'total' => (int) ($m['switch']['total'] ?? 0)];
        }
        foreach (self::rows($m['keys'] ?? []) as $k) {
            $key = is_string($k['key'] ?? null) && preg_match('/^[A-Z][A-Z0-9_]{0,79}$/', $k['key']) === 1 ? $k['key'] : '?';
            $secret = (bool) ($k['secret'] ?? true) || $key === '?';
            $item = [
                'src' => self::id($k['src'] ?? ''),
                'key' => $key,
                'label' => self::str($k['label'] ?? '', 60),
                'secret' => $secret,
                'state' => in_array($k['state'] ?? '', ['SET', 'EMPTY', 'MISSING'], true) ? $k['state'] : 'MISSING',
            ];
            if (! $secret && array_key_exists('value', $k) && is_scalar($k['value'])) {
                $v = self::str($k['value'], 300);
                // 键名像密钥的只放过 true / false（*_TOKEN_ENFORCE 之类的开关）
                if (preg_match(self::SECRET_NAME, $key) !== 1 || in_array($v, ['true', 'false'], true)) {
                    $item['value'] = $v;
                    if (! empty($k['masked'])) {
                        $item['masked'] = true;
                    }
                }
            }
            if (! empty($k['value_invalid'])) {
                $item['value_invalid'] = true;
            }
            $o['keys'][] = $item;
        }
        foreach (self::rows($m['probes'] ?? []) as $p) {
            $o['probes'][] = [
                'id' => self::id($p['id'] ?? ''),
                'label' => self::str($p['label'] ?? '', 60),
                'ok' => isset($p['ok']) ? (bool) $p['ok'] : null,
                'num' => isset($p['num']) && is_numeric($p['num']) ? (int) $p['num'] : null,
                'unit' => in_array($p['unit'] ?? null, ['min', 'hour', 'day', 'pct'], true) ? $p['unit'] : null,
                'code' => isset($p['code']) && is_numeric($p['code']) ? (int) $p['code'] : null,
                'ms' => isset($p['ms']) && is_numeric($p['ms']) ? (int) $p['ms'] : null,
                'detail' => self::str($p['detail'] ?? '', 80),
            ];
        }
        foreach (self::rows($m['actions'] ?? []) as $a) {
            $o['actions'][] = ['id' => self::id($a['id'] ?? ''), 'label' => self::str($a['label'] ?? '', 40), 'available' => (bool) ($a['available'] ?? false), 'reason' => self::str($a['reason'] ?? '', 120)];
        }
        $c = is_array($m['configure'] ?? null) ? $m['configure'] : [];
        $o['configure'] = [
            'how' => isset($c['how']) ? self::str($c['how'], 300) : null,
            'script' => is_string($c['script'] ?? null) && preg_match('/^[A-Za-z0-9._-]{1,60}$/', $c['script']) === 1 ? $c['script'] : null,
            'link' => is_string($c['link'] ?? null) && preg_match('#^/[a-z0-9/_-]{1,100}$#', $c['link']) === 1 ? $c['link'] : null,
        ];

        return $o;
    }

    /**
     * 用网关 config 里键名像口令 / 密钥 / 令牌的值扫一段文本，返回命中的键路径（不返回值）。
     *
     * @return list<string>
     */
    public static function scan(string $body): array
    {
        $hits = [];
        foreach (self::gatewaySecrets() as [$path, $value]) {
            if (str_contains($body, $value) || str_contains($body, trim((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '"'))) {
                $hits[] = $path;
            }
        }

        return array_values(array_unique($hits));
    }

    /** @return list<array{0: string, 1: string}> */
    private static function gatewaySecrets(): array
    {
        if (self::$gatewaySecrets !== null) {
            return self::$gatewaySecrets;
        }
        $found = [];
        $walk = function ($node, string $path) use (&$walk, &$found): void {
            if (is_array($node)) {
                foreach ($node as $k => $v) {
                    $walk($v, $path === '' ? (string) $k : $path.'.'.$k);
                }

                return;
            }
            if (! is_string($node) || strlen($node) < 8) {
                return;
            }
            $leaf = (string) substr((string) strrchr('.'.$path, '.'), 1);
            if (preg_match('/(pass|secret|token|key|salt|private|credential)/i', $leaf) === 1) {
                $found[] = [$path, $node];
            }
        };
        try {
            $walk(config()->all(), '');
        } catch (Throwable) {
        }

        return self::$gatewaySecrets = $found;
    }

    /** 测试用：config 变了之后重算 */
    public static function flush(): void
    {
        self::$gatewaySecrets = null;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $v): array
    {
        return is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
    }

    private static function str(mixed $v, int $max): string
    {
        if (! is_scalar($v)) {
            return '';
        }

        return mb_substr((string) $v, 0, $max);
    }

    private static function id(mixed $v): string
    {
        return is_string($v) && preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $v) === 1 ? $v : '';
    }
}
