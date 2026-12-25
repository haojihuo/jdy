<?php

namespace App\Support\Jdy2;

/**
 * 附件地址的短期签名（S06-1 / S06-10）。和 oss-service 的 App\Support\Jdy2FileLink、site-service 的 App\Support\FileLink 同一套算法，改一处要改三处。
 *
 *   /storage/<key>  →  /storage/<key>?jt=<到期时间 36 进制>-<签名>
 *
 * 为什么签在网关出口而不是逐个文件查权限：附件在单据里存的就是地址，能到用户手里的单据已经过了数据权限、栏目权限、
 * 审批参与和隐藏字段这几道；在出口给「这次响应里还剩下的地址」签名，等于沿用同一套判断，也不用每个附件多查一次。
 * 地址里有随机编号，没见过就写不出来；签名让见过的人也只能用几个小时。
 */
final class Jdy2FileLink
{
    /** 本系统生成的文件路径：企业/[业务域/[业务标识/]]年/月/日/随机编号.扩展名。JSON 里斜杠可能被转义成 \/ */
    private const PATTERN = '#(?<s>\\\\?/)storage(?<k>(?:\\\\?/[A-Za-z0-9_-]{1,64}){4,6}\\\\?/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?:\.[A-Za-z0-9]{1,10})?)(?<q>\?jt=[A-Za-z0-9_-]{1,80})?(?<more>[?&])?#';

    /** 这几类从不随业务数据给地址，只能按编号读原文件（每次都判权限、记日志）；老数据里残留的地址也不签 */
    private const RAW_ONLY = ['billing-receipt', 'company-contract', 'company-contract-voucher'];

    public static function key(): string
    {
        $key = (string) config('jdy2_files.link_key', '');
        if ($key !== '') {
            return $key;
        }
        $raw = (string) config('oss.raw_token', '');

        return $raw === '' ? '' : hash_hmac('sha256', 'jdy2-oss-link', $raw);
    }

    public static function sign(string $objectKey, int $expires, ?string $secret = null): string
    {
        $secret ??= self::key();
        $mac = hash_hmac('sha256', $objectKey.'|'.$expires, $secret, true);

        return base_convert((string) $expires, 10, 36).'-'.rtrim(strtr(base64_encode(substr($mac, 0, 18)), '+/', '-_'), '=');
    }

    /** 返回到期时间；签名不对返回 null（过没过期由调用方看） */
    public static function verify(string $objectKey, string $token): ?int
    {
        $secret = self::key();
        if ($secret === '' || preg_match('/^([0-9a-z]{1,10})-[A-Za-z0-9_-]{24}$/', $token, $m) !== 1) {
            return null;
        }
        $expires = (int) base_convert($m[1], 36, 10);

        return hash_equals(self::sign($objectKey, $expires, $secret), $token) ? $expires : null;
    }

    public static function expiry(?int $now = null, ?int $ttl = null): int
    {
        $ttl ??= (int) config('jdy2_files.link_ttl', 14400);
        $step = max(60, intdiv($ttl, 4));

        return (intdiv($now ?? time(), $step) + 1) * $step + $ttl;
    }

    public static function isPublic(string $objectKey): bool
    {
        $d = self::domain($objectKey);

        return $d !== null && in_array($d, (array) config('jdy2_files.public_domains', []), true);
    }

    /** 业务域：路径第二段；只有「企业/年/月/日/文件」五段时没有业务域 */
    public static function domain(string $objectKey): ?string
    {
        $p = explode('/', $objectKey);

        return count($p) >= 6 ? $p[1] : null;
    }

    public static function enterprise(string $objectKey): int
    {
        return (int) strtok($objectKey, '/');
    }

    /**
     * 把文本（JSON 原文、网页）里的附件地址全部换成短期地址；原来带着的旧签名一律换掉。
     *
     * @param  array<string, true>  $seen  收集到的非公开文件路径
     */
    public static function signText(string $text, array &$seen = []): string
    {
        $secret = self::key();
        if (! (bool) config('jdy2_files.sign', false)) {
            self::collect($text, $seen);   // 只记「看到过」，内容一个字不改

            return $text;
        }
        if ($secret === '' || ! self::mentions($text)) {
            return $text;
        }
        $exp = self::expiry();
        $memo = [];
        $out = preg_replace_callback(self::PATTERN, function (array $m) use (&$seen, &$memo, $exp, $secret): string {
            $key = ltrim(str_replace('\\', '', $m['k']), '/');
            $bare = $m['s'].'storage'.$m['k'];
            $more = $m['more'] ?? '';
            if (self::isPublic($key) || self::enterprise($key) <= 0 || in_array(self::domain($key), self::RAW_ONLY, true)) {
                return $bare.($more === '' ? '' : (($m['q'] ?? '') === '' ? $more : '?'));
            }
            $seen[$key] = true;

            return $bare.'?jt='.($memo[$key] ??= self::sign($key, $exp, $secret)).($more === '' ? '' : '&');
        }, $text);

        return is_string($out) ? $out : $text;
    }

    /** @param array<string, true> $seen */
    private static function collect(string $text, array &$seen): void
    {
        if (! self::mentions($text) || ! preg_match_all(self::PATTERN, $text, $m)) {
            return;
        }
        foreach ($m['k'] as $k) {
            $key = ltrim(str_replace('\\', '', $k), '/');
            if (! self::isPublic($key) && self::enterprise($key) > 0 && ! in_array(self::domain($key), self::RAW_ONLY, true)) {
                $seen[$key] = true;
            }
        }
    }

    /**
     * 去掉文本里地址上的签名（入库只存干净地址），并收集每个地址和它带来的签名。
     *
     * @param  array<string, string>  $found  路径 => 签名（没带是空串）
     */
    public static function stripText(string $text, array &$found = []): string
    {
        if (! self::mentions($text)) {
            return $text;
        }
        $out = preg_replace_callback(self::PATTERN, function (array $m) use (&$found): string {
            $key = ltrim(str_replace('\\', '', $m['k']), '/');
            $q = $m['q'] ?? '';
            if (($found[$key] ?? '') === '') {
                $found[$key] = $q === '' ? '' : substr($q, 4);
            }
            $more = $m['more'] ?? '';

            return $m['s'].'storage'.$m['k'].($more === '' ? '' : ($q === '' ? $more : '?'));
        }, $text);

        return is_string($out) ? $out : $text;
    }

    public static function mentions(string $text): bool
    {
        return str_contains($text, '/storage/') || str_contains($text, '/storage\\/');
    }
}
