<?php

namespace App\Support;

/**
 * 隐私兜底（契约 D4）：各服务按 C0 本来就不该返回个人字段 / 口令，这里在 custops 出口再过一遍，防止源服务误带：
 *   - 键名命中黑名单（口令、token、手机号、身份证、邮箱、连接串……）的整项去掉；
 *   - 任何字符串里的 11 位大陆手机号替换成 138****1234 形式。
 * 只做删除 / 打码，不改结构。
 */
final class Sanitizer
{
    /** 按「_ 分段」匹配（camelCase 先转 snake），所以 tokens（计数）、passed 之类不会误伤 */
    private const DROP_KEY = '/^(.*_)?(password|passwd|pass|pwd|secret|token|access_token|api_key|apikey|access_key|private_key|credential|credentials|'
        .'authorization|cookie|signature|mobile|phone|telephone|tel|id_card|idcard|identity_no|email|bank_card|bank_account|dsn|conn_str|connection_string)(_.*)?$/';

    public static function clean(mixed $v, int $depth = 0): mixed
    {
        if ($depth > 32) {
            return null;
        }
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $item) {
                if (is_string($k) && preg_match(self::DROP_KEY, str_replace('-', '_', strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $k)))) === 1) {
                    continue;
                }
                $out[$k] = self::clean($item, $depth + 1);
            }

            return $out;
        }
        if (is_string($v)) {
            // FD3：值里的 URL 查询串（?access_token=…）、URL 里的账号口令、Bearer 令牌一并去掉
            $v = (string) preg_replace('#(https?://[^\s"\'?<>]+)\?[^\s"\'<>]*#i', '$1', $v);
            $v = (string) preg_replace('#(https?://)[^/\s:@]+:[^/\s@]+@#i', '$1***@', $v);
            $v = (string) preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer ***', $v);

            return self::maskMobile($v);
        }

        return $v;
    }

    public static function maskMobile(string $s): string
    {
        return (string) preg_replace('/(?<!\d)(1[3-9]\d)\d{4}(\d{4})(?!\d)/', '$1****$2', $s);
    }
}
