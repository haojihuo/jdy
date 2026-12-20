<?php

namespace Tests\Unit;

use App\Domain\Auth\SmsBaoSender;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class SmsBaoSenderTest extends TestCase
{
    public function test_sends_verification_sms_via_smsbao_api(): void
    {
        Config::set('sms.smsbao.user', 'demo_user');
        Config::set('sms.smsbao.password', 'demo_md5');
        Config::set('sms.smsbao.signature', '天津盛世安泰科技');
        Config::set('sms.code_ttl_seconds', 300);

        Http::fake([
            'http://api.smsbao.com/sms*' => Http::response('0'),
        ]);

        $sender = new SmsBaoSender();
        $sender->send('13800138000', 'register', '654321');

        Http::assertSent(function ($request) {
            $url = $request->url();
            if (! str_starts_with($url, 'http://api.smsbao.com/sms')) {
                return false;
            }

            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            return ($query['u'] ?? null) === 'demo_user'
                && ($query['p'] ?? null) === 'demo_md5'
                && ($query['m'] ?? null) === '13800138000'
                && str_contains((string) ($query['c'] ?? ''), '654321')
                && str_contains((string) ($query['c'] ?? ''), '天津盛世安泰科技');
        });
    }

    public function test_throws_when_smsbao_returns_error_code(): void
    {
        Config::set('sms.smsbao.user', 'demo_user');
        Config::set('sms.smsbao.password', 'demo_md5');

        Http::fake([
            'http://api.smsbao.com/sms*' => Http::response('41'),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("\u{77ed}\u{4fe1}\u{8d26}\u{53f7}\u{4f59}\u{989d}\u{4e0d}\u{8db3}");

        (new SmsBaoSender())->send('13800138000', 'register', '654321');
    }
}
