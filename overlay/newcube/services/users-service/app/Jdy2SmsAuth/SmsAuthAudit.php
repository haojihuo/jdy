<?php

namespace App\Jdy2SmsAuth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * jdy2 overlay 新增文件（SL 包）：短信登录 / 找回密码的审计日志。
 *
 * 每一次发码、验码、签发 token、重置密码都写一行 jdy2_sms_auth_logs，同时写一条应用日志（jdy2_sms_auth.*）。
 * 手机号只存掩码 + HMAC（密钥 APP_KEY），验证码、密码、token 一律不写。
 * 写库失败不影响主流程，只记应用日志。
 *
 * XS（RS P1-1）：异常一律不把 getMessage() 原样落库 / 写日志 —— 短信宝是 GET 请求，u / p / m / c 都在 query 里，
 * Guzzle 的连接异常文案会带上完整 URL（含短信宝账号、MD5 口令、完整手机号）。调用方用 describeFailure() 只记分类码；
 * 落库前 detail 还会再过一遍 sanitize()（URL、query 口令、11 位手机号、长十六进制串）兜底。
 */
final class SmsAuthAudit
{
    /**
     * @param  array{scene?: ?string, mobile?: ?string, user_id?: ?int, company_id?: ?int, client?: ?string, ip?: ?string, user_agent?: ?string, detail?: ?string}  $ctx
     */
    public static function log(string $event, string $result, array $ctx = []): void
    {
        $mobile = isset($ctx['mobile']) ? (string) $ctx['mobile'] : '';
        $row = [
            'event' => $event,
            'scene' => $ctx['scene'] ?? null,
            'result' => mb_substr($result, 0, 48),
            'mobile_masked' => $mobile !== '' ? self::mask($mobile) : null,
            'mobile_hash' => $mobile !== '' ? self::mobileHash($mobile) : null,
            'user_id' => isset($ctx['user_id']) && $ctx['user_id'] > 0 ? (int) $ctx['user_id'] : null,
            'company_id' => isset($ctx['company_id']) && $ctx['company_id'] > 0 ? (int) $ctx['company_id'] : null,
            'client' => isset($ctx['client']) ? mb_substr((string) $ctx['client'], 0, 16) : null,
            'client_ip' => isset($ctx['ip']) ? mb_substr((string) $ctx['ip'], 0, 64) : null,
            'user_agent' => isset($ctx['user_agent']) ? mb_substr((string) $ctx['user_agent'], 0, 255) : null,
            'detail' => isset($ctx['detail']) ? mb_substr(self::sanitize((string) $ctx['detail']), 0, 255) : null,
            'created_at' => now(),
        ];

        Log::info('jdy2_sms_auth.'.$event, array_filter([
            'result' => $row['result'], 'scene' => $row['scene'], 'mobile' => $row['mobile_masked'],
            'user_id' => $row['user_id'], 'company_id' => $row['company_id'], 'client' => $row['client'], 'ip' => $row['client_ip'],
        ], static fn ($v) => $v !== null));

        try {
            DB::table('jdy2_sms_auth_logs')->insert($row);
        } catch (Throwable $e) {
            // 写库异常的文案里有整条 SQL 和绑定值，只记类名和 SQLSTATE
            Log::warning('jdy2_sms_auth.audit_write_failed', ['event' => $event, 'error' => self::errorClass($e), 'sqlstate' => (string) $e->getCode()]);
        }
    }

    /**
     * 异常 → 可以落库的分类码（不含 URL、口令、手机号）。
     *   channel_connect_failed:<类名>   连不上短信通道（DNS / 超时 / 拒绝连接）
     *   channel_http_error:<状态码>      通道回了非 2xx
     *   channel_rejected:<短信宝状态说明> 短信宝回了已知的错误码（文案是上游固定的中文，例如「短信账号余额不足」）
     *   validation:<字段,...>            上游账号状态校验（冻结 / 待激活等）
     *   error:<类名>                      其它
     */
    public static function describeFailure(Throwable $e): string
    {
        if ($e instanceof ConnectionException || $e instanceof \GuzzleHttp\Exception\ConnectException
            || $e instanceof \Psr\Http\Client\NetworkExceptionInterface) {
            return 'channel_connect_failed:'.self::errorClass($e);
        }
        if ($e instanceof RequestException) {
            return 'channel_http_error:'.(int) $e->response->status();
        }
        if ($e instanceof ValidationException) {
            return 'validation:'.mb_substr(implode(',', array_map('strval', array_keys($e->errors()))), 0, 120);
        }
        $msg = trim($e->getMessage());
        if ($msg !== '' && in_array($msg, self::knownChannelMessages(), true)) {
            return 'channel_rejected:'.$msg;
        }

        return 'error:'.self::errorClass($e);
    }

    /**
     * 落库 / 写日志前的兜底脱敏：任何 URL 整段换掉，query 风格的口令键置星，11 位手机号只留前 3 后 4，32 位以上十六进制串（MD5 口令）换掉。
     */
    public static function sanitize(string $text): string
    {
        $text = (string) preg_replace('#[a-z][a-z0-9+.\-]*://\S+#i', '[url]', $text);
        $text = (string) preg_replace('/(^|[?&;,\s])(u|p|m|c|user|username|password|pass|pwd|passwd|token|key|secret|sign|mobile|phone)=[^&\s]*/i', '$1$2=***', $text);
        $text = (string) preg_replace('/(?<!\d)(1\d{2})\d{4}(\d{4})(?!\d)/', '$1****$2', $text);

        return (string) preg_replace('/(?<![0-9a-f])[0-9a-f]{32,}(?![0-9a-f])/i', '[hex]', $text);
    }

    public static function errorClass(Throwable $e): string
    {
        $class = get_class($e);
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }

    /** @return list<string> 短信宝 / 上游 SmsBaoSender 固定的失败文案（不含任何变量），可以原样落库 */
    private static function knownChannelMessages(): array
    {
        return [
            '短信参数不完整', '短信通道不支持当前请求', '短信账号密码错误', '短信账号不存在', '短信账号余额不足',
            '短信账号已过期', '短信请求 IP 未授权', '短信内容包含敏感词', '手机号无效',
            (string) __('auth.sms_send_failed'), (string) __('auth.sms_gateway_unconfigured'),
        ];
    }

    public static function mask(string $mobile): string
    {
        return strlen($mobile) >= 7 ? substr($mobile, 0, 3).'****'.substr($mobile, -4) : '***';
    }

    public static function mobileHash(string $mobile): string
    {
        return hash_hmac('sha256', 'mobile|'.$mobile, (string) config('app.key', ''));
    }
}
