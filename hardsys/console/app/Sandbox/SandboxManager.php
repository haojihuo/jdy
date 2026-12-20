<?php

namespace App\Sandbox;

use App\Models\HsSandbox;
use App\Models\HsSystem;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * 沙箱的台账与配额：分配端口、校验总配额（保护同机现网）、落 hs_sandboxes、再交给 Runner。
 */
final class SandboxManager
{
    /** @param array<string, mixed> $cfg config('hardsys.sandbox') */
    public function __construct(
        private readonly SandboxRunner $runner,
        private readonly array $cfg,
    ) {}

    public function runner(): SandboxRunner
    {
        return $this->runner;
    }

    /** @return array{cpu_used:float, cpu_total:float, mem_used_mb:int, mem_total_mb:int, active:int} */
    public function usage(): array
    {
        $active = HsSandbox::query()->whereIn('status', HsSandbox::ACTIVE_STATUSES);

        return [
            'cpu_used' => (float) (clone $active)->sum('cpus'),
            'cpu_total' => (float) $this->cfg['total_cpu_cores'],
            'mem_used_mb' => (int) (clone $active)->sum('memory_mb'),
            'mem_total_mb' => (int) $this->cfg['total_memory_mb'],
            'active' => (int) (clone $active)->count(),
        ];
    }

    /**
     * 申请并启动一个沙箱。$opts: image, cpus, memory_mb, pids_limit, container_port, network, env, command, volumes, read_only, system_id。
     *
     * @param  array<string, mixed>  $opts
     */
    public function launch(string $shortName, array $opts = []): HsSandbox
    {
        $name = (string) $this->cfg['name_prefix'].$shortName;
        $cpus = (float) ($opts['cpus'] ?? $this->cfg['default_cpus']);
        $mem = (int) ($opts['memory_mb'] ?? $this->cfg['default_memory_mb']);
        $pids = (int) ($opts['pids_limit'] ?? $this->cfg['default_pids_limit']);
        $containerPort = isset($opts['container_port']) ? (int) $opts['container_port'] : null;

        $row = DB::transaction(function () use ($name, $cpus, $mem, $pids, $containerPort, $opts): HsSandbox {
            $this->assertQuota($cpus, $mem);
            $this->assertCompanyQuota(isset($opts['company_id']) ? (int) $opts['company_id'] : 0, $cpus, $mem);
            $hostPort = $containerPort !== null ? $this->allocatePort() : null;

            return HsSandbox::query()->create([
                'system_id' => $opts['system_id'] ?? null,
                'name' => $name,
                'image' => (string) ($opts['image'] ?? $this->cfg['default_image']),
                'cpus' => $cpus,
                'memory_mb' => $mem,
                'pids_limit' => $pids,
                'host_port' => $hostPort,
                'container_port' => $containerPort,
                'network' => (string) ($opts['network'] ?? $this->cfg['default_network']),
                'status' => 'requested',
                'runner_node' => $this->runner->name(),
                // env 里可能有密钥，台账不存值
                'spec' => array_diff_key($opts, ['env' => 1]) + (isset($opts['env']) ? ['env_keys' => array_keys((array) $opts['env'])] : []),
            ]);
        });

        $spec = new SandboxSpec(
            name: $name,
            image: $row->image,
            cpus: $cpus,
            memoryMb: $mem,
            pidsLimit: $pids,
            hostPort: $row->host_port,
            containerPort: $containerPort,
            network: $row->network,
            readOnly: (bool) ($opts['read_only'] ?? true),
            env: (array) ($opts['env'] ?? []),
            volumes: (array) ($opts['volumes'] ?? []),
            command: (array) ($opts['command'] ?? []),
            workdir: $opts['workdir'] ?? null,
            publishHost: (string) $this->cfg['publish_host'],
            tmpfs: (array) ($opts['tmpfs'] ?? ['/tmp' => '256m']),
            envFile: $opts['env_file'] ?? null,
            userns: (string) ($opts['userns'] ?? $this->cfg['userns'] ?? 'keep-id:uid=10001,gid=10001'),
        );

        try {
            if ($this->runner->exists($name)) {
                $this->runner->remove($name, true);
            }
            $cid = $this->runner->create($spec);
            $row->update(['status' => 'running', 'container_id' => $cid]);
        } catch (Throwable $e) {
            $row->update(['status' => 'failed', 'last_error' => mb_substr($e->getMessage(), 0, 500)]);
            throw new RuntimeException("沙箱 {$name} 启动失败：{$e->getMessage()}", 0, $e);
        }

        return $row->refresh();
    }

    public function destroy(string $shortName): void
    {
        $name = (string) $this->cfg['name_prefix'].$shortName;
        $row = HsSandbox::query()->where('name', $name)->first();
        try {
            if ($this->runner->exists($name)) {
                $this->runner->remove($name, true);
            }
        } finally {
            // 行保留做历史（部署记录引用它），但把名字让出来给下一次同名沙箱
            $row?->update(['status' => 'removed', 'host_port' => null, 'name' => $name.'~'.$row->id]);
        }
    }

    public function refreshStats(string $shortName): ?array
    {
        $name = (string) $this->cfg['name_prefix'].$shortName;
        $stats = $this->runner->running($name) ? $this->runner->stats($name) : null;
        HsSandbox::query()->where('name', $name)->update([
            'last_stats' => $stats === null ? null : json_encode($stats),
            'status' => $stats === null ? 'stopped' : 'running',
        ]);

        return $stats;
    }

    private function assertQuota(float $cpus, int $mem): void
    {
        $u = $this->usage();
        if ($u['cpu_total'] < $u['cpu_used'] + $cpus) {
            throw new QuotaExceededException(sprintf('CPU 配额不足：已用 %.2f + 申请 %.2f > 上限 %.2f 核', $u['cpu_used'], $cpus, $u['cpu_total']));
        }
        if ($u['mem_total_mb'] < $u['mem_used_mb'] + $mem) {
            throw new QuotaExceededException(sprintf('内存配额不足：已用 %d + 申请 %d > 上限 %d MB', $u['mem_used_mb'], $mem, $u['mem_total_mb']));
        }
    }

    /** @return array{cpu_used:float, mem_used_mb:int, active:int} 某企业名下（经 hs_systems 归属）活动沙箱的占用 */
    public function companyUsage(int $companyId): array
    {
        $active = HsSandbox::query()->whereIn('status', HsSandbox::ACTIVE_STATUSES)
            ->whereIn('system_id', HsSystem::query()->where('company_id', $companyId)->select('id'));

        return [
            'cpu_used' => (float) (clone $active)->sum('cpus'),
            'mem_used_mb' => (int) (clone $active)->sum('memory_mb'),
            'active' => (int) (clone $active)->count(),
        ];
    }

    /** 按企业的配额（审计 Z-091）：只有全局上限时，一个企业可以把全平台沙箱配额吃光。company_id 为 0（冒烟 / 截图等无归属沙箱）不查 */
    private function assertCompanyQuota(int $companyId, float $cpus, int $mem): void
    {
        $cpuCap = (float) ($this->cfg['company_cpu_cores'] ?? 0);
        $memCap = (int) ($this->cfg['company_memory_mb'] ?? 0);
        if ($companyId <= 0 || ($cpuCap <= 0 && $memCap <= 0)) {
            return;
        }
        $u = $this->companyUsage($companyId);
        if ($cpuCap > 0 && $cpuCap < $u['cpu_used'] + $cpus) {
            throw new QuotaExceededException(sprintf('本企业 CPU 配额不足：已用 %.2f + 申请 %.2f > 上限 %.2f 核', $u['cpu_used'], $cpus, $cpuCap));
        }
        if ($memCap > 0 && $memCap < $u['mem_used_mb'] + $mem) {
            throw new QuotaExceededException(sprintf('本企业内存配额不足：已用 %d + 申请 %d > 上限 %d MB', $u['mem_used_mb'], $mem, $memCap));
        }
    }

    private function allocatePort(): int
    {
        $used = HsSandbox::query()->whereNotNull('host_port')->pluck('host_port')->map(fn ($p) => (int) $p)->all();
        for ($p = (int) $this->cfg['port_min']; $p <= (int) $this->cfg['port_max']; $p++) {
            if (! in_array($p, $used, true)) {
                return $p;
            }
        }
        throw new QuotaExceededException('沙箱端口段已用完（'.$this->cfg['port_min'].'~'.$this->cfg['port_max'].'）');
    }
}
