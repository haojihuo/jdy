<?php

namespace App\TwoFactor;

use App\Support\OpsException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 员工 TOTP（F4）：setup → enable → verify（换 5 分钟凭证）→ disable；管理员 reset。
 * 密钥用 APP_KEY 加密存（Crypt）；同一步的码不能用两次；连续错 5 次锁 15 分钟（429 OPS_2FA_LOCKED）。
 */
final class TwoFactorService
{
    /** @return array{secret: string, otpauth_uri: string, issuer: string, account: string} */
    public function setup(object $staff): array
    {
        if ($this->enabled($staff)) {
            throw new OpsException('OPS_2FA_ALREADY_ENABLED', '二次验证已开启；要换绑请先关闭（需要当前验证码）', 409);
        }
        $secret = Totp::newSecret();
        DB::table('ops_staff')->where('id', $staff->id)->update(['totp_pending_secret' => Crypt::encryptString($secret), 'updated_at' => now()]);
        $issuer = (string) config('ops.totp.issuer', 'jdy2-platform');
        $account = 'staff-'.$staff->id;

        return ['secret' => $secret, 'otpauth_uri' => Totp::uri($secret, $account, $issuer), 'issuer' => $issuer, 'account' => $account];
    }

    public function enable(object $staff, string $code): void
    {
        $this->withLock($staff, function (object $s) use ($code): void {
            if ($this->enabled($s)) {
                throw new OpsException('OPS_2FA_ALREADY_ENABLED', '二次验证已开启', 409);
            }
            $secret = $this->decrypt($s->totp_pending_secret);
            if ($secret === null) {
                throw new OpsException('OPS_2FA_NOT_SETUP', '请先生成密钥并用验证器扫码', 409);
            }
            $step = Totp::match($secret, $code, (int) config('ops.totp.window', 1));
            if ($step === null) {
                $this->fail($s);
            }
            DB::table('ops_staff')->where('id', $s->id)->update([
                'totp_secret' => Crypt::encryptString($secret), 'totp_pending_secret' => null, 'totp_enabled_at' => now(),
                'totp_last_step' => $step, 'totp_fail_count' => 0, 'totp_locked_until' => null, 'updated_at' => now(),
            ]);
        });
    }

    /** 校验一次 TOTP（成功后更新 last_step、清错误计数）；失败抛异常 */
    public function check(object $staff, string $code): void
    {
        $this->withLock($staff, function (object $s) use ($code): void {
            $secret = $this->enabled($s) ? $this->decrypt($s->totp_secret) : null;
            if ($secret === null) {
                throw new OpsException('OPS_2FA_NOT_ENABLED', '还没有开启二次验证：请先到「员工与角色 → 我的二次验证」开启', 409, ['totp_enabled' => false]);
            }
            $step = Totp::match($secret, $code, (int) config('ops.totp.window', 1), null, $s->totp_last_step === null ? null : (int) $s->totp_last_step);
            if ($step === null) {
                $this->fail($s);
            }
            DB::table('ops_staff')->where('id', $s->id)->update(['totp_last_step' => $step, 'totp_fail_count' => 0, 'totp_locked_until' => null, 'updated_at' => now()]);
        });
    }

    /** @return array{verify_token: string, expires_at: string, ttl: int} */
    public function verify(object $staff, string $code): array
    {
        $secretKey = (string) config('ops.verify_secret', '');
        if ($secretKey === '') {
            throw new OpsException('OPS_2FA_UNAVAILABLE', '二次验证凭证密钥未配置（OPS_VERIFY_SECRET），请联系运维', 503);
        }
        $this->check($staff, $code);
        $ttl = (int) config('ops.verify_ttl', 300);
        $t = VerifyToken::issue($secretKey, (int) $staff->id, (int) $staff->linked_user_id, $ttl);

        return ['verify_token' => $t['token'], 'expires_at' => CarbonImmutable::createFromTimestamp($t['exp'])->setTimezone(config('app.timezone'))->toIso8601String(), 'ttl' => $ttl];
    }

    public function disable(object $staff, string $code): void
    {
        $this->check($staff, $code);
        $this->reset($staff);
    }

    public function reset(object $staff): void
    {
        DB::table('ops_staff')->where('id', $staff->id)->update([
            'totp_secret' => null, 'totp_pending_secret' => null, 'totp_enabled_at' => null, 'totp_last_step' => null,
            'totp_fail_count' => 0, 'totp_locked_until' => null, 'updated_at' => now(),
        ]);
    }

    public function enabled(object $staff): bool
    {
        return $staff->totp_enabled_at !== null && $staff->totp_secret !== null;
    }

    private function withLock(object $staff, callable $fn): void
    {
        $err = null;
        DB::transaction(function () use ($staff, $fn, &$err): void {
            $s = DB::table('ops_staff')->where('id', $staff->id)->lockForUpdate()->first();
            if ($s === null) {
                throw new OpsException('OPS_NOT_STAFF', '不是平台员工', 403);
            }
            if ($s->totp_locked_until !== null && CarbonImmutable::parse((string) $s->totp_locked_until)->isFuture()) {
                throw new OpsException('OPS_2FA_LOCKED', '验证码错误次数过多，请 15 分钟后再试', 429,
                    ['locked_until' => CarbonImmutable::parse((string) $s->totp_locked_until)->toIso8601String()]);
            }
            try {
                $fn($s);
            } catch (OpsException $e) {
                if ($e->errorCode === 'OPS_2FA_INVALID') {
                    $err = $e; // 错误计数要提交，不能随异常回滚

                    return;
                }
                throw $e;
            }
        });
        if ($err !== null) {
            throw $err;
        }
    }

    /** 记一次错误（满 5 次上锁）并抛 OPS_2FA_INVALID */
    private function fail(object $s): never
    {
        $fails = (int) $s->totp_fail_count + 1;
        $max = (int) config('ops.totp.max_fails', 5);
        $upd = ['totp_fail_count' => $fails, 'updated_at' => now()];
        if ($fails >= $max) {
            $upd['totp_locked_until'] = now()->addMinutes((int) config('ops.totp.lock_minutes', 15));
            $upd['totp_fail_count'] = 0;
        }
        DB::table('ops_staff')->where('id', $s->id)->update($upd);

        throw new OpsException('OPS_2FA_INVALID', '验证码不正确或已用过', 422, ['remaining' => max(0, $max - $fails)]);
    }

    private function decrypt(?string $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return Crypt::decryptString($v);
        } catch (Throwable) {
            return null;
        }
    }
}
