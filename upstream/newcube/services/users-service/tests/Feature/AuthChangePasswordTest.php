<?php

namespace Tests\Feature;

use App\Models\SmsVerificationCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Tests\TestCase;

class AuthChangePasswordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sms.fixed_code' => '123456',
            'sms.driver' => 'log',
        ]);
    }

    public function test_change_password_updates_password_and_keeps_current_token(): void
    {
        $user = User::factory()->create([
            'mobile' => '13800138111',
            'password' => 'oldpass123',
        ]);
        $otherToken = $user->createToken('other');
        $current = $user->createToken('auth');
        $currentToken = $current->plainTextToken;

        $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138111',
            'scene' => 'change_password',
        ], [
            'Authorization' => 'Bearer '.$currentToken,
        ])->assertOk();

        $response = $this->postJson('/api/v1/auth/change-password', [
            'mobile' => '13800138111',
            'code' => '123456',
            'password' => 'newpass123',
        ], [
            'Authorization' => 'Bearer '.$currentToken,
        ]);

        $response->assertOk()
            ->assertJsonPath('message', "\u{5bc6}\u{7801}\u{4fee}\u{6539}\u{6210}\u{529f}");

        $user->refresh();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('newpass123', $user->password));
        $this->assertSame(1, $user->tokens()->count());
        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $otherToken->accessToken->id,
        ]);
    }

    public function test_change_password_rejects_mismatched_mobile(): void
    {
        $user = User::factory()->create([
            'mobile' => '13800138222',
            'password' => 'oldpass123',
        ]);
        $token = $user->createToken('auth')->plainTextToken;

        $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138222',
            'scene' => 'change_password',
        ], [
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();

        $response = $this->postJson('/api/v1/auth/change-password', [
            'mobile' => '13800138999',
            'code' => '123456',
            'password' => 'newpass123',
        ], [
            'Authorization' => 'Bearer '.$token,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['mobile']);
    }

    public function test_change_password_requires_authentication(): void
    {
        $response = $this->postJson('/api/v1/auth/change-password', [
            'mobile' => '13800138333',
            'code' => '123456',
            'password' => 'newpass123',
        ]);

        $response->assertUnauthorized();
    }

    public function test_send_sms_requires_authentication_for_change_password(): void
    {
        $smsLog = $this->captureSmsLog();

        $response = $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138444',
            'scene' => 'change_password',
        ]);

        $response->assertUnauthorized();
        $this->assertDatabaseCount('sms_verification_codes', 0);
        $this->assertSmsNotSent($smsLog);
    }

    public function test_change_password_with_current_password_requires_must_change_flag(): void
    {
        config(['sms.driver' => 'smsbao', 'sms.smsbao.user' => 'u', 'sms.smsbao.password' => 'p']); // jdy2-g3: sms ready for this test
        $user = User::factory()->create([
            'mobile' => '13800138500',
            'password' => 'initpass1',
            'must_change_password' => false,
        ]);
        $token = $user->createToken('auth')->plainTextToken;
        $hash = $user->password;

        $response = $this->postJson('/api/v1/auth/change-password', [
            'current_password' => 'initpass1',
            'password' => 'newpass123',
        ], [
            'Authorization' => 'Bearer '.$token,
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'AUTH_PASSWORD_SMS_REQUIRED')
            ->assertJsonPath('errors.current_password.0', "\u{5f53}\u{524d}\u{8d26}\u{53f7}\u{9700}\u{901a}\u{8fc7}\u{77ed}\u{4fe1}\u{9a8c}\u{8bc1}\u{7801}\u{4fee}\u{6539}\u{5bc6}\u{7801}");

        $user->refresh();
        $this->assertSame($hash, $user->password);
        $this->assertFalse($user->must_change_password);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_change_password_with_current_password_rejects_same_password(): void
    {
        $user = User::factory()->create([
            'mobile' => '13800138501',
            'password' => 'initpass1',
            'must_change_password' => true,
        ]);
        $token = $user->createToken('auth')->plainTextToken;
        $hash = $user->password;

        $response = $this->postJson('/api/v1/auth/change-password', [
            'current_password' => 'initpass1',
            'password' => 'initpass1',
        ], [
            'Authorization' => 'Bearer '.$token,
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'AUTH_PASSWORD_SAME')
            ->assertJsonPath('errors.password.0', "\u{65b0}\u{5bc6}\u{7801}\u{4e0d}\u{80fd}\u{4e0e}\u{5f53}\u{524d}\u{5bc6}\u{7801}\u{76f8}\u{540c}");

        $user->refresh();
        $this->assertSame($hash, $user->password);
        $this->assertTrue($user->must_change_password);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_change_password_with_current_password_rejects_wrong_password(): void
    {
        $user = User::factory()->create([
            'mobile' => '13800138502',
            'password' => 'initpass1',
            'must_change_password' => true,
        ]);
        $token = $user->createToken('auth')->plainTextToken;
        $hash = $user->password;

        $response = $this->postJson('/api/v1/auth/change-password', [
            'current_password' => 'wrongpass',
            'password' => 'newpass123',
        ], [
            'Authorization' => 'Bearer '.$token,
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'AUTH_PASSWORD_WRONG')
            ->assertJsonPath('errors.current_password.0', "\u{5f53}\u{524d}\u{5bc6}\u{7801}\u{9519}\u{8bef}");

        $user->refresh();
        $this->assertSame($hash, $user->password);
        $this->assertTrue($user->must_change_password);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_change_password_with_current_password_clears_must_change_flag(): void
    {
        $user = User::factory()->create([
            'mobile' => '13800138503',
            'password' => 'initpass1',
            'must_change_password' => true,
        ]);
        $token = $user->createToken('auth')->plainTextToken;

        $response = $this->postJson('/api/v1/auth/change-password', [
            'current_password' => 'initpass1',
            'password' => 'newpass123',
        ], [
            'Authorization' => 'Bearer '.$token,
        ]);

        $response->assertOk()
            ->assertJsonPath('message', "\u{5bc6}\u{7801}\u{4fee}\u{6539}\u{6210}\u{529f}");

        $user->refresh();
        $this->assertFalse($user->must_change_password);
        $this->assertTrue(Hash::check('newpass123', $user->password));
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_change_password_sms_sends_only_to_the_authenticated_mobile(): void
    {
        $smsLog = $this->captureSmsLog();
        $user = User::factory()->create([
            'mobile' => '13800138601',
            'password' => 'oldpass123',
        ]);
        $token = $user->createToken('auth')->plainTextToken;

        $response = $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138601',
            'scene' => 'change_password',
        ], [
            'Authorization' => 'Bearer '.$token,
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('sms_verification_codes', [
            'mobile' => '13800138601',
            'scene' => 'change_password',
        ]);
        $this->assertTrue($smsLog->hasInfo([
            'message' => 'SMS verification code sent',
            'context' => [
                'mobile' => '13800138601',
                'scene' => 'change_password',
                'code' => '123456',
            ],
        ]));
    }

    public function test_change_password_sms_rejects_a_different_registered_mobile(): void
    {
        $smsLog = $this->captureSmsLog();
        $user = User::factory()->create([
            'mobile' => '13800138602',
            'password' => 'oldpass123',
        ]);
        User::factory()->create([
            'mobile' => '13800138603',
            'password' => 'oldpass123',
        ]);
        $token = $user->createToken('auth')->plainTextToken;

        $response = $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138603',
            'scene' => 'change_password',
        ], [
            'Authorization' => 'Bearer '.$token,
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'AUTH_MOBILE_MISMATCH')
            ->assertJsonPath('errors.mobile.0', "\u{624b}\u{673a}\u{53f7}\u{4e0e}\u{5f53}\u{524d}\u{8d26}\u{53f7}\u{4e0d}\u{4e00}\u{81f4}");

        $this->assertSame(0, SmsVerificationCode::query()->where('mobile', '13800138603')->count());
        $this->assertSame(0, SmsVerificationCode::query()->where('scene', 'change_password')->count());
        $this->assertSmsNotSent($smsLog, '13800138603');
    }

    public function test_change_password_sms_requires_mobile(): void
    {
        $smsLog = $this->captureSmsLog();
        $user = User::factory()->create([
            'mobile' => '13800138604',
            'password' => 'oldpass123',
        ]);
        $token = $user->createToken('auth')->plainTextToken;

        $response = $this->postJson('/api/v1/auth/sms/send', [
            'scene' => 'change_password',
        ], [
            'Authorization' => 'Bearer '.$token,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['mobile']);
        $this->assertSame(0, SmsVerificationCode::query()->count());
        $this->assertSmsNotSent($smsLog);
    }

    public function test_change_password_sms_rejects_when_the_account_has_no_bound_mobile(): void
    {
        $smsLog = $this->captureSmsLog();
        $user = User::factory()->create([
            'mobile' => null,
            'password' => 'oldpass123',
        ]);
        $token = $user->createToken('auth')->plainTextToken;

        $response = $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138605',
            'scene' => 'change_password',
        ], [
            'Authorization' => 'Bearer '.$token,
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'AUTH_MOBILE_MISMATCH');
        $this->assertSame(0, SmsVerificationCode::query()->count());
        $this->assertSmsNotSent($smsLog, '13800138605');
    }

    private function captureSmsLog(): TestHandler
    {
        $handler = new TestHandler();
        Log::getLogger()->pushHandler($handler);

        return $handler;
    }

    private function assertSmsNotSent(TestHandler $handler, ?string $mobile = null): void
    {
        $sent = $handler->hasRecordThatPasses(function ($record) use ($mobile): bool {
            if ($record->message !== 'SMS verification code sent') {
                return false;
            }

            if ($mobile === null) {
                return true;
            }

            return ($record->context['mobile'] ?? null) === $mobile;
        }, Level::Info);

        $this->assertFalse($sent);
    }
}
