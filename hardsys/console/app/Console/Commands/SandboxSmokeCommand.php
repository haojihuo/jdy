<?php

namespace App\Console\Commands;

use App\Sandbox\SandboxManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * hs:sandbox-smoke —— 建一个受限容器（0.5 核 / 256 MB / 64 pids / 只读 / 无网），
 * 进去读 cgroup 验证限制，再销毁。顺带验证配额台账与端口分配。
 */
class SandboxSmokeCommand extends Command
{
    protected $signature = 'hs:sandbox-smoke {--keep} {--port}';

    protected $description = '沙箱冒烟：受限容器起 / 验 / 停，验证资源限制与隔离';

    public function handle(SandboxManager $manager): int
    {
        $runner = $manager->runner();
        $this->line('runner：'.$runner->name().'，可用：'.($runner->available() ? 'yes' : 'no'));
        if (! $runner->available()) {
            $this->error('podman 不可用（检查 SANDBOX_RUNTIME_DIR 与运行用户）');

            return self::FAILURE;
        }
        $u = $manager->usage();
        $this->line(sprintf('配额：CPU %.2f/%.2f 核，内存 %d/%d MB，活动沙箱 %d', $u['cpu_used'], $u['cpu_total'], $u['mem_used_mb'], $u['mem_total_mb'], $u['active']));

        $short = 'smoke-'.substr(bin2hex(random_bytes(3)), 0, 6);
        $opts = [
            'cpus' => 0.5, 'memory_mb' => 256, 'pids_limit' => 64, 'network' => 'none',
            'command' => ['sh', '-c', 'sleep 600'],
        ];
        if ($this->option('port')) {
            $opts['container_port'] = 8080;
            $opts['command'] = ['sh', '-c', 'while true; do printf "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok" | nc -l -p 8080; done'];
        }
        $row = null;
        try {
            $row = $manager->launch($short, $opts);
            $this->line("已启动 {$row->name}（{$row->status}，端口 ".($row->host_port ?? '-').'）');

            $checks = [
                'memory.max' => ['cat', '/sys/fs/cgroup/memory.max'],
                'cpu.max' => ['cat', '/sys/fs/cgroup/cpu.max'],
                'pids.max' => ['cat', '/sys/fs/cgroup/pids.max'],
                'id' => ['id', '-u'],
                'rootfs writable?' => ['sh', '-c', 'touch /x 2>/dev/null && echo yes || echo no'],
                'tmp writable?' => ['sh', '-c', 'touch /tmp/x 2>/dev/null && echo yes || echo no'],
                // 探测目标不写死服务器地址（审计 Z-165）：有对外基址就打它，否则打一个公网地址；容器无网时两者都应不通
                'net' => ['sh', '-c', 'wget -q -T 2 -O- '.escapeshellarg(rtrim((string) config('hardsys.public_base'), '/') !== '' ? rtrim((string) config('hardsys.public_base'), '/').'/' : 'http://1.1.1.1/').' >/dev/null 2>&1 && echo reachable || echo blocked'],
            ];
            $rows = [];
            $bad = 0;
            foreach ($checks as $label => $argv) {
                $r = $runner->exec($row->name, $argv, 30);
                $val = trim($r['stdout']) !== '' ? trim($r['stdout']) : trim($r['stderr']);
                $expect = match ($label) {
                    'memory.max' => (string) (256 * 1024 * 1024),
                    'cpu.max' => '50000 100000',
                    'pids.max' => '64',
                    'rootfs writable?' => 'no',
                    'tmp writable?' => 'yes',
                    'net' => 'blocked',
                    default => null,
                };
                $ok = $expect === null || $val === $expect;
                if (! $ok) {
                    $bad++;
                }
                $rows[] = [$label, $val, $expect ?? '-', $ok ? 'ok' : 'MISMATCH'];
            }
            $this->table(['check', 'actual', 'expected', ''], $rows);

            $stats = $manager->refreshStats($short);
            $this->line('stats：'.json_encode($stats, JSON_UNESCAPED_UNICODE));

            if ($this->option('port') && $row->host_port) {
                $body = @file_get_contents("http://127.0.0.1:{$row->host_port}/");
                $this->line("loopback 访问 127.0.0.1:{$row->host_port} -> ".var_export($body, true));
            }

            if ($bad > 0) {
                $this->error("{$bad} 项不符合预期");
            }

            return $bad === 0 ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $e) {
            $this->error('失败：'.$e->getMessage());

            return self::FAILURE;
        } finally {
            if (! $this->option('keep')) {
                try {
                    $manager->destroy($short);
                    $this->line('已销毁');
                } catch (Throwable $e) {
                    $this->warn('销毁失败：'.$e->getMessage());
                }
            }
        }
    }
}
