<?php

namespace Tests\Unit;

use App\Sandbox\PodmanRunner;
use App\Sandbox\Process\ProcessResult;
use App\Sandbox\SandboxSpec;
use InvalidArgumentException;
use Tests\TestCase;

class PodmanRunnerTest extends TestCase
{
    private function runner(FakeProcessRunner $proc): PodmanRunner
    {
        return new PodmanRunner(['podman_bin' => 'podman', 'runtime_dir' => '/run/user/1000', 'command_timeout' => 90], $proc);
    }

    public function test_create_args_apply_every_security_and_resource_flag(): void
    {
        $spec = new SandboxSpec(
            name: 'hs-demo', image: 'docker.io/library/alpine:3.20', cpus: 0.5, memoryMb: 256, pidsLimit: 64,
            hostPort: 9310, containerPort: 8080, network: 'none', readOnly: true,
            env: ['APP_ENV' => 'production'],
            volumes: [
                ['host' => '/opt/jdy2/hs/demo', 'container' => '/app', 'ro' => true, 'relabel' => true],
                ['host' => '/run/jdy2-hs/gw', 'container' => '/run/hs/gw', 'ro' => true],
            ],
            command: ['sh', '-c', 'sleep 1'], workdir: '/app', envFile: '/opt/jdy2/hs/demo.env',
        );
        $proc = new FakeProcessRunner;
        $proc->responses['run'] = new ProcessResult(0, "abc123\n", '');
        $r = $this->runner($proc);

        $cid = $r->create($spec);
        $this->assertSame('abc123', $cid);

        $argv = $proc->argvs('run')[0];
        $joined = implode(' ', $argv);
        foreach ([
            '--cpus 0.5', '--memory 256m', '--memory-swap 256m', '--pids-limit 64',
            '--cap-drop ALL', '--security-opt no-new-privileges', '--network none', '--read-only', '--userns keep-id:uid=10001,gid=10001',
            '--tmpfs /tmp:rw,noexec,nosuid,size=256m,mode=1777', '-p 127.0.0.1:9310:8080', '-e APP_ENV=production',
            '-v /opt/jdy2/hs/demo:/app:ro,Z', '-v /run/jdy2-hs/gw:/run/hs/gw:ro', '--env-file /opt/jdy2/hs/demo.env', '-w /app', '--label hardsys=1',
        ] as $flag) {
            $this->assertStringContainsString($flag, $joined, "缺少 {$flag}");
        }
        $this->assertSame(['docker.io/library/alpine:3.20', 'sh', '-c', 'sleep 1'], array_slice($argv, -4));
        $runCall = $proc->calls[array_key_last($proc->calls)];
        $this->assertSame('/run/user/1000', $runCall['env']['XDG_RUNTIME_DIR']);
        $this->assertSame('unix:path=/run/user/1000/bus', $runCall['env']['DBUS_SESSION_BUS_ADDRESS']);
        $this->assertSame(90, $runCall['timeout']);
    }

    public function test_refuses_to_create_when_cgroup_manager_is_not_systemd(): void
    {
        $proc = new FakeProcessRunner;
        $proc->responses['info'] = new ProcessResult(0, "cgroupfs\n", '');
        $r = $this->runner($proc);
        try {
            $r->create(new SandboxSpec(name: 'hs-a', image: 'i', cpus: 1, memoryMb: 128, pidsLimit: 32));
            $this->fail('cgroupfs 下必须拒绝');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cgroupfs', $e->getMessage());
        }
        $this->assertSame([], $proc->argvs('run'), '不应真正执行 podman run');
    }

    public function test_publishing_to_non_loopback_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SandboxSpec(name: 'hs-x', image: 'i', cpus: 1, memoryMb: 128, pidsLimit: 32, hostPort: 9310, containerPort: 80, publishHost: '0.0.0.0');
    }

    public function test_bad_names_and_env_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SandboxSpec(name: 'Bad Name;rm', image: 'i', cpus: 1, memoryMb: 128, pidsLimit: 32);
    }

    public function test_cpus_formatting_has_no_trailing_zeros(): void
    {
        $proc = new FakeProcessRunner;
        $r = $this->runner($proc);
        $args = $r->createArgs(new SandboxSpec(name: 'hs-a', image: 'i', cpus: 2.0, memoryMb: 128, pidsLimit: 32));
        $this->assertSame('2', $args[array_search('--cpus', $args, true) + 1]);
        $args = $r->createArgs(new SandboxSpec(name: 'hs-a', image: 'i', cpus: 1.25, memoryMb: 128, pidsLimit: 32));
        $this->assertSame('1.25', $args[array_search('--cpus', $args, true) + 1]);
    }

    public function test_stats_parsing_and_list(): void
    {
        $proc = new FakeProcessRunner;
        $proc->responses['stats'] = new ProcessResult(0, json_encode([['CPU' => '12.5%', 'MemUsage' => '100.5MiB / 256MiB', 'PIDs' => 7]]), '');
        $proc->responses['ps'] = new ProcessResult(0, "hs-a\tUp 2 minutes\talpine\nhs-b\tExited (0)\tnginx\n", '');
        $r = $this->runner($proc);

        $s = $r->stats('hs-a');
        $this->assertSame(12.5, $s['cpu_percent']);
        $this->assertSame(100.5, $s['mem_usage_mb']);
        $this->assertSame(256.0, $s['mem_limit_mb']);
        $this->assertSame(7, $s['pids']);

        $list = $r->list();
        $this->assertCount(2, $list);
        $this->assertSame('hs-b', $list[1]['name']);
        $this->assertStringContainsString('label=hardsys=1', implode(' ', $proc->argvs('ps')[0]));
    }

    public function test_exec_and_running(): void
    {
        $proc = new FakeProcessRunner;
        $proc->responses['exec'] = new ProcessResult(0, "268435456\n", '');
        $proc->responses['inspect'] = new ProcessResult(0, "true\n", '');
        $r = $this->runner($proc);
        $this->assertSame('268435456', trim($r->exec('hs-a', ['cat', '/sys/fs/cgroup/memory.max'])['stdout']));
        $this->assertTrue($r->running('hs-a'));
        $this->assertSame(['podman', 'exec', 'hs-a', 'cat', '/sys/fs/cgroup/memory.max'], $proc->argvs('exec')[0]);
    }
}
