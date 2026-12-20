<?php

namespace App\Jdy2Notify;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（合作伙伴 I 包；契约 product/13 §6.5、Z16）：发一条「通知类」短信。
 *
 * 为什么不走上游 SmsSender：那个接口只有 send(mobile, scene, code)，正文写死成验证码模板；通知短信要自定义正文。
 * 这里直接用短信宝同一套 HTTP 接口（地址、账号、签名都读上游 config/sms.php），不改上游任何类，
 * 也不会经过 MeteredSmsSender（那个是验证码的计数，按 X-Company-Id 记；通知短信按 bill_company_id 显式记）。
 *
 * 结果（永远不抛异常，partner-service 拿到 sent=false 只记「未发送」）：
 *   ['sent' => true,  'segments' => n]
 *   ['sent' => false, 'reason' => NOT_CONFIGURED | NO_PHONE | RATE_LIMITED | SEND_FAILED, 'detail' => ?]
 * 计费（契约 Z16）：平台系统通知不传 bill_company_id，不计；用户主动发起的由调用方传发起方企业，发成功后按条数记 sms。
 */
final class NotifySmsService
{
    /** 短信宝的返回码（同上游 SmsBaoSender） */
    private const STATUS = [
        '-1' => '参数不完整', '-2' => '通道不支持当前请求', '30' => '账号密码错误', '40' => '账号不存在',
        '41' => '余额不足', '42' => '账号已过期', '43' => 'IP 未授权', '50' => '内容含敏感词', '51' => '手机号无效',
    ];

    public static function configured(): bool
    {
        return (string) config('sms.driver', 'log') === 'smsbao'
            && (string) config('sms.smsbao.user', '') !== ''
            && (string) config('sms.smsbao.password', '') !== '';
    }

    /** 手机号：直接给的优先；否则按 user_id 查 users.mobile。只认中国大陆 11 位手机号。 */
    public static function resolvePhone(?string $phone, ?int $userId): ?string
    {
        $phone = $phone !== null ? preg_replace('/\s+/', '', $phone) : null;
        if (($phone === null || $phone === '') && $userId !== null && $userId > 0) {
            try {
                $phone = (string) (User::query()->whereKey($userId)->value('mobile') ?? '');
            } catch (Throwable $e) {
                Log::warning('jdy2_notify_sms.user_lookup_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
                $phone = '';
            }
        }

        return is_string($phone) && preg_match('/^1[3-9]\d{9}$/', $phone) === 1 ? $phone : null;
    }

    /**
     * 渲染正文：模板里的 {key} 换成变量值；变量去掉【】（防止冒充签名）和控制字符、截到 var_max_chars；最前面加签名。
     *
     * @param  array<string, mixed>  $vars
     */
    public static function render(string $template, array $vars): string
    {
        $templates = (array) config('jdy2_notify_sms.templates', []);
        $body = (string) ($templates[$template] ?? $templates['default'] ?? '{title}，请登录平台查看详情。');
        $max = max(4, (int) config('jdy2_notify_sms.var_max_chars', 40));
        $body = (string) preg_replace_callback('/\{([a-zA-Z0-9_]{1,32})\}/', static function (array $m) use ($vars, $max): string {
            $v = $vars[$m[1]] ?? '';
            $v = is_scalar($v) ? (string) $v : '';
            $v = (string) preg_replace('/[\x00-\x1f\x7f【】\[\]]/u', '', $v);

            return mb_substr(trim($v), 0, $max);
        }, $body);
        $sig = trim((string) config('sms.smsbao.signature', ''));
        $text = ($sig !== '' ? '【'.$sig.'】' : '').$body;

        return mb_substr($text, 0, max(20, (int) config('jdy2_notify_sms.max_chars', 300)));
    }

    /** 计费条数：70 字以内 1 条，长短信按 67 字一条（运营商拆分规则） */
    public static function segments(string $text): int
    {
        $n = mb_strlen($text);

        return $n <= 70 ? 1 : (int) ceil($n / 67);
    }

    /**
     * @param  array<string, mixed>  $vars
     * @return array<string, mixed>
     */
    public static function send(?string $phone, ?int $userId, string $template, array $vars, int $billCompanyId = 0, string $refId = '', bool $dryRun = false): array
    {
        $configured = self::configured();
        if ($dryRun) {
            return ['sent' => false, 'reason' => 'DRY_RUN', 'configured' => $configured];
        }
        if (! $configured) {
            // 通道没配置：照契约返回未发送，不报错；正文不进日志（可能含客户信息），只记模板名
            Log::info('jdy2_notify_sms.not_configured', ['template' => $template, 'user_id' => $userId]);

            return ['sent' => false, 'reason' => 'NOT_CONFIGURED'];
        }
        $mobile = self::resolvePhone($phone, $userId);
        if ($mobile === null) {
            return ['sent' => false, 'reason' => 'NO_PHONE'];
        }
        $limit = max(1, (int) config('jdy2_notify_sms.per_phone_hourly', 10));
        try {
            $key = 'jdy2:notify-sms:'.sha1($mobile).':'.date('YmdH');
            Cache::add($key, 0, 3700);
            if ((int) Cache::increment($key) > $limit) {
                Log::warning('jdy2_notify_sms.rate_limited', ['mobile' => self::mask($mobile), 'template' => $template]);

                return ['sent' => false, 'reason' => 'RATE_LIMITED'];
            }
        } catch (Throwable) {
            // 缓存不可用不拦
        }

        $text = self::render($template, $vars);
        try {
            $r = Http::timeout((int) config('sms.smsbao.timeout', 10))->get(
                rtrim((string) config('sms.smsbao.endpoint', 'http://api.smsbao.com/sms'), '/'),
                ['u' => (string) config('sms.smsbao.user'), 'p' => (string) config('sms.smsbao.password'), 'm' => $mobile, 'c' => $text]
            );
            $code = trim($r->body());
            if (! $r->successful() || $code !== '0') {
                $detail = self::STATUS[$code] ?? ('HTTP '.$r->status());
                Log::warning('jdy2_notify_sms.rejected', ['mobile' => self::mask($mobile), 'template' => $template, 'result' => $code]);

                return ['sent' => false, 'reason' => 'SEND_FAILED', 'detail' => $detail];
            }
        } catch (Throwable $e) {
            Log::warning('jdy2_notify_sms.exception', ['mobile' => self::mask($mobile), 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return ['sent' => false, 'reason' => 'SEND_FAILED', 'detail' => 'exception'];
        }

        $segments = self::segments($text);
        if ($billCompanyId > 0 && class_exists(\App\Jdy2Billing\BillingGate::class)) {
            // 只记不拦（事已经做了）；billing 不可用时 BillingGate 记待补账
            \App\Jdy2Billing\BillingGate::record($billCompanyId, 'sms', $segments,
                'notify-sms:'.sha1($billCompanyId.'|'.($refId !== '' ? $refId : $mobile.'|'.$text.'|'.date('YmdHi'))), 0,
                ['ref_type' => 'notify_sms', 'ref_id' => $refId !== '' ? mb_substr($refId, 0, 64) : $template]);
        }

        return ['sent' => true, 'segments' => $segments];
    }

    private static function mask(string $mobile): string
    {
        return substr($mobile, 0, 3).'****'.substr($mobile, -4);
    }
}
