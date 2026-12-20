<?php

namespace App\Support\Jdy2;

use Throwable;

/**
 * 平台后台 Y5：配置变更单的「可改键」目录（overlay 新增文件；A4 §2.4 B 类、§2.6）。
 *
 * 来源只有登记表 config-registry.json 里带 change 字段的 conf:* 键（root 安装、644）；再过一层写死的策略：
 *   - 键名必须 JDY2_ 开头、大写字母数字下划线；像密钥的（PASS / SECRET / TOKEN / KEY / SALT / PRIVATE / CREDENTIAL / CERT / SSL）、
 *     hardsys（JDY2_HS_* / HARDSYS）、注册与推广（REGISTER / REFERRAL / PROMO / ZHENYIN）、市场（MARKET）、身份桥（BRIDGE）、
 *     执行器自己的开关（JDY2_OPS_CONFIG_EXECUTOR*）、网关与安全强制（JDY2_GW_*、*_ENFORCE、*_GUARD）、库 / 域名 / 入口 / 备份 / 自动更新 一律拒绝；
 *   - 值只能是登记的枚举字面值，且每个都匹配 ^[A-Za-z0-9._-]{1,32}$（写进会被 bash source 的 jdy2.conf，不能有任何 shell 字符）；
 *   - 键还必须在写死的首批名单 KEY_ALLOW（5 个）里；脚本只能是写死的 SCRIPT_ALLOW 之一（与 root 执行器同一份名单；改名单要改代码并复核）。
 * root 执行器（server/37-config-executor.sh）用同样的规则独立再判一遍，网关这里只是让界面不出现执行器会拒绝的键。
 */
final class ConfigChangeCatalog
{
    public const KEY_RE = '/^JDY2_[A-Z0-9_]{2,59}$/';

    public const VALUE_RE = '/^[A-Za-z0-9._-]{1,32}$/';

    /** 执行器能跑的脚本（首批）。与 37-config-executor.sh 的 SCRIPT_ALLOW 保持一致 */
    public const SCRIPT_ALLOW = [
        '08-ai-service.sh',
        '18-ai-tool-worker.sh',
        '31-log-service.sh',
        '32-custops-service.sh',
    ];

    /**
     * 首批可在线修改的键 → 固定脚本 + 值的上限集合（F7：5 个低风险枚举键；与 37-config-executor.sh 的 KEY_ALLOW 一致，加键 = 改两处代码 + 复核）。
     * 登记表 change 字段只能在这 5 个里「开放」，写在别的键上也不生效；登记的 values 必须是这里 values 的子集、script 必须一致，否则整键不开放。理由见 admin-handoff/Y5.md §1。
     */
    public const KEY_ALLOW = [
        'JDY2_AI_PRIMARY' => ['script' => '08-ai-service.sh', 'values' => ['deepseek', 'kimi']],
        'JDY2_AI_TOOL_WORKERS' => ['script' => '18-ai-tool-worker.sh', 'values' => ['1', '2', '3', '4']],
        'JDY2_AI_WORKERS' => ['script' => '08-ai-service.sh', 'values' => ['1', '2', '3', '4']],
        'JDY2_CUSTOMER_CENTER_ENABLED' => ['script' => '32-custops-service.sh', 'values' => ['true', 'false']],
        'JDY2_LOG_SYNC_ENABLED' => ['script' => '31-log-service.sh', 'values' => ['true', 'false']],
    ];

    /** 写死的拒绝规则（登记表写错也拦得住） */
    public const KEY_DENY = [
        '/(PASS|SECRET|TOKEN|KEY|SALT|PRIVATE|CREDENTIAL|CERT|SSL)/',
        '/^JDY2_(HS_|HARDSYS)/',
        '/(REGISTER|REFERRAL|PROMO|ZHENYIN|MARKET|BRIDGE|DELEGAT)/',
        '/^JDY2_OPS_CONFIG_EXECUTOR/',
        '/^JDY2_GW_/',
        '/_(ENFORCE|GUARD)(_|$)/',
        '/^JDY2_(DB_|DOMAIN|PUBLIC_|FRONT_|ENV$|AUTO_UPDATE|BACKUP|PLATFORM_COMPANY|TRUSTED_PROXY|FRAME_ANCESTORS|HSTS|RL_|MAX_BODY)/',
    ];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $memo = null;

    private static string $memoKey = '';

    public static function keyAllowed(string $key): bool
    {
        if (preg_match(self::KEY_RE, $key) !== 1) {
            return false;
        }
        foreach (self::KEY_DENY as $re) {
            if (preg_match($re, $key) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, array{key: string, label: string, module_id: string, module_title: string, values: list<string>, script: string, level: string, why: string}>
     *         空数组 = 登记表读不到 / 没有任何可改键（fail-closed：提交一律拒绝）
     */
    public static function all(): array
    {
        $file = (string) config('jdy2_config_changes.registry_file', '/opt/jdy2/bin/config-registry.json');
        clearstatcache(true, $file);
        $mt = @filemtime($file);
        $memoKey = $file.'|'.($mt === false ? '-' : (string) $mt);
        if (self::$memo !== null && self::$memoKey === $memoKey) {
            return self::$memo;
        }
        $out = [];
        try {
            if (is_file($file) && ! is_link($file) && (int) @filesize($file) <= 4 * 1024 * 1024) {
                $reg = json_decode((string) @file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
                $out = self::fromRegistry(is_array($reg) ? $reg : []);
            }
        } catch (Throwable) {
            $out = [];
        }
        self::$memo = $out;
        self::$memoKey = $memoKey;

        return $out;
    }

    /**
     * 纯函数（测试直接调）：从登记表取出带 change 的 conf:* 键，逐项过策略；不合格的整项丢弃。
     *
     * @param  array<string, mixed>  $reg
     * @return array<string, array<string, mixed>>
     */
    public static function fromRegistry(array $reg): array
    {
        $out = [];
        foreach ((array) ($reg['modules'] ?? []) as $m) {
            if (! is_array($m) || ! is_array($m['keys'] ?? null)) {
                continue;
            }
            $mid = is_string($m['id'] ?? null) && preg_match('/^[a-z0-9-]{1,48}$/', $m['id']) ? $m['id'] : '';
            foreach ($m['keys'] as $k) {
                if (! is_array($k) || ! is_array($k['change'] ?? null) || ! is_string($k['k'] ?? null)) {
                    continue;
                }
                if (! str_starts_with($k['k'], 'conf:') || ($k['secret'] ?? false) === true) {
                    continue;
                }
                $key = substr($k['k'], 5);
                if (! self::keyAllowed($key) || ! isset(self::KEY_ALLOW[$key]) || isset($out[$key])) {
                    continue;
                }
                $c = $k['change'];
                $values = [];
                foreach ((array) ($c['values'] ?? []) as $v) {
                    if (! is_string($v) || preg_match(self::VALUE_RE, $v) !== 1 || ! in_array($v, self::KEY_ALLOW[$key]['values'], true)) {
                        $values = [];
                        break;   // 有一个不合格就整键不开放
                    }
                    $values[] = $v;
                }
                $values = array_values(array_unique($values));
                $script = is_string($c['script'] ?? null) ? $c['script'] : '';
                if ($values === [] || count($values) > 16 || ! in_array($script, self::SCRIPT_ALLOW, true) || $script !== self::KEY_ALLOW[$key]['script']) {
                    continue;
                }
                $out[$key] = [
                    'key' => $key,
                    'label' => mb_substr(is_string($k['label'] ?? null) ? $k['label'] : $key, 0, 64),
                    'module_id' => $mid,
                    'module_title' => mb_substr(is_string($m['title'] ?? null) ? $m['title'] : $mid, 0, 64),
                    'values' => $values,
                    'script' => $script,
                    'level' => 'L3',   // B 类一律 L3 双审（A4 §2.4），登记表写什么都按 L3
                    'why' => mb_substr(is_string($c['why'] ?? null) ? $c['why'] : '', 0, 200),
                ];
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * 当前值：取 W4 快照（root 生成、网关再投影）里 conf:<键> 的状态与值。快照不新鲜 → UNKNOWN。
     *
     * @return array<string, array{state: string, value: ?string}>
     */
    public static function currentValues(): array
    {
        $snap = OpsConfigSnapshot::load();
        if (($snap['state'] ?? '') !== 'ok') {
            return [];
        }
        $out = [];
        foreach ((array) ($snap['modules'] ?? []) as $m) {
            foreach ((array) ($m['keys'] ?? []) as $k) {
                if (! is_array($k) || ($k['src'] ?? '') !== 'conf' || ! is_string($k['key'] ?? null)) {
                    continue;
                }
                $state = in_array($k['state'] ?? '', ['SET', 'EMPTY', 'MISSING'], true) ? $k['state'] : 'UNKNOWN';
                $value = isset($k['value']) && is_string($k['value']) && preg_match(self::VALUE_RE, $k['value']) === 1 && empty($k['masked']) ? $k['value'] : null;
                if ($state === 'SET' && $value === null) {
                    $state = 'UNKNOWN';   // 值不可见（密钥 / 半敏感 / 格式不符）：不做基线比对
                }
                $out[$k['key']] = ['state' => $state, 'value' => $value];
            }
        }

        return $out;
    }

    public static function flush(): void
    {
        self::$memo = null;
        self::$memoKey = '';
    }
}
