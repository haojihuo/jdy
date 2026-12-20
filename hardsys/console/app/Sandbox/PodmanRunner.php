<?php

namespace App\Sandbox;

use App\Sandbox\Process\ProcessRunner;
use App\Sandbox\Process\SymfonyProcessRunner;
use RuntimeException;

/**
 * 本机 rootless podman。控制面进程以 jdy2-hs 运行；这里只负责把参数拼对、补 XDG_RUNTIME_DIR。
 * 安全基线：非特权、全部 cap 丢弃、no-new-privileges、只读根 + tmpfs、pids 上限、端口只绑 127.0.0.1。
 */
final class PodmanRunner implements SandboxRunner
{
    /** @param array<string, mixed> $cfg config('hardsys.sandbox') */
    public function __construct(
        private readonly array $cfg,
        private readonly ProcessRunner $proc = new SymfonyProcessRunner,
    ) {}

    public function name(): string
    {
        return 'podman-local';
    }

    private ?string $cgroupManager = null;

    public function available(): bool
    {
        $r = $this->podman(['info', '--format', '{{.Host.Security.Rootless}}'], 20);

        return $r->ok();
    }

    /**
     * rootless podman 若找不到用户 systemd 会话（没有 DBUS_SESSION_BUS_ADDRESS），会静默退回 cgroupfs，
     * 此时 --memory / --cpus / --pids-limit 全部被忽略 —— 沙箱等于没限制。创建前必须确认是 systemd 管理。
     */
    public function cgroupManager(): string
    {
        if ($this->cgroupManager === null) {
            $r = $this->podman(['info', '--format', '{{.Host.CgroupManager}}'], 20);
            $this->cgroupManager = $r->ok() ? trim($r->stdout) : 'unknown';
        }

        return $this->cgroupManager;
    }

    public function create(SandboxSpec $spec): string
    {
        if ($this->cgroupManager() !== 'systemd') {
            throw new RuntimeException('拒绝创建沙箱：podman cgroup 管理器是 '.$this->cgroupManager().'（不是 systemd），资源限制不会生效。检查 XDG_RUNTIME_DIR / DBUS_SESSION_BUS_ADDRESS 与 user@uid.service。');
        }
        $r = $this->podman($this->createArgs($spec), (int) ($this->cfg['command_timeout'] ?? 120));
        if (! $r->ok()) {
            throw new RuntimeException('podman run 失败：'.$r->err());
        }

        return $r->out();
    }

    /** 对外可见以便单测断言参数。 @return list<string> */
    public function createArgs(SandboxSpec $spec): array
    {
        $args = [
            'run', '-d',
            '--name', $spec->name,
            '--label', 'hardsys=1',
            '--cpus', rtrim(rtrim(number_format($spec->cpus, 2, '.', ''), '0'), '.'),
            '--memory', $spec->memoryMb.'m',
            '--memory-swap', $spec->memoryMb.'m',   // 不给 swap
            '--pids-limit', (string) $spec->pidsLimit,
            '--cap-drop', 'ALL',
            '--security-opt', 'no-new-privileges',
            '--network', $spec->network,
            '--restart', 'on-failure:3',
            '--log-driver', 'k8s-file',
        ];
        if ($spec->readOnly) {
            $args[] = '--read-only';
        }
        if ($spec->userns !== '') {
            $args[] = '--userns';
            $args[] = $spec->userns;
        }
        foreach ($spec->tmpfs as $path => $size) {
            $args[] = '--tmpfs';
            // mode=1777：容器里以非 root（镜像 USER）跑，tmpfs 要对它可写
            $args[] = "{$path}:rw,noexec,nosuid,size={$size},mode=1777";
        }
        if ($spec->hostPort !== null) {
            $args[] = '-p';
            $args[] = "{$spec->publishHost}:{$spec->hostPort}:{$spec->containerPort}";
        }
        foreach ($spec->env as $k => $v) {
            $args[] = '-e';
            $args[] = "{$k}={$v}";
        }
        if ($spec->envFile !== null) {
            $args[] = '--env-file';
            $args[] = $spec->envFile;
        }
        foreach ($spec->volumes as $v) {
            // 默认不加 Z：共享目录（网关 socket / MySQL socket）不能被 relabel；只有系统私有目录才 relabel
            $opts = ($v['ro'] ?? true) ? ['ro'] : ['rw'];
            if (! empty($v['relabel'])) {
                $opts[] = 'Z';
            }
            $args[] = '-v';
            $args[] = $v['host'].':'.$v['container'].':'.implode(',', $opts);
        }
        if ($spec->workdir !== null) {
            $args[] = '-w';
            $args[] = $spec->workdir;
        }
        $args[] = $spec->image;
        foreach ($spec->command as $c) {
            $args[] = $c;
        }

        return $args;
    }

    public function exists(string $name): bool
    {
        return $this->podman(['container', 'exists', $name], 20)->exitCode === 0;
    }

    public function running(string $name): bool
    {
        $r = $this->podman(['inspect', '--format', '{{.State.Running}}', $name], 20);

        return $r->ok() && $r->out() === 'true';
    }

    public function stop(string $name, int $timeoutSeconds = 10): void
    {
        $r = $this->podman(['stop', '-t', (string) $timeoutSeconds, $name], $timeoutSeconds + 30);
        if (! $r->ok() && ! str_contains($r->err(), 'no such container')) {
            throw new RuntimeException('podman stop 失败：'.$r->err());
        }
    }

    public function remove(string $name, bool $force = true): void
    {
        $args = ['rm'];
        if ($force) {
            $args[] = '-f';
        }
        $args[] = $name;
        $r = $this->podman($args, 60);
        if (! $r->ok() && ! str_contains($r->err(), 'no such container')) {
            throw new RuntimeException('podman rm 失败：'.$r->err());
        }
    }

    public function exec(string $name, array $argv, int $timeoutSeconds = 120): array
    {
        $r = $this->podman(array_merge(['exec', $name], $argv), $timeoutSeconds);

        return ['exit_code' => $r->exitCode, 'stdout' => $r->stdout, 'stderr' => $r->stderr];
    }

    public function logs(string $name, int $tail = 200): string
    {
        $r = $this->podman(['logs', '--tail', (string) $tail, $name], 30);

        return $r->stdout.$r->stderr;
    }

    public function stats(string $name): ?array
    {
        $r = $this->podman(['stats', '--no-stream', '--format', 'json', $name], 30);
        if (! $r->ok()) {
            return null;
        }
        $j = json_decode($r->out(), true);
        $row = is_array($j) ? ($j[0] ?? null) : null;
        if (! is_array($row)) {
            return null;
        }

        return [
            'cpu_percent' => (float) rtrim((string) ($row['CPU'] ?? $row['cpu_percent'] ?? '0'), '%'),
            'mem_usage_mb' => $this->toMb((string) (explode('/', (string) ($row['MemUsage'] ?? $row['mem_usage'] ?? '0 / 0'))[0])),
            'mem_limit_mb' => $this->toMb((string) (explode('/', (string) ($row['MemUsage'] ?? $row['mem_usage'] ?? '0 / 0'))[1] ?? '0')),
            'pids' => (int) ($row['PIDs'] ?? $row['pids'] ?? 0),
        ];
    }

    public function list(): array
    {
        $r = $this->podman(['ps', '-a', '--filter', 'label=hardsys=1', '--format', '{{.Names}}\t{{.Status}}\t{{.Image}}'], 30);
        $out = [];
        foreach (preg_split('/\r?\n/', $r->out()) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$n, $s, $i] = array_pad(explode("\t", $line, 3), 3, '');
            $out[] = ['name' => $n, 'status' => $s, 'image' => $i];
        }

        return $out;
    }

    public function pullImage(string $image, int $timeoutSeconds = 600): void
    {
        $r = $this->podman(['pull', '-q', $image], $timeoutSeconds);
        if (! $r->ok()) {
            throw new RuntimeException('podman pull 失败：'.$r->err());
        }
    }

    /** @param list<string> $args */
    private function podman(array $args, int $timeout)
    {
        $env = [];
        if (! empty($this->cfg['runtime_dir'])) {
            $rt = rtrim((string) $this->cfg['runtime_dir'], '/');
            $env['XDG_RUNTIME_DIR'] = $rt;
            // 没有这个，podman 找不到用户 systemd → 退回 cgroupfs → 限制失效（见 cgroupManager()）
            $env['DBUS_SESSION_BUS_ADDRESS'] = 'unix:path='.$rt.'/bus';
        }

        return $this->proc->run(array_merge([(string) ($this->cfg['podman_bin'] ?? 'podman')], $args), null, $timeout, $env);
    }

    private function toMb(string $s): float
    {
        $s = trim($s);
        if (! preg_match('/^([\d.]+)\s*([kMGT]?i?B)?$/i', $s, $m)) {
            return 0.0;
        }
        $n = (float) $m[1];
        $unit = strtolower($m[2] ?? 'b');

        return match (true) {
            str_starts_with($unit, 'k') => $n / 1024,
            str_starts_with($unit, 'm') => $n,
            str_starts_with($unit, 'g') => $n * 1024,
            str_starts_with($unit, 't') => $n * 1024 * 1024,
            default => $n / 1024 / 1024,
        };
    }
}
