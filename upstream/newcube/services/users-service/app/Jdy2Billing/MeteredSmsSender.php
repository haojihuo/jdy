<?php

namespace App\Jdy2Billing;

use App\Domain\Auth\SmsSender;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：验证码短信计数（契约 §3 sms，执行方 users-service）。
 *
 * 包在上游 SmsSender 外面（Jdy2BillingServiceProvider 里 extend 绑定），不改上游发送代码：
 * 内层真正发出去之后，按条向 billing 记一笔（BillingGate::record：不带 strict 的 commit，超额也照记，从不拦）。
 * 幂等键由「企业 + 手机号 + 场景 + 验证码」算出：同一条短信的记账重试只记一次，每次新发的验证码都不同、各记一条。
 *
 * 只记不拦：验证码是登录 / 注册 / 找回 / 改密码的必经之路，按套餐拦会把人锁在门外（免费版 sms=0）。
 * 归属企业取请求头 X-Company-Id（网关对已登录请求会带上）；注册、找回密码这类登录前的场景没有企业，算平台成本，不记。
 * billing 不可用时放行并记待补账（PendingUsage）。
 */
final class MeteredSmsSender implements SmsSender
{
    public function __construct(private readonly SmsSender $inner) {}

    public function send(string $mobile, string $scene, string $code): void
    {
        $this->inner->send($mobile, $scene, $code);

        $request = app()->bound('request') ? app('request') : null;
        $companyId = $request !== null ? (int) $request->headers->get('X-Company-Id', 0) : 0;
        if ($companyId <= 0) {
            return;
        }
        $userId = (int) $request->headers->get('X-User-Id', 0);
        BillingGate::record($companyId, 'sms', 1, 'sms:'.sha1($companyId.'|'.$mobile.'|'.$scene.'|'.$code), $userId, [
            'ref_type' => 'sms_verification',
            'ref_id' => $scene,
        ]);
    }

    public function inner(): SmsSender
    {
        return $this->inner;
    }
}
