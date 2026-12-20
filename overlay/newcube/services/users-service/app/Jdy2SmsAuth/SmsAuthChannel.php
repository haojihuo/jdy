<?php

namespace App\Jdy2SmsAuth;

use App\Domain\Auth\SmsSender;

/**
 * jdy2 overlay 新增文件（SL 包）：短信通道是否「已开通」，以及真正发出去。
 *
 * 已开通 =
 *   - SMS_DRIVER=smsbao 且 SMS_BAO_USER / SMS_BAO_PASSWORD 都填了；或
 *   - 本地联调：SMS_DRIVER=log 且 JDY2_SMS_ALLOW_LOG_CHANNEL=true 且 APP_ENV 不是 production（验证码只进日志）。
 * 其余情况一律「未开通」：接口回 503 SMS_CHANNEL_UNAVAILABLE「短信服务未开通」，不生成验证码、不落记录。
 *
 * 发送走容器里的上游 SmsSender（外面已经被计费包套了 MeteredSmsSender；登录前没有企业，不计费），
 * 正文是上游短信宝的验证码模板。固定验证码（SMS_FIXED_CODE）与这里无关：验证码由 SmsAuthService 自己随机生成。
 */
final class SmsAuthChannel
{
    public function ready(): bool
    {
        $driver = (string) config('sms.driver', 'log');
        if ($driver === 'smsbao') {
            return (string) config('sms.smsbao.user', '') !== '' && (string) config('sms.smsbao.password', '') !== '';
        }
        if ($driver === 'log') {
            return (bool) config('jdy2_sms_auth.allow_log_channel', false) && ! app()->environment('production');
        }

        return false;
    }

    /**
     * @throws \RuntimeException 通道拒绝 / 网络失败
     */
    public function deliver(string $mobile, string $scene, string $code): void
    {
        app(SmsSender::class)->send($mobile, $scene, $code);
    }
}
