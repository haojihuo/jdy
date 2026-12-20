<?php

namespace App\Domain\Auth;

use App\Models\SmsVerificationCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Newcube\Nacos\Api\ApiError;
use Newcube\Nacos\Api\BusinessValidationException;

class SmsVerificationService
{
    public function __construct(private SmsSender $sender)
    {
    }

    /**
     * @return array{message: string, expires_in: int}
     *
     * @throws ValidationException
     */
    public function send(string $mobile, string $scene): array
    {
        if (! AuthConstants::isValidSmsScene($scene)) {
            ApiError::field('AUTH_SMS_SCENE_INVALID', 'scene', 'auth.sms_scene_invalid');
        }

        $this->assertMobileAllowedForScene($mobile, $scene);
        $this->assertResendInterval($mobile, $scene);

        $code = $this->generateCode();
        $ttl = (int) config('sms.code_ttl_seconds', 300);

        /** @var SmsVerificationCode $record */
        $record = DB::transaction(function () use ($mobile, $scene, $code, $ttl) {
            $created = SmsVerificationCode::query()->create([
                'mobile' => $mobile,
                'scene' => $scene,
                'code_hash' => Hash::make($code),
                'failed_attempts' => 0,
                'expires_at' => now()->addSeconds($ttl),
                'created_at' => now(),
            ]);

            $older = SmsVerificationCode::query()
                ->where('mobile', $mobile)
                ->where('scene', $scene)
                ->whereNull('used_at')
                ->where('id', '<', $created->id)
                ->lockForUpdate()
                ->get();

            if ($older->isNotEmpty()) {
                SmsVerificationCode::query()
                    ->whereIn('id', $older->modelKeys())
                    ->update(['used_at' => now()]);
            }

            return $created;
        });

        try {
            $this->sender->send($mobile, $scene, $code);
        } catch (\RuntimeException $e) {
            $record->delete();

            throw ValidationException::withMessages([
                'mobile' => [$e->getMessage()],
            ]);
        }

        return [
            'message' => __('auth.sms_sent'),
            'expires_in' => $ttl,
        ];
    }

    /**
     * @throws ValidationException
     */
    public function verifyAndConsume(string $mobile, string $scene, string $code): void
    {
        if (! AuthConstants::isValidSmsScene($scene)) {
            ApiError::field('AUTH_SMS_SCENE_INVALID', 'scene', 'auth.sms_scene_invalid');
        }

        $maxAttempts = $this->maxVerifyAttempts();
        $outcome = 'invalid';

        DB::transaction(function () use ($mobile, $scene, $code, $maxAttempts, &$outcome): void {
            /** @var SmsVerificationCode|null $record */
            $record = SmsVerificationCode::query()
                ->where('mobile', $mobile)
                ->where('scene', $scene)
                ->where('expires_at', '>', now())
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                $outcome = 'invalid';

                return;
            }

            if ((int) $record->failed_attempts >= $maxAttempts) {
                $outcome = 'exceeded';

                return;
            }

            if ($record->used_at !== null) {
                $outcome = 'invalid';

                return;
            }

            if (! Hash::check($code, $record->code_hash)) {
                $record->failed_attempts = (int) $record->failed_attempts + 1;
                if ((int) $record->failed_attempts >= $maxAttempts) {
                    $record->used_at = now();
                    $record->save();
                    $outcome = 'exceeded';

                    return;
                }

                $record->save();
                $outcome = 'invalid';

                return;
            }

            $record->forceFill(['used_at' => now()])->save();
            $outcome = 'ok';
        });

        if ($outcome === 'exceeded') {
            $this->throwAttemptsExceeded();
        }

        if ($outcome !== 'ok') {
            ApiError::field('AUTH_SMS_INVALID', 'code', 'auth.sms_invalid');
        }
    }

    private function maxVerifyAttempts(): int
    {
        return max(1, (int) config('sms.max_verify_attempts', 5));
    }

    private function throwAttemptsExceeded(): never
    {
        $exception = BusinessValidationException::field(
            'AUTH_SMS_ATTEMPTS_EXCEEDED',
            'code',
            'auth.sms_attempts_exceeded',
        );
        $exception->status = 429;

        throw $exception;
    }

    /**
     * @throws ValidationException
     */
    private function assertMobileAllowedForScene(string $mobile, string $scene): void
    {
        $exists = User::query()->where('mobile', $mobile)->exists();

        if ($scene === AuthConstants::SMS_SCENE_REGISTER && $exists) {
            ApiError::field('AUTH_MOBILE_REGISTERED', 'mobile', 'auth.mobile_registered');
        }

        if ($scene === AuthConstants::SMS_SCENE_RESET_PASSWORD && ! $exists) {
            ApiError::field('AUTH_MOBILE_UNREGISTERED', 'mobile', 'auth.mobile_unregistered');
        }

        if ($scene === AuthConstants::SMS_SCENE_CHANGE_PASSWORD && ! $exists) {
            ApiError::field('AUTH_MOBILE_UNREGISTERED', 'mobile', 'auth.mobile_unregistered');
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertResendInterval(string $mobile, string $scene): void
    {
        $interval = (int) config('sms.resend_interval_seconds', 60);

        $recent = SmsVerificationCode::query()
            ->where('mobile', $mobile)
            ->where('scene', $scene)
            ->where('created_at', '>=', now()->subSeconds($interval))
            ->exists();

        if ($recent) {
            ApiError::field('AUTH_SMS_TOO_FREQUENT', 'mobile', 'auth.sms_too_frequent');
        }
    }

    private function generateCode(): string
    {
        $fixed = config('sms.fixed_code');
        if (is_string($fixed) && $fixed !== '') {
            return $fixed;
        }

        return (string) random_int(100000, 999999);
    }
}
