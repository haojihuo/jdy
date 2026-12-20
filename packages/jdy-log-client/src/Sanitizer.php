<?php

namespace Jdy2\LogClient;

/**
 * 统一脱敏（与 log-service 的 App\Log\Sanitizer 逐字同规则，改一边要两边一起改；契约 D4：日志库里不得出现口令 / token / 完整手机号 / 验证码）。
 * 写入口对每个字符串字段、diff / detail 结构都过一遍；jdy-log-client 与网关在源头也按同样的规则先脱一遍（双保险）。
 *
 * 规则：
 *  - 结构里键名像口令 / 令牌 / 验证码 / 签名 / 证件 / 卡号的，值一律换成 [REDACTED]（不管值长什么样）；
 *  - 文本里出现的 11 位手机号 → 前 3 后 4（138****1234）；"Bearer xxx" → "Bearer [REDACTED]"；
 *  - 控制字符去掉，按字段上限截断；结构最多 6 层、JSON 最多 8KB。
 */
final class Sanitizer
{
    public const REDACTED = '[REDACTED]';

    // 键名黑名单（不区分大小写，按「包含」或整词匹配）
    // FD3：补驼峰 / 连字符写法（verificationCode、x-api-key、session_key、card_number、id_number…），以 code 结尾一律当验证码（业务码见白名单）
    private const SECRET_KEY_RE = '/(pass(word|wd)?|pwd|secret|token|authori[sz]ation|cookie|session[-_]?(id|key)|signature|^sign$|_sign$|captcha|code$|otp|card[-_]?(no|num)|bank[-_]?(account|card|no)|id[-_]?(card|no|num)|api[-_]?key|private[-_]?key|access[-_]?key|credential|ticket|jwt|cvv|cvc)/i';

    // _code 结尾里这些是业务码，不是验证码，保留
    private const SAFE_CODE_KEYS = ['error_code', 'status_code', 'http_code', 'company_code', 'plan_code', 'edition_code', 'product_code', 'meter_code', 'app_code', 'route_code', 'invite_code_masked'];

    public static function isSecretKey(string $key): bool
    {
        $k = strtolower($key);
        if (in_array($k, self::SAFE_CODE_KEYS, true)) {
            return false;
        }

        return (bool) preg_match(self::SECRET_KEY_RE, $k);
    }

    /** 文本中的手机号打码（前后不能紧挨数字，避免误伤订单号等长数字串里的片段） */
    public static function maskMobiles(string $s): string
    {
        return (string) preg_replace('/(?<!\d)(?:\+?86[-\s]?)?(1[3-9]\d)[-\s]?\d{4}[-\s]?(\d{4})(?!\d)/', '$1****$2', $s);
    }

    /** 单个文本字段：去控制字符、手机号打码、Bearer 令牌打码、截断。空串返回 null */
    public static function text(mixed $v, int $max): ?string
    {
        if ($v === null || is_array($v) || is_object($v)) {
            return null;
        }
        if (is_bool($v)) {
            $v = $v ? '1' : '0';
        }
        $s = (string) $v;
        $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
        if (! mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        }
        $s = (string) preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=|-]+/i', 'Bearer '.self::REDACTED, $s);
        // FD3：自由文本里的「password=…」「access_token=…」「sms_code: …」与裸 JWT
        $s = (string) preg_replace('/\b((?:pass(?:word|wd)?|pwd|[a-z_]*token|secret|api[-_]?key|sms_?code|verify_?code|verification_?code|captcha)\s*[=:]\s*)[^\s&"\',;]+/i', '$1'.self::REDACTED, $s);
        $s = (string) preg_replace('/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*/', self::REDACTED, $s);
        $s = self::maskMobiles($s);
        $s = trim($s);
        if ($s === '') {
            return null;
        }

        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) : $s;
    }

    /** 结构化内容（diff / detail）：递归脱敏 */
    public static function structure(mixed $v, int $depth = 0): mixed
    {
        if ($depth > 6) {
            return '[TRUNCATED]';
        }
        if (is_array($v)) {
            $out = [];
            $n = 0;
            foreach ($v as $k => $item) {
                if (++$n > 200) {
                    $out['_truncated'] = true;
                    break;
                }
                if (is_string($k) && self::isSecretKey($k)) {
                    $out[$k] = self::REDACTED;

                    continue;
                }
                // FD3：[{key|name|field: "sms.secret", value: …}] 这种键值对形状，值也要打码
                if (is_array($item)) {
                    foreach (['key', 'name', 'field'] as $nk) {
                        if (isset($item[$nk]) && is_string($item[$nk]) && self::isSecretKey($item[$nk])) {
                            foreach (['value', 'old', 'new', 'before', 'after'] as $vk) {
                                if (array_key_exists($vk, $item)) {
                                    $item[$vk] = self::REDACTED;
                                }
                            }
                        }
                    }
                }
                if (is_string($k)) {
                    $k = self::maskMobiles($k);
                }
                $out[$k] = self::structure($item, $depth + 1);
            }

            return $out;
        }
        if (is_string($v)) {
            return self::text($v, 1000) ?? '';
        }
        if (is_int($v)) {
            // FD3：数字形式的手机号（{"mobile":13812345678}）同样打码
            $m = self::maskMobiles((string) $v);

            return $m === (string) $v ? $v : $m;
        }
        if (is_float($v) || is_bool($v) || $v === null) {
            return $v;
        }

        return null;
    }

    /** 结构 → 脱敏后的 JSON 串；超长时只留一个截断标记 */
    public static function json(mixed $v, int $maxBytes = 8192): ?string
    {
        if ($v === null || $v === [] || $v === '') {
            return null;
        }
        $clean = self::structure(is_array($v) ? $v : ['value' => $v]);
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($json === false) {
            return null;
        }
        if (strlen($json) > $maxBytes) {
            return json_encode(['_truncated' => true, '_bytes' => strlen($json)]);
        }

        return $json;
    }

    /** 账号规范化（算 account_hash 前）：去空白、小写、+86 / 86 前缀的手机号去前缀。网关与 jdy-log-client 用同一规则 */
    public static function canonicalAccount(string $raw): string
    {
        $s = strtolower(trim($raw));
        $compact = preg_replace('/[\s-]+/', '', $s) ?? $s;
        if (preg_match('/^(?:\+?86)?(1[3-9]\d{9})$/', $compact, $m)) {
            $s = $m[1]; // 手机号：去空格 / 连字符 / +86 前缀
        }

        return $s;
    }

    /** account_hash = HMAC-SHA256(规范化账号, LOG_HASH_KEY)，64 位小写十六进制 */
    public static function accountHash(string $raw, string $key): string
    {
        return hash_hmac('sha256', self::canonicalAccount($raw), $key);
    }

    /** 账号显示用掩码：手机号 3****4；邮箱 a***@域名；其他留首尾各一位 */
    public static function maskAccount(string $raw): string
    {
        $s = trim($raw);
        $compact = preg_replace('/[\s-]+/', '', $s) ?? $s;
        if (preg_match('/^\+?(86)?(1[3-9]\d)\d{4}(\d{4})$/', $compact, $m)) {
            return $m[2].'****'.$m[3];
        }
        if (str_contains($s, '@')) {
            [$local, $domain] = explode('@', $s, 2);

            return mb_substr($local, 0, 1).'***@'.mb_substr($domain, 0, 64);
        }
        $len = mb_strlen($s);
        if ($len <= 2) {
            return '***';
        }

        return mb_substr($s, 0, 1).'***'.mb_substr($s, -1);
    }
}
