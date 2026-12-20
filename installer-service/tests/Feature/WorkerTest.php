<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Tasks\TaskRegistry;
use Tests\Support\FakeHandler;
use Tests\TestCase;

final class WorkerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app(TaskRegistry::class)->set('sandbox_clone', FakeHandler::class);
        FakeHandler::$recovered = [];
    }

    private function task(string $key, array $payload, string $status = 'PENDING'): Task
    {
        return Task::query()->create(['kind' => 'sandbox_clone', 'status' => $status, 'idempotency_key' => $key, 'payload' => $payload]);
    }

    public function test_runs_pending_in_order(): void
    {
        $a = $this->task('a', ['mode' => 'ok']);
        $b = $this->task('b', ['mode' => 'ok']);
        $this->artisan('installer:work', ['--once' => true]);
        $this->assertSame('SUCCEEDED', $a->refresh()->status);
        $this->assertSame('PENDING', $b->refresh()->status);
        $this->artisan('installer:work');
        $this->assertSame('SUCCEEDED', $b->refresh()->status);
        $this->assertSame(100, (int) $b->progress);
        $this->assertSame(1, (int) $b->attempts);
    }

    public function test_exception_goes_through_recover(): void
    {
        $t = $this->task('t', ['mode' => 'throw']);
        $this->artisan('installer:work');
        $t->refresh();
        $this->assertSame('COMPENSATED', $t->status);
        $this->assertSame(1, $t->result['journal'], 'recover 能读到出错前已落库的补偿记录');
        $this->assertSame('boom', $t->result['exception']);
        $this->assertSame([$t->id], FakeHandler::$recovered);
    }

    public function test_interrupted_running_task_is_recovered_before_new_work(): void
    {
        // 上一个 worker 被杀：任务停在 RUNNING
        $dead = $this->task('dead', ['mode' => 'ok'], 'RUNNING');
        $next = $this->task('next', ['mode' => 'ok']);
        $this->artisan('installer:work');
        $this->assertSame('COMPENSATED', $dead->refresh()->status);
        $this->assertSame('SUCCEEDED', $next->refresh()->status);
        $this->assertSame([$dead->id], FakeHandler::$recovered);
    }

    public function test_single_instance_lock(): void
    {
        $t = $this->task('l', ['mode' => 'ok']);
        $fp = fopen(storage_path('framework/installer-work.lock'), 'c');
        flock($fp, LOCK_EX);
        try {
            $this->artisan('installer:work')->expectsOutputToContain('另一个')->assertExitCode(0);
            $this->assertSame('PENDING', $t->refresh()->status);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
