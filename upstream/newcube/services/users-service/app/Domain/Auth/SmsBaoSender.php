<?php

namespace App\Domain\Auth;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SmsBaoSender implements SmsSender
{
    /** @var array<string, string> */
    private const STATUS_MESSAGES = [
        '-1' => "\u{77ed}\u{4fe1}\u{53c2}\u{6570}\u{4e0d}\u{5b8c}\u{6574}",
        '-2' => "\u{77ed}\u{4fe1}\u{901a}\u{9053}\u{4e0d}\u{652f}\u{6301}\u{5f53}\u{524d}\u{8bf7}\u{6c42}",
        '30' => "\u{77ed}\u{4fe1}\u{8d26}\u{53f7}\u{5bc6}\u{7801}\u{9519}\u{8bef}",
        '40' => "\u{77ed}\u{4fe1}\u{8d26}\u{53f7}\u{4e0d}\u{5b58}\u{5728}",
        '41' => "\u{77ed}\u{4fe1}\u{8d26}\u{53f7}\u{4f59}\u{989d}\u{4e0d}\u{8db3}",
        '42' => "\u{77ed}\u{4fe1}\u{8d26}\u{53f7}\u{5df2}\u{8fc7}\u{671f}",
        '43' => "\u{77ed}\u{4fe1}\u{8bf7}\u{6c42} IP \u{672a}\u{6388}\u{6743}",
        '50' => "\u{77ed}\u{4fe1}\u{5185}\u{5bb9}\u{5305}\u{542b}\u{654f}\u{611f}\u{8bcd}",
        '51' => "\u{624b}\u{673a}\u{53f7}\u{65e0}\u{6548}",
    ];

    public function send(string $mobile, string $scene, string $code): void
    {
        $user = (string) config('sms.smsbao.user', '');
        $password = (string) config('sms.smsbao.password', '');

        if ($user === '' || $password === '') {
            throw new RuntimeException(__('auth.sms_gateway_unconfigured'));
        }

        $content = $this->buildContent($code);
        $endpoint = rtrim((string) config('sms.smsbao.endpoint', 'http://api.smsbao.com/sms'), '/');

        $response = Http::timeout((int) config('sms.smsbao.timeout', 10))
            ->get($endpoint, [
                'u' => $user,
                'p' => $password,
                'm' => $mobile,
                'c' => $content,
            ]);

        if (! $response->successful()) {
            Log::warning('SMS Bao HTTP request failed', [
                'mobile' => substr($mobile, 0, 3).'****'.substr($mobile, -4), // jdy2-sl: mask mobile
                'scene' => $scene,
                'status' => $response->status(),
            ]);

            throw new RuntimeException(__('auth.sms_send_failed'));
        }

        $result = trim($response->body());
        if ($result === '0') {
            return;
        }

        $message = self::STATUS_MESSAGES[$result] ?? __('auth.sms_send_failed');
        Log::warning('SMS Bao rejected request', [
            'mobile' => substr($mobile, 0, 3).'****'.substr($mobile, -4), // jdy2-sl: mask mobile
            'scene' => $scene,
            'result' => $result,
        ]);

        throw new RuntimeException($message);
    }

    private function buildContent(string $code): string
    {
        $signature = (string) config('sms.smsbao.signature', '天津盛世安泰科技');
        $minutes = max(1, (int) ceil(((int) config('sms.code_ttl_seconds', 300)) / 60));

        return sprintf(
            '【%s】您的验证码是：%s，有效期%d分钟。请勿泄露给他人，如非本人操作请忽略本短信。', // jdy2-sl: sms template
            $signature,
            $code,
            $minutes
        );
    }
}
