<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuthSmsSendAuthorizationForwardTest extends TestCase
{
    public function test_change_password_sms_forwards_authorization_to_users_service(): void
    {
        config([
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
        ]);

        Http::fake(function (Request $request) {
            if ($request->url() === 'http://users.stub/api/v1/auth/sms/send' && $request->method() === 'POST') {
                return Http::response([
                    'message' => 'ok',
                    'expires_in' => 300,
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$request->url()], 500);
        });

        $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138611',
            'scene' => 'change_password',
        ], [
            'Authorization' => 'Bearer test-token',
        ])->assertOk();

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'http://users.stub/api/v1/auth/sms/send'
                && $request->method() === 'POST'
                && ($request->header('Authorization')[0] ?? '') === 'Bearer test-token'
                && ($request->data()['mobile'] ?? null) === '13800138611'
                && ($request->data()['scene'] ?? null) === 'change_password';
        });
    }

    public function test_register_sms_still_posts_without_requiring_authorization(): void
    {
        config([
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
        ]);

        Http::fake(function (Request $request) {
            if ($request->url() === 'http://users.stub/api/v1/auth/sms/send') {
                return Http::response([
                    'message' => 'ok',
                    'expires_in' => 300,
                ], 200);
            }

            return Http::response(['message' => 'unexpected url '.$request->url()], 500);
        });

        $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138612',
            'scene' => 'register',
        ])->assertOk();

        Http::assertSent(function (Request $request): bool {
            $authorization = $request->header('Authorization')[0] ?? '';

            return $request->url() === 'http://users.stub/api/v1/auth/sms/send'
                && $authorization === ''
                && ($request->data()['scene'] ?? null) === 'register';
        });
    }
}
