<?php

namespace Tests\Feature;

use App\Models\HsSandbox;
use App\Sandbox\PodmanRunner;
use App\Sandbox\Process\ProcessResult;
use App\Sandbox\QuotaExceededException;
use App\Sandbox\SandboxManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Unit\FakeProcessRunner;

class SandboxManagerTest extends TestCase
{
    use RefreshDatabase;

    private FakeProcessRunner $proc;

    private function manager(array $override = []): SandboxManager
    {
        $this->proc = new FakeProcessRunner;
        $this->proc->responses['run'] = fn (array $argv) => new ProcessResult(0, 'cid-'.substr(md5(implode(' ', $argv)), 0, 6), '');
        $this->proc->responses['container'] = new ProcessResult(1, '', '');   // exists -> no
        $cfg = array_merge((array) config('hardsys.sandbox'), [
            'total_cpu_cores' => 2.0, 'total_memory_mb' => 1024, 'port_min' => 9310, 'port_max' => 9311,
        ], $override);

        return new SandboxManager(new PodmanRunner($cfg, $this->proc), $cfg);
    }

    public function test_launch_records_row_allocates_port_and_runs_container(): void
    {
        $m = $this->manager();
        $row = $m->launch('demo', ['cpus' => 0.5, 'memory_mb' => 256, 'container_port' => 8080, 'command' => ['sleep', '9']]);

        $this->assertSame('hs-demo', $row->name);
        $this->assertSame('running', $row->status);
        $this->assertSame(9310, $row->host_port);
        $this->assertStringStartsWith('cid-', $row->container_id);
        $this->assertStringContainsString('-p 127.0.0.1:9310:8080', implode(' ', $this->proc->argvs('run')[0]));

        $u = $m->usage();
        $this->assertSame(0.5, $u['cpu_used']);
        $this->assertSame(256, $u['mem_used_mb']);
        $this->assertSame(1, $u['active']);
    }

    public function test_quota_is_enforced_and_nothing_is_created(): void
    {
        $m = $this->manager();
        $m->launch('a', ['cpus' => 1.5, 'memory_mb' => 512]);
        try {
            $m->launch('b', ['cpus' => 1.0, 'memory_mb' => 128]);
            $this->fail('应超 CPU 配额');
        } catch (QuotaExceededException $e) {
            $this->assertStringContainsString('CPU 配额不足', $e->getMessage());
        }
        $this->assertSame(1, HsSandbox::query()->count());
        $this->assertCount(1, $this->proc->argvs('run'));
    }

    public function test_ports_are_unique_and_exhaustion_is_reported(): void
    {
        $m = $this->manager(['total_cpu_cores' => 10, 'total_memory_mb' => 10000]);
        $a = $m->launch('a', ['cpus' => 0.1, 'memory_mb' => 64, 'container_port' => 80]);
        $b = $m->launch('b', ['cpus' => 0.1, 'memory_mb' => 64, 'container_port' => 80]);
        $this->assertSame([9310, 9311], [$a->host_port, $b->host_port]);
        $this->expectException(QuotaExceededException::class);
        $m->launch('c', ['cpus' => 0.1, 'memory_mb' => 64, 'container_port' => 80]);
    }

    public function test_destroy_frees_port_and_quota(): void
    {
        $m = $this->manager();
        $m->launch('a', ['cpus' => 1.0, 'memory_mb' => 512, 'container_port' => 80]);
        $this->proc->responses['container'] = new ProcessResult(0, '', '');  // exists -> yes
        $m->destroy('a');
        $this->assertNull(HsSandbox::query()->where('name', 'hs-a')->first(), '名字让出来');
        $row = HsSandbox::query()->where('name', 'like', 'hs-a~%')->first();
        $this->assertSame('removed', $row->status);
        $this->assertNull($row->host_port);
        $this->assertSame(0.0, $m->usage()['cpu_used']);
        $this->assertSame(['podman', 'rm', '-f', 'hs-a'], $this->proc->argvs('rm')[0]);
        // 同名可以再起
        $this->assertSame('hs-a', $m->launch('a', ['cpus' => 0.5, 'memory_mb' => 128, 'container_port' => 80])->name);
    }

    public function test_runner_failure_marks_row_failed(): void
    {
        $m = $this->manager();
        $this->proc->responses['run'] = new ProcessResult(125, '', 'Error: image not found');
        try {
            $m->launch('bad', ['cpus' => 0.5, 'memory_mb' => 128]);
            $this->fail('应失败');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('image not found', $e->getMessage());
        }
        $row = HsSandbox::query()->where('name', 'hs-bad')->first();
        $this->assertSame('failed', $row->status);
        // 失败的沙箱不再占配额
        $this->assertSame(0.0, $m->usage()['cpu_used']);
    }
}
