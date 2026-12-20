<?php

namespace Tests\Feature;

use App\Models\SmsVerificationCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthSmsTest extends TestCase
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

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_send_sms_for_register(): void
    {
        $response = $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138088',
            'scene' => 'register',
        ]);

        $response->assertOk()
            ->assertJsonPath('message', "\u{9a8c}\u{8bc1}\u{7801}\u{5df2}\u{53d1}\u{9001}")
            ->assertJsonStructure(['expires_in']);

        $this->assertDatabaseHas('sms_verification_codes', [
            'mobile' => '13800138088',
            'scene' => 'register',
        ]);
    }

    public function test_send_sms_rejects_registered_mobile_for_register_scene(): void
    {
        User::factory()->create(['mobile' => '13800138001']);

        $response = $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138001',
            'scene' => 'register',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['mobile']);
    }

    public function test_send_sms_requires_existing_mobile_for_reset_password(): void
    {
        $response = $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138099',
            'scene' => 'reset_password',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['mobile']);
    }

    public function test_register_requires_valid_sms_code(): void
    {
        $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138077',
            'scene' => 'register',
        ])->assertOk();

        $response = $this->postJson('/api/v1/auth/register', [
            'username' => 'smsuser01',
            'mobile' => '13800138077',
            'code' => '123456',
            'password' => 'test123456',
        ]);

        $response->assertCreated()
            ->assertJsonPath('username', 'smsuser01');

        $this->assertDatabaseHas('users', [
            'username' => 'smsuser01',
            'mobile' => '13800138077',
        ]);
    }

    public function test_register_rejects_invalid_sms_code(): void
    {
        $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138066',
            'scene' => 'register',
        ])->assertOk();

        $response = $this->postJson('/api/v1/auth/register', [
            'username' => 'smsuser02',
            'mobile' => '13800138066',
            'code' => '000000',
            'password' => 'test123456',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    }

    public function test_reset_password_updates_password_and_revokes_tokens(): void
    {
        $user = User::factory()->create([
            'mobile' => '13800138055',
            'password' => 'oldpass123',
        ]);
        $user->createToken('auth');

        $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => '13800138055',
            'scene' => 'reset_password',
        ])->assertOk();

        $response = $this->postJson('/api/v1/auth/reset-password', [
            'mobile' => '13800138055',
            'code' => '123456',
            'password' => 'newpass123',
        ]);

        $response->assertOk()
            ->assertJsonPath('message', "\u{5bc6}\u{7801}\u{91cd}\u{7f6e}\u{6210}\u{529f}");

        $user->refresh();
        $this->assertTrue(Hash::check('newpass123', $user->password));
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_first_wrong_reset_code_stays_usable(): void
    {
        $mobile = '13800138101';
        $this->makeResetUser($mobile);
        $this->sendSms($mobile, 'reset_password');

        $response = $this->resetPassword($mobile, '000000');

        $response->assertStatus(422)
            ->assertJsonPath('code', 'AUTH_SMS_INVALID');

        $record = $this->latestCode($mobile, 'reset_password');
        $this->assertSame(1, (int) $record->failed_attempts);
        $this->assertNull($record->used_at);
    }

    public function test_four_wrong_reset_codes_do_not_invalidate(): void
    {
        $mobile = '13800138102';
        $this->makeResetUser($mobile);
        $this->sendSms($mobile, 'reset_password');

        foreach (['000000', '111111', '222222', '333333'] as $code) {
            $this->resetPassword($mobile, $code)
                ->assertStatus(422)
                ->assertJsonPath('code', 'AUTH_SMS_INVALID');
        }

        $record = $this->latestCode($mobile, 'reset_password');
        $this->assertSame(4, (int) $record->failed_attempts);
        $this->assertNull($record->used_at);
    }

    public function test_fifth_wrong_reset_code_expires_the_challenge(): void
    {
        $mobile = '13800138103';
        $this->makeResetUser($mobile);
        $this->sendSms($mobile, 'reset_password');
        $this->failResetUntilLocked($mobile);

        $record = $this->latestCode($mobile, 'reset_password');
        $this->assertSame(5, (int) $record->failed_attempts);
        $this->assertNotNull($record->used_at);
    }

    public function test_sixth_wrong_reset_code_stays_exceeded(): void
    {
        $mobile = '13800138104';
        $this->makeResetUser($mobile);
        $this->sendSms($mobile, 'reset_password');
        $this->failResetUntilLocked($mobile);

        $this->resetPassword($mobile, '555555')
            ->assertStatus(429)
            ->assertJsonPath('code', 'AUTH_SMS_ATTEMPTS_EXCEEDED');
    }

    public function test_correct_code_is_rejected_after_attempt_limit(): void
    {
        $mobile = '13800138105';
        $user = $this->makeResetUser($mobile);
        $this->sendSms($mobile, 'reset_password');
        $this->failResetUntilLocked($mobile);

        $this->resetPassword($mobile, '123456')
            ->assertStatus(429)
            ->assertJsonPath('code', 'AUTH_SMS_ATTEMPTS_EXCEEDED');

        $user->refresh();
        $this->assertTrue(Hash::check('oldpass123', $user->password));
    }

    public function test_new_code_works_after_attempt_limit(): void
    {
        $mobile = '13800138106';
        $user = $this->makeResetUser($mobile);
        $start = now();
        Carbon::setTestNow($start);
        $this->sendSms($mobile, 'reset_password');
        $this->failResetUntilLocked($mobile);
        $oldId = $this->latestCode($mobile, 'reset_password')->id;

        Carbon::setTestNow($start->copy()->addSeconds(61));
        $this->sendSms($mobile, 'reset_password')->assertOk();

        $fresh = $this->latestCode($mobile, 'reset_password');
        $this->assertNotSame($oldId, $fresh->id);
        $this->assertSame(0, (int) $fresh->failed_attempts);
        $this->assertNull($fresh->used_at);
        $this->assertNotNull(SmsVerificationCode::query()->find($oldId)?->used_at);

        $this->resetPassword($mobile, '123456')->assertOk();
        $user->refresh();
        $this->assertTrue(Hash::check('newpass123', $user->password));
    }

    public function test_resend_invalidates_the_previous_code(): void
    {
        $mobile = '13800138107';
        $this->makeResetUser($mobile);
        $start = now();
        Carbon::setTestNow($start);
        config(['sms.fixed_code' => '111111']);
        $this->sendSms($mobile, 'reset_password');
        $oldId = $this->latestCode($mobile, 'reset_password')->id;

        Carbon::setTestNow($start->copy()->addSeconds(61));
        config(['sms.fixed_code' => '222222']);
        $this->sendSms($mobile, 'reset_password')->assertOk();

        $this->assertNotNull(SmsVerificationCode::query()->find($oldId)?->used_at);
        $this->resetPassword($mobile, '111111')
            ->assertStatus(422)
            ->assertJsonPath('code', 'AUTH_SMS_INVALID');
        $this->resetPassword($mobile, '222222')->assertOk();
    }

    public function test_expired_code_is_rejected(): void
    {
        $mobile = '13800138108';
        $this->makeResetUser($mobile);
        $start = now();
        Carbon::setTestNow($start);
        $this->sendSms($mobile, 'reset_password');

        Carbon::setTestNow($start->copy()->addSeconds(301));

        $this->resetPassword($mobile, '123456')
            ->assertStatus(422)
            ->assertJsonPath('code', 'AUTH_SMS_INVALID');
    }

    public function test_register_scene_locks_after_five_wrong_codes(): void
    {
        $mobile = '13800138109';
        $this->sendSms($mobile, 'register');

        foreach (['000000', '111111', '222222', '333333'] as $code) {
            $this->register($mobile, $code)
                ->assertStatus(422)
                ->assertJsonPath('code', 'AUTH_SMS_INVALID');
        }

        $this->register($mobile, '444444')
            ->assertStatus(429)
            ->assertJsonPath('code', 'AUTH_SMS_ATTEMPTS_EXCEEDED');

        $record = $this->latestCode($mobile, 'register');
        $this->assertSame(5, (int) $record->failed_attempts);
        $this->assertNotNull($record->used_at);
    }

    public function test_change_password_scene_locks_after_five_wrong_codes(): void
    {
        $mobile = '13800138110';
        $user = User::factory()->create([
            'mobile' => $mobile,
            'password' => 'oldpass123',
        ]);
        Sanctum::actingAs($user);
        $this->sendSms($mobile, 'change_password');

        foreach (['000000', '111111', '222222', '333333'] as $code) {
            $this->changePassword($mobile, $code)
                ->assertStatus(422)
                ->assertJsonPath('code', 'AUTH_SMS_INVALID');
        }

        $this->changePassword($mobile, '444444')
            ->assertStatus(429)
            ->assertJsonPath('code', 'AUTH_SMS_ATTEMPTS_EXCEEDED');
    }

    private function makeResetUser(string $mobile): User
    {
        return User::factory()->create([
            'mobile' => $mobile,
            'password' => 'oldpass123',
        ]);
    }

    private function sendSms(string $mobile, string $scene): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/auth/sms/send', [
            'mobile' => $mobile,
            'scene' => $scene,
        ]);
    }

    private function resetPassword(string $mobile, string $code): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/auth/reset-password', [
            'mobile' => $mobile,
            'code' => $code,
            'password' => 'newpass123',
        ]);
    }

    private function register(string $mobile, string $code): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/auth/register', [
            'username' => 'sms'.$mobile,
            'mobile' => $mobile,
            'code' => $code,
            'password' => 'test123456',
        ]);
    }

    private function changePassword(string $mobile, string $code): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/auth/change-password', [
            'mobile' => $mobile,
            'code' => $code,
            'password' => 'newpass123',
        ]);
    }

    private function failResetUntilLocked(string $mobile): void
    {
        foreach (['000000', '111111', '222222', '333333'] as $code) {
            $this->resetPassword($mobile, $code)->assertStatus(422);
        }

        $this->resetPassword($mobile, '444444')
            ->assertStatus(429)
            ->assertJsonPath('code', 'AUTH_SMS_ATTEMPTS_EXCEEDED')
            ->assertJsonPath('errors.code.0', "\u{9a8c}\u{8bc1}\u{7801}\u{9519}\u{8bef}\u{6b21}\u{6570}\u{8fc7}\u{591a}\u{ff0c}\u{8bf7}\u{91cd}\u{65b0}\u{83b7}\u{53d6}\u{9a8c}\u{8bc1}\u{7801}");
    }

    private function latestCode(string $mobile, string $scene): SmsVerificationCode
    {
        return SmsVerificationCode::query()
            ->where('mobile', $mobile)
            ->where('scene', $scene)
            ->orderByDesc('id')
            ->firstOrFail();
    }
}
