<?php

namespace App\Tasks;

use App\Support\InstallerException;

/**
 * 任务类型 → 处理器 + 通道（lane）。
 *
 * 第二批（W1，市场契约 3.7 / M3 §4.1）：调度改为分通道并发——每个通道有自己的 worker 名额（config installer.lanes），
 * 通道之间互不等待；同一企业同时只跑 1 个写任务（installer_company_locks，见 TaskRunner::claim）。
 * G 的 4 种任务（和 W1 的残留清理）都在 sandbox 通道，名额 1 = 与第一批「单 worker」行为一致。
 *
 * 给市场留的接口：在自己的 ServiceProvider（App\Market\MarketServiceProvider，存在就由 AppServiceProvider 自动注册）里
 *   app(TaskRegistry::class)->set('install', InstallHandler::class);                  // 处理器
 *   app(LaneRegistry::class)->register('market', 2, ['install', ...]);              // 通道、名额、是否加企业锁
 * 或一步到位：app(TaskRegistry::class)->registerKind('install', InstallHandler::class, 'market');
 * 处理器实现 TaskHandler；要声明「写哪家企业」就再实现 WritesCompany（不实现 = 按 payload.origin_company_id 加企业锁，宁严勿松）。
 */
final class TaskRegistry implements LaneRegistry
{
    public const DEFAULT_LANE = 'sandbox';

    /** @var array<string, array{0: class-string<TaskHandler>, 1: string}> */
    private array $map = [
        'sandbox_clone' => [SandboxCloneHandler::class, 'sandbox'],
        'delegation_snapshot' => [DelegationSnapshotHandler::class, 'sandbox'],
        'delegation_publish' => [DelegationPublishHandler::class, 'sandbox'],
        'delegation_rollback' => [DelegationRollbackHandler::class, 'sandbox'],
        'residual_cleanup' => [ResidualCleanupHandler::class, 'sandbox'],
    ];

    /** @var array<string, string> LaneRegistry 指定的「任务类型 → 通道」（优先于 $map 里的默认通道） */
    private array $laneOf = [];

    /** @var array<string, int> LaneRegistry 指定的通道名额 */
    private array $laneWorkers = [];

    /** @var array<string, true> 不加企业锁的任务类型 */
    private array $noCompanyLock = [];

    public function handler(string $kind): TaskHandler
    {
        if (! isset($this->map[$kind])) {
            throw new InstallerException('VALIDATION_FAILED', '不支持的任务类型 '.$kind, 422);
        }

        return app($this->map[$kind][0]);
    }

    /** LaneRegistry：通道、名额、归入的任务类型、是否加企业锁 */
    public function register(string $lane, int $workers, array $taskKinds, bool $companyWriteLock = true): void
    {
        self::assertName($lane, 15);
        $this->laneWorkers[$lane] = max(1, $workers);
        foreach ($taskKinds as $kind) {
            self::assertName((string) $kind, 31);
            $this->laneOf[(string) $kind] = $lane;
            if ($companyWriteLock) {
                unset($this->noCompanyLock[(string) $kind]);
            } else {
                $this->noCompanyLock[(string) $kind] = true;
            }
        }
    }

    /** 注册（或覆盖）一种任务的处理器并指定通道 */
    public function registerKind(string $kind, string $class, string $lane = self::DEFAULT_LANE): void
    {
        self::assertName($kind, 31);
        self::assertName($lane, 15);
        $this->map[$kind] = [$class, $lane];
    }

    /** 注册 / 替换处理器（市场契约用它注册；测试里换假处理器）。通道不变（新类型默认 sandbox，可用 LaneRegistry::register 改） */
    public function set(string $kind, string $class): void
    {
        self::assertName($kind, 31);
        $this->map[$kind] = [$class, $this->map[$kind][1] ?? self::DEFAULT_LANE];
    }

    private static function assertName(string $name, int $max): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]{1,'.$max.'}$/', $name)) {
            throw new \InvalidArgumentException('任务类型 / 通道名只能是小写字母、数字、下划线：'.$name);
        }
    }

    public function has(string $kind): bool
    {
        return isset($this->map[$kind]);
    }

    public function lane(string $kind): string
    {
        return $this->laneOf[$kind] ?? $this->map[$kind][1] ?? self::DEFAULT_LANE;
    }

    /** @return list<string> */
    public function kinds(): array
    {
        return array_keys($this->map);
    }

    /**
     * 通道 → worker 名额。配置里有的通道 + 已注册任务用到的通道（没配置的按 1）。
     *
     * @return array<string, int>
     */
    public function lanes(): array
    {
        $out = [];
        foreach ((array) config('installer.lanes', []) as $lane => $n) {
            $out[(string) $lane] = max(1, (int) $n);
        }
        foreach ($this->laneWorkers as $lane => $n) {
            $out[$lane] = $n;
        }
        foreach (array_keys($this->map) as $kind) {
            $out[$this->lane($kind)] ??= 1;
        }

        return $out;
    }

    /** 这条任务锁哪家企业（0 = 只读，不锁） */
    public function writeCompanyId(string $kind, array $payload): int
    {
        if (isset($this->noCompanyLock[$kind])) {
            return 0;
        }
        $h = $this->handler($kind);
        if ($h instanceof WritesCompany) {
            return max(0, $h->writeCompanyId($payload));
        }

        return max(0, (int) ($payload['origin_company_id'] ?? $payload['company_id'] ?? 0));
    }
}
