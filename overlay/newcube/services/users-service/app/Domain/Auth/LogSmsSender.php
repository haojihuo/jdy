<?php

namespace App\Domain\Auth;

use Illuminate\Support\Facades\Log;

/**
 * jdy2 平台后台 W1（overlay 整文件覆盖上游，A3 LG0 / 契约 product/22 D4）：SMS_DRIVER=log 时的「假发送」。
 * 上游把完整手机号和验证码写进 laravel.log；这里只记打码后的手机号（138****5678）和场景，**不记验证码**。
 * 开发联调要看验证码请用真实短信通道或 users-service 的测试替身，不要从日志里取。
 */
class LogSmsSender implements SmsSender
{
    public function send(string $mobile, string $scene, string $code): void
    {
        Log::info('SMS verification code sent (log driver, code not logged)', [
            'mobile' => self::mask($mobile),
            'scene' => $scene,
        ]);
    }

    public static function mask(string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', $mobile) ?? '';
        if (strlen($digits) >= 7) {
            return substr($digits, 0, 3).'****'.substr($digits, -4);
        }

        return '***';
    }
}
