<?php

namespace App\Domain\CubeBuild;

use App\Domain\CubeBuild\Models\CubeRun;
use App\Domain\CubeBuild\Models\CubeSystem;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 执行权（契约 37 · 6.9）：同一个系统同一时间只有一个页面的 AI 能写。存数据库，不靠缓存；只管 AI，不锁人工编辑。
 * 每次拿到编号加一，旧编号什么都写不了 —— 卡死后醒来的标签页就是这样被挡住的。
 */
class LeaseService
{
    /** 没有就建；返回锁住的行。必须在事务里调 */
    public function lockRow(int $companyId, int $app): CubeSystem
    {
        $find = static fn () => CubeSystem::query()->where('company_id', $companyId)->where('system_app_id', $app)->lockForUpdate()->first();
        $row = $find();
        if ($row === null) {
            CubeSystem::query()->insertOrIgnore(['company_id' => $companyId, 'system_app_id' => $app, 'created_at' => now(), 'updated_at' => now()]);
            $row = $find();
        }

        return $row ?? throw CubeError::checkFailed();
    }

    /** @return array<string, mixed> */
    public function acquire(int $companyId, int $userId, string $userName, int $app, string $tab, ?string $token, bool $takeover, bool $super): array
    {
        return DB::transaction(function () use ($companyId, $userId, $userName, $app, $tab, $token, $takeover, $super): array {
            $row = $this->lockRow($companyId, $app);
            $own = $row->lease_hash !== null && $row->lease_user_id === $userId && $token !== null && hash_equals($row->lease_hash, hash('sha256', $token));
            if ($row->held() && ! $own) {
                $mayTake = $row->lease_user_id === $userId || $super;
                if (! $takeover || ! $mayTake) {
                    throw new CubeError('CUBE_LEASE_HELD', $row->lease_user_id === $userId
                        ? '您在另一个页面正在用 AI 搭这个系统。'
                        : (($row->lease_user_name ?: '同事').'正在用 AI 搭这个系统，请稍后再来，或者请对方让出。'), 409, [
                            'holder' => $this->holder($row, $userId) + ['can_takeover' => $mayTake],
                        ]);
                }
                Log::info('ai.cube.lease_takeover', ['company_id' => $companyId, 'system_app_id' => $app, 'from_user' => $row->lease_user_id, 'by_user' => $userId]);
            }
            // 换了页面（或刷新）：搭着的先停下，等这边点「接着搭」
            foreach (CubeRun::query()->where('company_id', $companyId)->where('system_app_id', $app)->whereIn('status', ['planning', 'running'])->lockForUpdate()->get() as $run) {
                $run->update(['status' => 'paused', 'pause_reason' => 'lost', 'pause_text' => '页面换过了，点「接着搭」继续']);
                CubeEvents::emit($run, 'lease.lost', ['epoch' => $row->lease_epoch + 1, 'holder_name' => $userName]);
                CubeEvents::status($run);
            }
            $new = Str::random(48);
            $row->update([
                'lease_hash' => hash('sha256', $new), 'lease_epoch' => $row->lease_epoch + 1, 'lease_user_id' => $userId,
                'lease_user_name' => mb_substr($userName, 0, 100), 'lease_tab' => $tab, 'lease_expires_at' => now()->addSeconds($this->seconds()),
            ]);

            return ['token' => $new, 'epoch' => $row->lease_epoch, 'expires_at' => $row->lease_expires_at->toIso8601String(), 'renew_seconds' => (int) config('cube_build.renew_seconds', 10)];
        });
    }

    /** @param array<string, mixed> $lease  @return array<string, mixed> */
    public function renew(int $companyId, int $userId, int $app, array $lease): array
    {
        return $this->within($companyId, $userId, $app, $lease, function (CubeSystem $row): array {
            $row->update(['lease_expires_at' => now()->addSeconds($this->seconds())]);

            return ['epoch' => $row->lease_epoch, 'expires_at' => $row->lease_expires_at->toIso8601String()];
        });
    }

    /** @param array<string, mixed> $lease */
    public function release(int $companyId, int $userId, int $app, array $lease): void
    {
        $this->within($companyId, $userId, $app, $lease, function (CubeSystem $row) use ($companyId, $app): void {
            $row->update(['lease_hash' => null, 'lease_expires_at' => null]);
            foreach (CubeRun::query()->where('company_id', $companyId)->where('system_app_id', $app)->whereIn('status', ['planning', 'running'])->lockForUpdate()->get() as $run) {
                $run->update(['status' => 'paused', 'pause_reason' => 'pause', 'pause_text' => '您离开了搭建页面，点「接着搭」继续']);
                CubeEvents::status($run);
            }
        });
    }

    /** 请对方让出：写进对方正在看的搭建的事件里 */
    public function request(int $companyId, int $userId, string $userName, int $app): bool
    {
        $row = CubeSystem::query()->where('company_id', $companyId)->where('system_app_id', $app)->first();
        $run = CubeRun::query()->where('company_id', $companyId)->where('system_app_id', $app)->whereIn('status', CubeRun::ACTIVE)->orderByDesc('id')->first();
        if ($row === null || ! $row->held() || $row->lease_user_id === $userId || $run === null) {
            return false;
        }
        CubeEvents::emit($run, 'lease.requested', ['user_name' => $userName]);

        return true;
    }

    /**
     * 核对执行权，然后在同一个事务里（系统行锁着）做事。同一个系统的写操作因此一个接一个，不会交叉。
     *
     * @template T
     *
     * @param  array<string, mixed>  $lease
     * @param  Closure(CubeSystem): T  $fn
     * @return T
     */
    public function within(int $companyId, int $userId, int $app, array $lease, Closure $fn): mixed
    {
        return DB::transaction(function () use ($companyId, $userId, $app, $lease, $fn): mixed {
            $row = $this->lockRow($companyId, $app);
            if (! $row->held() || $row->lease_user_id !== $userId || $row->lease_epoch !== (int) ($lease['epoch'] ?? 0)
                || ! hash_equals((string) $row->lease_hash, hash('sha256', (string) ($lease['token'] ?? '')))) {
                throw CubeError::leaseLost();
            }

            return $fn($row);
        });
    }

    /** @return array<string, mixed>|null 正在占着的人；没人占返回 null */
    public function holder(?CubeSystem $row, int $userId): ?array
    {
        return $row === null || ! $row->held() ? null : [
            'holder_name' => $row->lease_user_name ?: '同事',
            'is_me' => $row->lease_user_id === $userId,
            'expires_in' => max(0, (int) ceil(now()->diffInSeconds($row->lease_expires_at, false))),
        ];
    }

    private function seconds(): int
    {
        return max(15, (int) config('cube_build.lease_seconds', 30));
    }
}
