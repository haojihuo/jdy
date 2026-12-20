<?php

namespace App\Support;

use App\Models\DfExternalConnection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * jdy2 审计修复 Z-042 / Z-043 / Z-149（overlay 新增文件）：外部数据库连接的安全校验，
 * 由 ExternalConnectionService、DynamicMysqlConnection、ExternalConnectionController 上的锚点调用。
 *
 * 上游的外部连接：主机随便填（127.0.0.1、内网段都行）、PDO 报错原文回给前端、没有连接超时，
 * 等于给了登录用户一个内网端口扫描器加本机 MySQL 口令试探器；
 * 改主机不用重输密码，可以把别人存的口令引到自己的服务器上。
 */
final class Jdy2ExternalDbGuard
{
    /**
     * Z-043：校验主机和端口，返回实际用来连接的主机。
     * enforce 模式下返回校验过的那个 IP（按 IP 连接，避免「校验时解析到公网、连接时解析到内网」的 DNS 重绑定）；
     * log / off 模式原样返回主机名。不允许时抛 InvalidArgumentException（控制器已有的 422 分支）。
     */
    public static function resolveAllowedHost(string $host, int $port): string
    {
        $mode = (string) config('jdy2_df.external_host_guard', 'enforce');
        $host = trim($host);
        if ($mode === 'off' || $host === '') {
            return $host;
        }

        $problem = null;
        $pinned = $host;
        $minPort = (int) config('jdy2_df.external_min_port', 1024);
        if ($port < $minPort || $port > 65535) {
            $problem = 'port';
        } elseif (! self::hostAllowlisted($host, [])) {
            $ips = self::resolve($host);
            if ($ips === []) {
                $problem = 'unresolvable';
            } elseif (! self::hostAllowlisted($host, $ips)) {
                foreach ($ips as $ip) {
                    if (self::isInternalIp($ip)) {
                        $problem = 'internal_address';
                        break;
                    }
                }
                if ($problem === null) {
                    $pinned = $ips[0];
                }
            }
        }

        if ($problem === null) {
            return $mode === 'enforce' ? $pinned : $host;
        }

        Log::warning('jdy2.datafactory.external_host_'.($mode === 'enforce' ? 'rejected' : 'would_reject'), [
            'host' => mb_substr($host, 0, 255),
            'port' => $port,
            'reason' => $problem,
        ]);
        if ($mode !== 'enforce') {
            return $host;
        }

        throw new InvalidArgumentException(match ($problem) {
            'port' => '不支持连接该端口',
            'unresolvable' => '无法解析数据库主机地址',
            default => '不允许连接本机或内网地址；确需连接内网数据库请联系管理员加入白名单',
        });
    }

    /**
     * Z-042：主机、端口、用户名任一变化时必须重新提交密码，不能沿用库里存的那份去连新地址。
     */
    public static function assertPasswordResubmitted(DfExternalConnection $row, string $host, int $port, string $user, ?string $passwordPlain): void
    {
        if ($passwordPlain !== null) {
            return;
        }
        $changed = strcasecmp(trim($host), trim((string) $row->host)) !== 0
            || $port !== (int) ($row->port ?: 3306)
            || trim($user) !== trim((string) $row->username);
        if ($changed) {
            throw new InvalidArgumentException('修改主机、端口或用户名时需要重新输入密码');
        }
    }

    /**
     * Z-149：charset / collation 会被框架拼进 SET NAMES 语句，只留字母数字下划线；不合规的丢掉，用上游的缺省值。
     *
     * @param  array<mixed>  $extra
     * @return array<mixed>
     */
    public static function sanitizeExtra(array $extra): array
    {
        foreach (['charset', 'collation'] as $key) {
            if (array_key_exists($key, $extra)
                && (! is_string($extra[$key]) || preg_match('/^[A-Za-z0-9_]{1,64}$/', $extra[$key]) !== 1)) {
                unset($extra[$key]);
            }
        }

        return $extra;
    }

    public static function connectTimeout(): int
    {
        return max(1, (int) config('jdy2_df.external_connect_timeout', 5));
    }

    /** @return array<int, mixed> */
    public static function pdoOptions(): array
    {
        return extension_loaded('pdo_mysql') ? [PDO::ATTR_TIMEOUT => self::connectTimeout()] : [];
    }

    /**
     * Z-043：连接失败回给前端的文案归一。PDO 原文里有「端口不通 / 口令错 / 库不存在」的区别，
     * 原样回显就能用来探测内网；原文只进日志。
     */
    public static function publicError(Throwable $e): string
    {
        Log::warning('jdy2.datafactory.external_connection_failed', [
            'error' => mb_substr($e->getMessage(), 0, 500),
        ]);

        return '无法连接或认证失败，请检查主机、端口、账号、密码和库名';
    }

    /**
     * @param  list<string>  $ips
     */
    private static function hostAllowlisted(string $host, array $ips): bool
    {
        $allowlist = (array) config('jdy2_df.external_host_allowlist', []);
        if ($allowlist === []) {
            return false;
        }
        $host = strtolower($host);
        foreach ($allowlist as $entry) {
            $entry = strtolower(trim((string) $entry));
            if ($entry === '') {
                continue;
            }
            if ($entry === $host) {
                return true;
            }
            // 白名单按 IP / CIDR 写的，要求解析出的每个地址都在里面
            if ($ips !== [] && self::allInCidr($ips, $entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $ips
     */
    private static function allInCidr(array $ips, string $entry): bool
    {
        [$net, $bits] = array_pad(explode('/', $entry, 2), 2, null);
        if (filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        $bits = $bits === null ? 32 : max(0, min(32, (int) $bits));
        $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;
        $netLong = ip2long($net) & $mask;
        foreach ($ips as $ip) {
            $long = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? ip2long($ip) : false;
            if ($long === false || ($long & $mask) !== $netLong) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            return [$literal];
        }
        // 主机名只接受常规域名字符，别的形态（带空格、斜杠、@ 等）直接当解析失败
        if (preg_match('/^[A-Za-z0-9]([A-Za-z0-9\-\.]{0,253}[A-Za-z0-9])?$/', $host) !== 1) {
            return [];
        }
        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = $v4;
        }
        $v6 = @dns_get_record($host, DNS_AAAA);
        if (is_array($v6)) {
            foreach ($v6 as $rec) {
                if (isset($rec['ipv6']) && is_string($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }

        return array_values(array_unique($ips));
    }

    /** 回环、私网、链路本地（含云厂商元数据地址）、保留段、运营商级 NAT 段；IPv4 映射的 IPv6 按 IPv4 判。 */
    private static function isInternalIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = @inet_pton($ip);
            if ($packed !== false && strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
                return self::isInternalIp((string) inet_ntop(substr($packed, 12)));
            }

            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return true;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }
        $long = ip2long($ip);

        // 100.64.0.0/10（运营商级 NAT，云上常作内网）不在 PHP 的保留段判断里，单独补
        return $long !== false && (($long & 0xFFC00000) === (ip2long('100.64.0.0') & 0xFFC00000));
    }
}
