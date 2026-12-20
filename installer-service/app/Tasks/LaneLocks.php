<?php

namespace App\Tasks;

/**
 * 通道名额 = 一组文件锁（storage/framework/installer-lane-<通道>-<n>.lock），worker 跑任务期间一直持有所在名额的锁。
 * 任务行上记 worker_slot（如 sandbox#1）：拿得到这把锁 = 原来跑它的 worker 已经死了，可以补偿（TaskRunner::recover）。
 *
 * 第一批的单实例锁 storage/framework/installer-work.lock 保留：不带 --lane 的 installer:work（cron 兜底）仍先拿它；
 * worker_slot 为空的 RUNNING 任务（升级前的 worker 留下的）也以这把锁判断死活。
 *
 * flock 是按「打开的文件」算的：同一进程再 fopen 一次去抢自己已持有的锁也会失败，所以这里记下本进程持有的锁，
 * isDead() 先看是不是自己。
 */
final class LaneLocks
{
    public const LEGACY = 'legacy';

    public const HTTP = 'http';

    /**
     * XB2（RB2 P2-1）：第二批的 cron 兜底 worker 拿到 LEGACY 后再拿这把「第二代」标记锁。
     * LEGACY 被拿着、GEN2 却没人拿 = 拿着 LEGACY 的是升级前的旧代码 worker（不认通道和企业锁），lane worker 要让开。
     */
    public const GEN2 = 'gen2';

    /** @var array<string, resource> */
    private array $held = [];

    public function path(string $slot): string
    {
        if ($slot === self::LEGACY) {
            return storage_path('framework/installer-work.lock');
        }
        if ($slot === self::GEN2) {
            return storage_path('framework/installer-work-gen2.lock');
        }

        return storage_path('framework/installer-lane-'.str_replace('#', '-', preg_replace('/[^a-z0-9_#]/', '', $slot)).'.lock');
    }

    public function tryAcquire(string $slot): bool
    {
        if (isset($this->held[$slot])) {
            return true;
        }
        $fp = @fopen($this->path($slot), 'c');
        if ($fp === false) {
            return false;
        }
        if (! flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);

            return false;
        }
        $this->held[$slot] = $fp;

        return true;
    }

    /** 拿通道里任意一个空名额；都被占返回 null */
    public function acquireLane(string $lane, int $workers): ?string
    {
        for ($i = 1; $i <= max(1, $workers); $i++) {
            if ($this->tryAcquire($lane.'#'.$i)) {
                return $lane.'#'.$i;
            }
        }

        return null;
    }

    public function release(string $slot): void
    {
        if (! isset($this->held[$slot])) {
            return;
        }
        flock($this->held[$slot], LOCK_UN);
        fclose($this->held[$slot]);
        unset($this->held[$slot]);
    }

    public function releaseAll(): void
    {
        foreach (array_keys($this->held) as $slot) {
            $this->release($slot);
        }
    }

    public function holds(string $slot): bool
    {
        return isset($this->held[$slot]);
    }

    /**
     * 升级前的旧代码 worker 是否还活着（部署交接窗口）：LEGACY 有人拿着、GEN2 没人拿着。
     * 新 cron worker「刚拿到 LEGACY、还没拿 GEN2」的一瞬间也会判成 true——只会让 lane worker 多让一次，偏保守，无害。
     */
    public function legacyWorkerAlive(): bool
    {
        if (isset($this->held[self::LEGACY]) || $this->isDead(self::LEGACY)) {
            return false;
        }

        return $this->isDead(self::GEN2);
    }

    /**
     * 持有该名额的进程是否已不在（= RUNNING 在这个名额上的任务是被杀后留下的）。
     * 自己持有 = 自己此刻没在跑任何任务（单线程，只在两条任务之间调用），也算「留下的」。
     */
    public function isDead(string $slot): bool
    {
        if (isset($this->held[$slot])) {
            return true;
        }
        if (! $this->tryAcquire($slot)) {
            return false;
        }
        $this->release($slot);

        return true;
    }
}
