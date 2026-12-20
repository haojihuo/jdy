<?php

namespace Tests\Support;

use App\Domain\CubeBuild\LeaseService;
use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Domain\CubeBuild\Models\CubeStep;
use App\Domain\CubeBuild\RunService;
use App\Domain\CubeBuild\SystemReader;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Http;

/** 用后台真的搭建流程（领取、回执、重排）加上假的设计器，把一份蓝图从头搭到尾 */
trait RunsCubeBuild
{
    protected CubeDesigner $world;

    protected AiGenSession $session;

    protected CubeRun $run;

    /** @var array<string, mixed> */
    protected array $lease = [];

    /** @var array<string, string|null> 这一批里 代号 => 真实编号 */
    protected array $ids = [];

    /** @var list<array<string, mixed>> 领到过的批，按先后 */
    protected array $seen = [];

    protected function world(array $blueprint, bool $done = true): void
    {
        Http::preventStrayRequests();
        $this->world = new CubeDesigner;
        $this->app->instance(SystemReader::class, $this->world);
        $this->session = AiGenSession::query()->create([
            'company_id' => 7, 'user_id' => 42, 'mode' => SessionMode::Studio->value, 'stage' => Stage::Intent->value, 'status' => SessionStatus::Active->value,
            'phase' => SessionPhase::Ready->value, 'title' => '测试', 'intent_text' => '测试', 'token_usage' => [],
        ]);
        $this->draw($blueprint, $done);
    }

    /** 换一份图纸；$done = 全部画完了 */
    protected function draw(array $blueprint, bool $done = true): void
    {
        $this->session->update(['working_json' => $blueprint, 'phase' => ($done ? SessionPhase::Ready : SessionPhase::Generating)->value]);
    }

    protected function begin(): void
    {
        $this->lease = $this->app->make(LeaseService::class)->acquire(7, 42, '测试', CubeDesigner::APP, 'tab0123456789abcdef', $this->lease['token'] ?? null, true, true);
        $this->run = $this->runs()->start(7, 42, CubeDesigner::APP, $this->session, bin2hex(random_bytes(8)), 'normal', $this->lease, []);
        $this->seen = [];
    }

    protected function runs(): RunService
    {
        return $this->app->make(RunService::class);
    }

    protected function claim(bool $fresh = false): array
    {
        $this->app->make(LeaseService::class)->renew(7, 42, CubeDesigner::APP, $this->lease);

        return $this->runs()->claim($this->run, 42, $this->lease, $fresh);
    }

    /**
     * 一直搭到没有批可领。
     *
     * @param  (callable(array $batch, array $step): (array<string, mixed>|string|null))|null  $hook  每一步之前调；返回新的一批就换过去，返回 'skip' 表示这一批不搭了，返回 'halt' 整个停住
     * @return array<string, mixed> 最后一次的 wait
     */
    protected function build(?callable $hook = null, bool $fresh = false): array
    {
        for ($i = 0; $i < 400; $i++) {
            $got = $this->claim($fresh);
            $fresh = false;
            if ($got['batch'] === null) {
                return $got['wait'];
            }
            $this->seen[] = $got['batch'];
            if ($this->playBatch($got['batch'], $hook) === 'halt') {
                return ['reason' => 'halt'];
            }
        }
        $this->fail('一直领不完');
    }

    protected function playBatch(array $batch, ?callable $hook = null): ?string
    {
        restart:
        $this->ids = array_map(static fn (array $f): ?string => $f['id'] ?? null, (array) $batch['fields']);
        foreach ($batch['steps'] as $step) {
            if (! in_array($step['status'], ['pending', 'issued', 'failed'], true)) {
                continue;
            }
            $turn = $hook === null ? null : $hook($batch, $step);
            if (is_array($turn)) {
                $batch = $turn;
                $this->seen[] = $batch;

                goto restart;
            }
            if ($turn === 'skip' || $turn === 'halt') {
                return $turn;
            }
            $this->step($step);
        }

        return null;
    }

    protected function step(array $step): void
    {
        $did = $this->world->play($step, $this->ids);
        if ($step['writes']) {
            $row = CubeStep::query()->where('uid', $step['id'])->firstOrFail();
            $row->evidence_json = ['landed' => true, 'status' => 200] + ($did['evidence'] ?? []);
            $row->save();
        }
        $this->ids = ($did['refs'] ?? []) + $this->ids;
        $answer = $this->receipt($step, 'done', ['refs' => $did['refs'] ?? []]);
        $this->assertSame('accepted', $answer['results'][0]['result'], $step['action'].' 的回执没被接受');
    }

    protected function receipt(array $step, string $status, array $more = []): array
    {
        return $this->runs()->receipts($this->run, 42, $this->lease, [['id' => $step['id'], 'status' => $status] + $more]);
    }

    /** @return array<string, mixed> 重排的结果 */
    protected function replan(array $batch, string $reason = 'takeover', bool $withCanvas = true): array
    {
        return $this->runs()->replan($this->run, $this->runs()->batch($this->run, $batch['id']), 42, $this->lease, $reason, $withCanvas ? $this->world->current() : null);
    }

    protected function assertNothingParked(): void
    {
        $this->assertSame([], CubeBatch::query()->whereIn('status', ['parked', 'blocked'])->get(['title', 'error'])->toArray());
    }
}
