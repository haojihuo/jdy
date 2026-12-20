<?php

namespace Tests\Unit;

use App\Models\HsPmSession;
use App\Pm\Research\Budget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetTest extends TestCase
{
    use RefreshDatabase;

    private function pmSession(array $attrs = []): HsPmSession
    {
        return HsPmSession::query()->create(array_merge([
            'system_id' => 1, 'company_id' => 1, 'status' => 'thinking', 'phase' => 'requirements', 'brief' => 'x', 'stats' => [], 'budget' => [],
            'started_at' => now()->subHours(3),
        ], $attrs));
    }

    public function test_time_fuse_counts_from_current_step_not_session_start(): void
    {
        $s = $this->pmSession();
        $this->assertStringContainsString('研究时长', (string) Budget::exceeded($s), '没有 step_started_at 时退回会话创建时间（3 小时前 → 超）');

        $s->setStats(['step_started_at' => now()->subMinutes(5)->getTimestamp()]);
        $this->assertNull(Budget::exceeded($s), '本步刚跑 5 分钟，隔夜续跑不该超时');

        $s->setStats(['step_started_at' => now()->subMinutes(61)->getTimestamp()]);
        $this->assertStringContainsString('研究时长', (string) Budget::exceeded($s));
    }

    public function test_other_fuses(): void
    {
        $s = $this->pmSession(['started_at' => now()]);
        $this->assertNull(Budget::exceeded($s));
        $s->setStats(['searches' => 2000]);
        $this->assertStringContainsString('检索次数', (string) Budget::exceeded($s));
        $s->setStats(['searches' => 0]);
        $s->loop_count = 400;
        $s->save();
        $this->assertStringContainsString('循环次数', (string) Budget::exceeded($s));
        $s->status = 'stopped';
        $s->save();
        $this->assertSame('用户已停止', Budget::exceeded($s));
    }
}
