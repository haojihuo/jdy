<?php

namespace App\Pipeline;

use App\Deploy\DeployService;
use App\Jobs\RunPipelineJob;
use App\Models\HsPipelineRun;
use App\Models\HsPipelineStep;
use App\Models\HsPlan;
use App\Models\HsPmSession;
use App\Models\HsPrototype;
use App\Models\HsSystem;
use App\Models\HsVersion;
use App\Pm\Emitter;
use App\Proto\ProtoBuilder;
use App\Proto\ProtoLint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * 代码生成流水线的状态机（里程碑 §5）：
 *   spec → backend → frontend → assemble → selfcheck（六项，失败回修 ≤ max_repairs）→ deploy（沙箱 + 冒烟，失败回修）→ deliver（hs_versions + current_version）
 * 心跳写在 run.stats.heartbeat_at（每步 / 每个单元 / 每项自检），工作台据此判 stuck；时间预算 hardsys.pipeline.time_budget。
 * 「从这一步重跑」= 同一条 run，from_step 之前的步骤保留结果，之后的重置。事件 / 日志走 PM 会话的 Emitter（type=pipeline）。
 */
final class PipelineOrchestrator
{
    public function __construct(
        private readonly CodeSpec $codeSpec,
        private readonly BackendWriter $backend,
        private readonly FrontendWriter $frontend,
        private readonly Assembler $assembler,
        private readonly SelfCheck $selfCheck,
        private readonly Repairer $repairer,
        private readonly Smoke $smoke,
        private readonly DeployService $deploy,
        private readonly ProtoBuilder $protoBuilder,
        private readonly PipelineFiles $files,
        private readonly Emitter $emit,
    ) {}

    /** 新开一次运行（目标版本 = 已有版本最大值 + 1）。有正在跑的就拒绝。 */
    public function start(HsSystem $system, HsPmSession $s, HsPlan $plan, HsPrototype $proto, int $userId): HsPipelineRun
    {
        // 「有没有在跑的」和「建新运行」放进同一个事务，并先锁住系统行（审计 Z-119）：
        // 原来是先查后建、中间没有锁，双击会建出两条同版本号的运行，抢同一个工作区
        $run = DB::transaction(function () use ($system, $s, $plan, $proto, $userId): HsPipelineRun {
            HsSystem::query()->whereKey($system->id)->lockForUpdate()->first();
            if (HsPipelineRun::query()->where('system_id', $system->id)->whereIn('status', HsPipelineRun::ACTIVE)->exists()) {
                throw new RuntimeException('上一次流水线还没了结：在跑的等它结束（或标记卡住后重跑），待确认发布的先确认或取消');
            }
            $version = (int) max((int) HsVersion::query()->where('system_id', $system->id)->max('version'), (int) HsPipelineRun::query()->where('system_id', $system->id)->max('version')) + 1;
            $run = HsPipelineRun::query()->create([
                'system_id' => $system->id, 'session_id' => $s->id, 'plan_id' => $plan->id, 'prototype_id' => $proto->id, 'version' => $version,
                'status' => 'queued', 'step' => 'spec', 'budget' => max(600, (int) config('hardsys.pipeline.time_budget', 5400)), 'started_by' => $userId,
                'stats' => ['repairs' => 0, 'smoke_repairs' => 0, 'heartbeat_at' => now()->toIso8601String()],
            ]);
            foreach (HsPipelineRun::STEPS as $i => $name) {
                HsPipelineStep::query()->create(['run_id' => $run->id, 'name' => $name, 'seq' => $i + 1, 'status' => 'pending']);
            }
            if ($system->status !== 'deployed') {
                $system->forceFill(['status' => 'developing'])->save();
            }

            return $run;
        });
        $version = (int) $run->version;
        $this->emit->emit($s, 'pipeline', ['run_id' => $run->id, 'version' => $version, 'status' => 'queued', 'step' => 'spec', 'message' => '排队中']);
        $this->emit->card($s, 'pipeline', "开发 v{$version} 开始", ['run_id' => $run->id, 'version' => $version]);
        RunPipelineJob::dispatch($run->id)->onQueue('hardsys');

        return $run;
    }

    /** 从某一步重跑（failed / stuck / cancelled 的 run）。 */
    public function rerun(HsPipelineRun $run, string $fromStep, int $userId): HsPipelineRun
    {
        if (! in_array($fromStep, HsPipelineRun::STEPS, true)) {
            throw new RuntimeException("未知步骤：{$fromStep}");
        }
        $idx = array_search($fromStep, HsPipelineRun::STEPS, true);
        // 状态检查 + 改成 queued 放进事务并锁系统行（审计 Z-119，同 start）：连点两次「重跑」不会投出两个 Job
        DB::transaction(function () use ($run, $fromStep, $idx, $userId): void {
            HsSystem::query()->whereKey($run->system_id)->lockForUpdate()->first();
            $run->refresh();
            if (! $run->canRerun()) {
                throw new RuntimeException("当前状态 {$run->status} 不能重跑");
            }
            if (HsPipelineRun::query()->where('system_id', $run->system_id)->whereKeyNot($run->id)->whereIn('status', HsPipelineRun::ACTIVE)->exists()) {
                throw new RuntimeException('这个系统另有流水线在跑');
            }
            // 之前的步骤必须都 ok（spec 之外的步骤还要求工作区仍在）
            foreach ($run->steps as $st) {
                if ($st->seq - 1 < $idx && $st->status !== 'ok') {
                    throw new RuntimeException('步骤「'.HsPipelineRun::STEP_LABELS[$st->name].'」没有成功过，不能从「'.HsPipelineRun::STEP_LABELS[$fromStep].'」开始');
                }
            }
            $system = HsSystem::query()->findOrFail($run->system_id);
            if ($fromStep !== 'spec' && ! is_dir($this->assembler->root($system->slug, $run->version))) {
                throw new RuntimeException('工作区已不存在，只能从「代码规格」重跑');
            }
            HsPipelineStep::query()->where('run_id', $run->id)->where('seq', '>', $idx)->update(['status' => 'pending', 'error' => null, 'output' => null, 'started_at' => null, 'finished_at' => null, 'duration_ms' => 0]);
            $stats = array_merge((array) $run->stats, ['heartbeat_at' => now()->toIso8601String(), 'rerun_by' => $userId, 'reruns' => (int) (($run->stats ?? [])['reruns'] ?? 0) + 1]);
            if ($idx <= (int) array_search('selfcheck', HsPipelineRun::STEPS, true)) {
                // 自检及之前的步骤重跑 = 代码会变：之前的发布确认作废，自检通过后要重新确认（审计 Z-094）
                $stats['publish_confirmed'] = false;
            }
            $run->forceFill(['status' => 'queued', 'step' => $fromStep, 'from_step' => $fromStep, 'error' => null, 'finished_at' => null, 'stats' => $stats])->save();
        });
        $s = HsPmSession::query()->find($run->session_id);
        if ($s !== null) {
            $this->emit->emit($s, 'pipeline', ['run_id' => $run->id, 'version' => $run->version, 'status' => 'queued', 'step' => $fromStep, 'message' => '从「'.HsPipelineRun::STEP_LABELS[$fromStep].'」重跑']);
            $this->emit->log($s, "流水线 v{$run->version} 从「".HsPipelineRun::STEP_LABELS[$fromStep].'」重跑');
        }
        RunPipelineJob::dispatch($run->id)->onQueue('hardsys');

        return $run;
    }

    /**
     * 管理员确认发布（审计 Z-094）：停在「待确认发布」的 run 从部署步继续。
     * 原来自检一过就自动部署并对可见成员生效，中间没有人看过 AI 写的代码。
     */
    public function confirmPublish(HsPipelineRun $run, int $userId): HsPipelineRun
    {
        DB::transaction(function () use ($run, $userId): void {
            HsSystem::query()->whereKey($run->system_id)->lockForUpdate()->first();
            $run->refresh();
            if ($run->status !== HsPipelineRun::AWAITING_PUBLISH) {
                throw new RuntimeException("当前状态 {$run->status} 不需要确认发布");
            }
            $system = HsSystem::query()->findOrFail($run->system_id);
            if (! is_dir($this->assembler->root($system->slug, $run->version))) {
                throw new RuntimeException('工作区已不存在，只能从「代码规格」重跑');
            }
            $run->forceFill(['status' => 'queued', 'step' => 'deploy', 'from_step' => 'deploy', 'error' => null, 'finished_at' => null,
                'stats' => array_merge((array) $run->stats, ['heartbeat_at' => now()->toIso8601String(), 'publish_confirmed' => true, 'publish_confirmed_by' => $userId, 'publish_confirmed_at' => now()->toIso8601String()])])->save();
        });
        $s = HsPmSession::query()->find($run->session_id);
        if ($s !== null) {
            $this->emit->emit($s, 'pipeline', ['run_id' => $run->id, 'version' => $run->version, 'status' => 'queued', 'step' => 'deploy', 'message' => '已确认发布，排队部署']);
            $this->emit->log($s, "流水线 v{$run->version}：管理员已确认发布");
        }
        RunPipelineJob::dispatch($run->id)->onQueue('hardsys');

        return $run;
    }

    /** 队列里跑的整条链。 */
    public function run(HsPipelineRun $run): void
    {
        $run->refresh();
        if (! $run->isBusy()) {
            return;
        }
        // 按系统互斥（审计 Z-119）：worker 可以开多个之后，「取消后立刻重开」时旧任务可能还没停到下一步，
        // 两个任务不能同时写同一套系统的工作区。等最多一分钟，等不到就让这次失败（可从这一步重跑）
        $lock = Cache::lock('hs:pipeline:system:'.$run->system_id, 7500);
        $got = false;
        for ($i = 0; $i < 30 && ! ($got = (bool) $lock->get()); $i++) {
            sleep(2);
        }
        if (! $got) {
            $this->fail($run, '这套系统上一次流水线还没完全停下（取消后要等它停在下一步），稍后从这一步重跑');

            return;
        }
        try {
            $this->runLocked($run);
        } finally {
            $lock->release();
        }
    }

    private function runLocked(HsPipelineRun $run): void
    {
        $system = HsSystem::query()->findOrFail($run->system_id);
        $s = HsPmSession::query()->findOrFail($run->session_id);
        $plan = HsPlan::query()->findOrFail($run->plan_id);
        $proto = HsPrototype::query()->findOrFail($run->prototype_id);
        $protoSpec = (array) $proto->spec;
        $slug = $system->slug;
        $root = $this->assembler->root($slug, $run->version);
        $startedAt = microtime(true);
        // 条件更新：等锁的这段时间里可能已被取消
        if (HsPipelineRun::query()->whereKey($run->id)->whereIn('status', HsPipelineRun::BUSY)->update(['status' => 'running', 'started_at' => $run->started_at ?? now()]) === 0) {
            return;
        }
        $run->refresh();
        $from = $run->from_step ?? 'spec';
        $fromIdx = (int) array_search($from, HsPipelineRun::STEPS, true);
        $budget = (int) $run->budget;
        $ctx = ['commit' => null, 'report' => (array) ($run->report ?? []), 'deployment' => null];

        try {
            foreach (HsPipelineRun::STEPS as $i => $name) {
                $row = HsPipelineStep::query()->where('run_id', $run->id)->where('name', $name)->firstOrFail();
                if ($i < $fromIdx && $row->status === 'ok') {
                    // 重跑：保留之前的结果
                    $ctx['commit'] = ($row->output['commit'] ?? null) ?: $ctx['commit'];

                    continue;
                }
                $elapsed = (int) (microtime(true) - $startedAt);
                if ($elapsed > $budget) {
                    throw new RuntimeException(sprintf('已用时 %d 分钟，超过时间预算（%d 分钟），停在「%s」之前；可从这一步重跑', intdiv($elapsed, 60), intdiv($budget, 60), HsPipelineRun::STEP_LABELS[$name]));
                }
                // 每一步开始前都重新看一眼库里的状态（审计 Z-119）：被取消 / 标卡住就停，不再往下烧 token
                $this->assertStillRunning($run);
                if ($name === 'deploy' && $this->needsPublishConfirm($run)) {
                    $this->pauseForPublish($s, $run, '自检通过，等待管理员确认发布');

                    return;
                }
                $this->beginStep($s, $run, $row, $name);
                $t0 = microtime(true);
                $tokensBefore = $this->sessionTokens($s);
                try {
                    $output = match ($name) {
                        'spec' => $this->stepSpec($s, $run, $system, $plan, $protoSpec, $slug),
                        'backend' => $this->stepBackend($s, $run, $root, $from === 'backend'),
                        'frontend' => $this->stepFrontend($s, $run, $root, $proto, $protoSpec, $slug, $from === 'frontend'),
                        'assemble' => $this->stepAssemble($s, $run, $root, $ctx),
                        'selfcheck' => $this->stepSelfCheck($s, $run, $root, $ctx),
                        'deploy' => $this->stepDeploy($s, $run, $system, $root, $ctx),
                        'deliver' => $this->stepDeliver($s, $run, $system, $root, $ctx),
                    };
                } catch (PipelinePaused $e) {
                    // 不是失败：这一步稍后（确认发布后）重新跑
                    $row->forceFill(['status' => 'pending', 'error' => null, 'finished_at' => null, 'duration_ms' => (int) ((microtime(true) - $t0) * 1000), 'tokens' => $this->sessionTokens($s) - $tokensBefore])->save();
                    throw $e;
                } catch (Throwable $e) {
                    $row->forceFill(['status' => 'failed', 'error' => mb_substr($e instanceof PipelineAborted ? '已取消' : $e->getMessage(), 0, 500), 'finished_at' => now(), 'duration_ms' => (int) ((microtime(true) - $t0) * 1000), 'tokens' => $this->sessionTokens($s) - $tokensBefore])->save();
                    throw $e;
                }
                $row->forceFill(['status' => 'ok', 'output' => $output, 'error' => null, 'finished_at' => now(), 'duration_ms' => (int) ((microtime(true) - $t0) * 1000), 'tokens' => $this->sessionTokens($s) - $tokensBefore])->save();
                $this->emit->emit($s, 'pipeline', ['run_id' => $run->id, 'version' => $run->version, 'status' => 'running', 'step' => $name, 'step_status' => 'ok', 'progress' => ($i + 1) / count(HsPipelineRun::STEPS), 'message' => HsPipelineRun::STEP_LABELS[$name].'完成']);
            }
        } catch (PipelineAborted $e) {
            // 状态已经由取消 / 标卡住的一方写好，这里不覆盖
            $this->emit->log($s, "流水线 v{$run->version} 已停止：".$e->getMessage(), 'warn');
        } catch (PipelinePaused $e) {
            $this->pauseForPublish($s, $run, $e->getMessage());
        } catch (Throwable $e) {
            $this->fail($run, $e->getMessage());
        }
    }

    public function fail(HsPipelineRun $run, string $error): void
    {
        // 条件更新：只把还在跑的标成失败，不把已取消 / 已卡住 / 已成功的状态改掉
        $changed = HsPipelineRun::query()->whereKey($run->id)->whereIn('status', HsPipelineRun::BUSY)
            ->update(['status' => 'failed', 'error' => mb_substr($error, 0, 500), 'finished_at' => now()]);
        $run->refresh();
        if ($changed === 0) {
            return;
        }
        HsPipelineStep::query()->where('run_id', $run->id)->where('status', 'running')->update(['status' => 'failed', 'error' => mb_substr($error, 0, 500), 'finished_at' => now()]);
        $s = HsPmSession::query()->find($run->session_id);
        if ($s !== null) {
            $this->emit->emit($s, 'pipeline', ['run_id' => $run->id, 'version' => $run->version, 'status' => 'failed', 'step' => $run->step, 'error' => $run->error]);
            $this->emit->message($s, 'assistant', 'error', "开发 v{$run->version} 在「".(HsPipelineRun::STEP_LABELS[$run->step] ?? $run->step)."」失败：{$run->error}", ['run_id' => $run->id, 'step' => $run->step]);
        }
    }

    /** 心跳超时 → stuck（沙箱与日志保留；工作台可「从这一步重跑」）。返回是否刚刚标记。 */
    public function markStuckIfNeeded(HsPipelineRun $run): bool
    {
        if ($run->status !== 'running') {
            return false;
        }
        $age = $run->heartbeatAgeSeconds();
        $limit = max(60, (int) config('hardsys.pipeline.stuck_minutes', 15) * 60);
        if ($age === null || $age < $limit) {
            return false;
        }
        $run->forceFill(['status' => 'stuck', 'error' => sprintf('「%s」已 %d 分钟没有心跳，worker 可能被杀；可从这一步重跑', HsPipelineRun::STEP_LABELS[$run->step] ?? $run->step, intdiv($age, 60))])->save();
        HsPipelineStep::query()->where('run_id', $run->id)->where('status', 'running')->update(['status' => 'failed', 'error' => '卡住（无心跳）']);
        $s = HsPmSession::query()->find($run->session_id);
        if ($s !== null) {
            $this->emit->emit($s, 'pipeline', ['run_id' => $run->id, 'version' => $run->version, 'status' => 'stuck', 'step' => $run->step, 'error' => $run->error]);
            $this->emit->log($s, "流水线 v{$run->version} 卡住：{$run->error}", 'warn');
        }

        return true;
    }

    // ------------------------------------------------------------------ 步骤

    /** @param array<string, mixed> $protoSpec  @return array<string, mixed> */
    private function stepSpec(HsPmSession $s, HsPipelineRun $run, HsSystem $system, HsPlan $plan, array $protoSpec, string $slug): array
    {
        if ($protoSpec === [] || empty($protoSpec['entities'])) {
            throw new RuntimeException('原型规格为空（没有实体），不能生成代码');
        }
        $this->heartbeat($s, $run, '拷贝 base-kit');
        $root = $this->assembler->prepare($slug, $run->version);
        $this->heartbeat($s, $run, '提炼代码规格');
        $spec = $this->codeSpec->build($s, $system, $plan, $protoSpec);
        $run->forceFill(['spec' => $spec])->save();
        $n = count($spec['entities']);
        $m = count(CodeSpec::endpoints($spec));
        $this->emit->log($s, "代码规格：{$n} 个实体、{$m} 个接口、".count($spec['permissions']).' 个权限点');

        return ['entities' => $n, 'endpoints' => $m, 'permissions' => count($spec['permissions']), 'root' => $root];
    }

    /** @return array<string, mixed> */
    private function stepBackend(HsPmSession $s, HsPipelineRun $run, string $root, bool $isRerun): array
    {
        $spec = (array) $run->spec;
        if ($isRerun) {
            $this->assembler->reset($root, 'backend');
        }
        $written = $this->backend->scaffold($root, $spec, $this->files);
        $n = count($spec['entities']);
        $done = 0;
        $results = $this->backend->entities($s, $root, $spec, null, function (string $key, array $r) use ($s, $run, $n, &$done): void {
            $done++;
            $this->heartbeat($s, $run, "生成后端 {$done}/{$n}：{$key}".($r['error'] ? '（失败）' : ''));
            if ($r['error']) {
                $this->emit->log($s, "实体 {$key} 后端生成失败：{$r['error']}", 'warn');
            }
        });
        $failed = array_keys(array_filter($results, fn (array $r): bool => $r['error'] !== null));
        if ($failed !== []) {
            $this->emit->log($s, '重试失败实体：'.implode(', ', $failed));
            $results = array_merge($results, $this->backend->entities($s, $root, $spec, $failed));
            $still = array_keys(array_filter($results, fn (array $r): bool => $r['error'] !== null));
            if ($still !== []) {
                throw new RuntimeException('后端生成失败：'.implode(', ', $still).'（'.($results[$still[0]]['error'] ?? '').'）');
            }
        }
        foreach ($results as $r) {
            array_push($written, ...$r['files']);
        }
        $this->emit->log($s, '后端代码：'.count($written).' 个文件');

        return ['files' => count($written), 'entities' => $n, 'list' => array_values(array_unique($written))];
    }

    /** @param array<string, mixed> $protoSpec  @return array<string, mixed> */
    private function stepFrontend(HsPmSession $s, HsPipelineRun $run, string $root, HsPrototype $proto, array $protoSpec, string $slug, bool $isRerun): array
    {
        $spec = (array) $run->spec;
        if ($isRerun) {
            $this->assembler->reset($root, 'frontend');
        }
        $protoWeb = $this->protoBuilder->webDir($slug, $proto->version);
        if (! is_dir($protoWeb.'/src/pages')) {
            throw new RuntimeException("原型 v{$proto->version} 的源码不在了（{$protoWeb}），不能转真页面");
        }
        $written = $this->frontend->scaffold($root, $protoSpec, $this->files);
        $protoFiles = $this->protoPageFiles($proto, $protoSpec);
        $n = count($protoSpec['pages']);
        $done = 0;
        $results = $this->frontend->pages($s, $root, $protoWeb, $spec, $protoSpec, $protoFiles, null, function (string $key, array $r) use ($s, $run, $n, &$done): void {
            $done++;
            $this->heartbeat($s, $run, "生成前端 {$done}/{$n}：{$key}".($r['error'] ? '（失败）' : ''));
            if ($r['error']) {
                $this->emit->log($s, "页面 {$key} 转真页面失败：{$r['error']}", 'warn');
            }
        });
        $failed = array_keys(array_filter($results, fn (array $r): bool => $r['error'] !== null));
        if ($failed !== []) {
            $this->emit->log($s, '重试失败页面：'.implode(', ', $failed));
            $results = array_merge($results, $this->frontend->pages($s, $root, $protoWeb, $spec, $protoSpec, $protoFiles, $failed));
            $still = array_keys(array_filter($results, fn (array $r): bool => $r['error'] !== null));
            if ($still !== []) {
                throw new RuntimeException('前端生成失败：'.implode(', ', $still).'（'.($results[$still[0]]['error'] ?? '').'）');
            }
        }
        $pageFiles = [];
        foreach ($results as $key => $r) {
            $pageFiles[$key] = array_map(fn (string $f): string => substr($f, 4), $r['files']);   // 去掉 web/ 前缀给 lint
            array_push($written, ...$r['files']);
        }
        // 静态红线（@/proto 残留、axios、写死颜色…）→ 回修
        $maxRepairs = max(0, (int) config('hardsys.pipeline.max_repairs', 2));
        for ($round = 1; ; $round++) {
            $errors = [];
            $files = [];
            foreach ($pageFiles as $key => $fs) {
                $page = $this->pageByKey($protoSpec, $key);
                $r = FrontendWriter::lint($root.'/web', $fs, $page['file'] ?? null);
                if (! $r['ok']) {
                    array_push($errors, ...$r['errors']);
                    array_push($files, ...array_map(fn (array $e): string => 'web/'.$e['file'], $r['errors']));
                }
            }
            if ($errors === []) {
                break;
            }
            if ($round > $maxRepairs) {
                throw new RuntimeException("前端静态检查未通过：\n".ProtoLint::describe($errors));
            }
            $this->heartbeat($s, $run, "前端静态检查回修（第 {$round} 轮）");
            $rep = $this->repairer->repair($s, $root, $spec, [['name' => 'lint', 'label' => '前端静态红线', 'detail' => ProtoLint::describe($errors), 'files' => array_values(array_unique($files))]], $round);
            if ($rep['error']) {
                throw new RuntimeException('前端回修失败：'.$rep['error']);
            }
            array_push($written, ...$rep['files']);
        }
        $this->emit->log($s, '前端代码：'.count(array_unique($written)).' 个文件');

        return ['files' => count(array_unique($written)), 'pages' => $n, 'list' => array_values(array_unique($written))];
    }

    /** @param array<string, mixed> $ctx  @return array<string, mixed> */
    private function stepAssemble(HsPmSession $s, HsPipelineRun $run, string $root, array &$ctx): array
    {
        $this->heartbeat($s, $run, '链接 vendor / node_modules');
        $this->assembler->link($root);
        $this->heartbeat($s, $run, 'git 提交');
        $ctx['commit'] = $this->assembler->commit($root, "v{$run->version}: 流水线初始生成");
        $files = $this->assembler->files($root);
        $this->emit->log($s, '装配完成：'.count($files).' 个文件，commit '.substr($ctx['commit'], 0, 8));

        return ['commit' => $ctx['commit'], 'files' => count($files)];
    }

    /** @param array<string, mixed> $ctx  @return array<string, mixed> */
    private function stepSelfCheck(HsPmSession $s, HsPipelineRun $run, string $root, array &$ctx): array
    {
        $spec = (array) $run->spec;
        $maxRepairs = max(0, (int) config('hardsys.pipeline.max_repairs', 2));
        $only = null;
        $report = [];
        for ($round = 0; ; $round++) {
            $r = $this->selfCheck->run($root, $only, function (array $c) use ($s, $run, &$report): void {
                $report[$c['name']] = $c;
                $this->heartbeat($s, $run, '自检：'.$c['label'].($c['ok'] ? ' ✓' : ' ✗'));
                $this->emit->log($s, '自检「'.$c['label'].'」'.($c['ok'] ? '通过' : '未通过').sprintf('（%.1fs）', $c['ms'] / 1000), $c['ok'] ? 'info' : 'warn');
            });
            $failed = array_values(array_filter($report, fn (array $c): bool => ! $c['ok']));
            if ($failed === []) {
                break;
            }
            $failedNames = array_column($failed, 'name');
            if (in_array('locked', $failedNames, true)) {
                // 锁定文件被改：不回修，直接拦（这是红线，不是 bug）
                throw new RuntimeException($report['locked']['detail']);
            }
            if ($round >= $maxRepairs) {
                throw new RuntimeException('自检未通过（回修 '.$round.' 轮后仍失败：'.implode('、', array_map(fn (string $n): string => SelfCheck::LABELS[$n], $failedNames))."）：\n".mb_substr($failed[0]['detail'], 0, 1200));
            }
            $this->heartbeat($s, $run, '回修第 '.($round + 1).' 轮：'.implode('、', array_map(fn (string $n): string => SelfCheck::LABELS[$n], $failedNames)));
            $rep = $this->repairer->repair($s, $root, $spec, $failed, $round + 1);
            $run->mergeStats(['repairs' => (int) (($run->stats ?? [])['repairs'] ?? 0) + 1]);
            if ($rep['error']) {
                throw new RuntimeException('回修失败：'.$rep['error']);
            }
            $this->emit->log($s, '回修（'.$rep['model'].'）改了 '.count($rep['files']).' 个文件：'.implode(', ', array_slice($rep['files'], 0, 6)));
            $ctx['commit'] = $this->assembler->commit($root, 'v'.$run->version.': 回修第 '.($round + 1).' 轮（'.implode('、', $failedNames).'）');
            // 复检：失败项 + 锁定 + 被改一侧的全部检查
            $touchedBackend = (bool) array_filter($rep['files'], fn (string $f): bool => ! str_starts_with($f, 'web/'));
            $touchedFrontend = (bool) array_filter($rep['files'], fn (string $f): bool => str_starts_with($f, 'web/'));
            $only = array_values(array_unique(array_merge($failedNames, ['locked'], $touchedBackend ? ['php', 'routes', 'phpunit'] : [], $touchedFrontend ? ['tsc', 'vite'] : [])));
        }
        $ctx['report']['selfcheck'] = array_values($report);
        $run->forceFill(['report' => $ctx['report']])->save();
        $this->emit->log($s, '自检六项全部通过');

        return ['checks' => array_map(fn (array $c): array => ['name' => $c['name'], 'ok' => $c['ok'], 'ms' => $c['ms']], array_values($report)), 'repairs' => (int) (($run->stats ?? [])['repairs'] ?? 0), 'commit' => $ctx['commit']];
    }

    /** @param array<string, mixed> $ctx  @return array<string, mixed> */
    private function stepDeploy(HsPmSession $s, HsPipelineRun $run, HsSystem $system, string $root, array &$ctx): array
    {
        $spec = (array) $run->spec;
        $maxRepairs = max(0, (int) config('hardsys.pipeline.max_repairs', 2));
        for ($round = 0; ; $round++) {
            $this->heartbeat($s, $run, '部署到沙箱');
            $this->assembler->chmodForDeploy($root);
            // 复核 R2-12：取消可能落在 deploy() 里面（库、env、镜像准备要几十秒）。把「还在跑吗」的检查交给它在销毁旧沙箱前再做一次
            $dep = $this->deploy->deploy($system, ['source' => $root, 'label' => "v{$run->version}", 'guard' => fn () => $this->assertStillRunning($run)], $run->started_by, fn (string $line) => $this->emit->log($s, '部署：'.$line));
            $ctx['deployment'] = $dep->id;
            if (HsPipelineRun::query()->whereKey($run->id)->value('status') !== 'running') {
                // 取消来得比「销毁旧沙箱」还晚：新代码已经在沙箱里跑着了，回不去。如实记下来，别让界面只显示「已取消」
                $run->mergeStats(['cancelled_after_deploy' => $dep->id]);
                $this->emit->log($s, "取消到达时部署已经完成：沙箱里现在是 v{$run->version} 的新代码（部署 #{$dep->id}），如需回退请重新部署上一个版本", 'warn');
            }
            $this->heartbeat($s, $run, '沙箱冒烟');
            $smoke = $this->smoke->run($system, $spec);
            $smoke += ['name' => 'smoke', 'label' => SelfCheck::LABELS['smoke'], 'ms' => 0];
            $ctx['report']['smoke'] = $smoke;
            $run->forceFill(['report' => $ctx['report']])->save();
            if ($smoke['ok']) {
                $this->emit->log($s, $smoke['detail']);
                break;
            }
            $this->emit->log($s, $smoke['detail'], 'warn');
            if ($round >= $maxRepairs) {
                throw new RuntimeException('沙箱冒烟未通过（回修 '.$round.' 轮后仍失败）：'.mb_substr($smoke['detail'], 0, 800));
            }
            $this->heartbeat($s, $run, '冒烟回修第 '.($round + 1).' 轮');
            if ((bool) config('hardsys.pipeline.publish_confirm', true)) {
                // 复核 R2-13：回修一开始就把「管理员已确认发布」作废。原来等回修成功才回到待确认，
                // 回修改了文件之后中途抛错的话确认标记还在，管理员从 deploy 重跑就会带着没人看过的改动上线
                $run->mergeStats(['publish_confirmed' => false]);
            }
            $rep = $this->repairer->repair($s, $root, $spec, [$smoke], $round + 1);
            $run->mergeStats(['smoke_repairs' => (int) (($run->stats ?? [])['smoke_repairs'] ?? 0) + 1]);
            if ($rep['error']) {
                throw new RuntimeException('冒烟回修失败：'.$rep['error']);
            }
            // 回修后最少要过 php / routes / phpunit 再上沙箱
            $re = $this->selfCheck->run($root, ['locked', 'php', 'routes', 'phpunit']);
            if (! $re['ok']) {
                throw new RuntimeException('冒烟回修后自检又失败：'.implode('、', array_map(fn (string $n): string => SelfCheck::LABELS[$n], $re['failed'])));
            }
            $ctx['commit'] = $this->assembler->commit($root, 'v'.$run->version.': 冒烟回修第 '.($round + 1).' 轮');
            if ((bool) config('hardsys.pipeline.publish_confirm', true)) {
                // 回修改了管理员确认过的代码：不能带着没人看过的改动自动上线，回到「待确认发布」（审计 Z-094）
                throw new PipelinePaused('冒烟回修改动了代码（第 '.($round + 1).' 轮），需要管理员重新确认发布');
            }
        }

        return ['deployment_id' => $ctx['deployment'], 'smoke' => count($smoke['cases'] ?? []), 'commit' => $ctx['commit']];
    }

    /** @param array<string, mixed> $ctx  @return array<string, mixed> */
    private function stepDeliver(HsPmSession $s, HsPipelineRun $run, HsSystem $system, string $root, array &$ctx): array
    {
        $spec = (array) $run->spec;
        $files = $this->assembler->files($root);
        $changelog = $this->changelog($run, $spec, $ctx, count($files));
        $version = HsVersion::query()->updateOrCreate(['system_id' => $system->id, 'version' => $run->version], [
            'run_id' => $run->id, 'commit' => $ctx['commit'], 'changelog' => $changelog, 'reports' => $ctx['report'],
            'workspace_path' => $this->assembler->relative($system->slug, $run->version), 'files_count' => count($files),
            'deployment_id' => $ctx['deployment'], 'status' => $ctx['deployment'] ? 'deployed' : 'built', 'created_by' => $run->started_by,
        ]);
        // 条件更新（审计 Z-119）：只有库里仍是 running 才算成功并切版本；这期间被取消就停在这里，不切 current_version
        if (HsPipelineRun::query()->whereKey($run->id)->where('status', 'running')->update(['status' => 'succeeded', 'version_id' => $version->id, 'finished_at' => now(), 'error' => null]) === 0) {
            throw new PipelineAborted('交付前运行已被取消');
        }
        $run->refresh();
        HsVersion::query()->where('system_id', $system->id)->whereKeyNot($version->id)->where('status', 'deployed')->update(['status' => 'retired']);
        $system->refresh()->forceFill(['current_version_id' => $version->id])->save();
        $this->emit->emit($s, 'pipeline', ['run_id' => $run->id, 'version' => $run->version, 'status' => 'succeeded', 'step' => 'deliver', 'progress' => 1, 'version_id' => $version->id]);
        $this->emit->card($s, 'pipeline', "v{$run->version} 已交付并部署", ['run_id' => $run->id, 'version' => $run->version, 'version_id' => $version->id, 'commit' => $ctx['commit'], 'deployment_id' => $ctx['deployment']]);
        $this->emit->message($s, 'assistant', 'text', "v{$run->version} 开发完成：".count($spec['entities']).' 个实体、'.count(CodeSpec::endpoints($spec)).' 个接口、'.count($spec['menus']).' 个菜单，自检七项通过'
            .((int) (($run->stats ?? [])['repairs'] ?? 0) > 0 ? '（回修 '.(int) $run->stats['repairs'].' 轮）' : '').'，已部署到沙箱。左侧栏打开这个系统就能用；右侧「输出」看版本与自检报告。');

        return ['version_id' => $version->id, 'commit' => $ctx['commit'], 'files' => count($files)];
    }

    // ------------------------------------------------------------------ helpers

    private function beginStep(HsPmSession $s, HsPipelineRun $run, HsPipelineStep $row, string $name): void
    {
        $row->forceFill(['status' => 'running', 'started_at' => now(), 'finished_at' => null, 'error' => null, 'retries' => $row->started_at ? $row->retries + 1 : $row->retries])->save();
        $run->forceFill(['step' => $name])->save();
        $run->mergeStats(['step_started_at' => now()->toIso8601String(), 'heartbeat_at' => now()->toIso8601String()]);
        $idx = (int) array_search($name, HsPipelineRun::STEPS, true);
        $this->emit->emit($s, 'pipeline', ['run_id' => $run->id, 'version' => $run->version, 'status' => 'running', 'step' => $name, 'step_status' => 'running', 'progress' => $idx / count(HsPipelineRun::STEPS), 'message' => HsPipelineRun::STEP_LABELS[$name]]);
    }

    /** 库里这条 run 还是 running 吗？不是就抛 PipelineAborted（只读一列，不 refresh 整个模型，免得冲掉内存里没存的改动） */
    private function assertStillRunning(HsPipelineRun $run): void
    {
        $status = (string) HsPipelineRun::query()->whereKey($run->id)->value('status');
        if ($status !== 'running') {
            throw new PipelineAborted("运行状态已变为 {$status}");
        }
    }

    private function needsPublishConfirm(HsPipelineRun $run): bool
    {
        return (bool) config('hardsys.pipeline.publish_confirm', true) && ! (bool) (($run->stats ?? [])['publish_confirmed'] ?? false);
    }

    /** 停在「待确认发布」：不部署、不切版本，等管理员在工作台确认（POST pipeline/{runId}/publish） */
    private function pauseForPublish(HsPmSession $s, HsPipelineRun $run, string $reason): void
    {
        $stats = array_merge((array) HsPipelineRun::query()->whereKey($run->id)->value('stats'), ['publish_confirmed' => false, 'message' => $reason]);
        $changed = HsPipelineRun::query()->whereKey($run->id)->where('status', 'running')
            ->update(['status' => HsPipelineRun::AWAITING_PUBLISH, 'step' => 'deploy', 'from_step' => 'deploy', 'error' => null, 'stats' => json_encode($stats, JSON_UNESCAPED_UNICODE)]);
        $run->refresh();
        if ($changed === 0) {
            return;
        }
        $this->emit->emit($s, 'pipeline', ['run_id' => $run->id, 'version' => $run->version, 'status' => HsPipelineRun::AWAITING_PUBLISH, 'step' => 'deploy', 'message' => $reason]);
        $this->emit->message($s, 'assistant', 'text', "v{$run->version}：{$reason}。请在右侧「输出」里查看代码改动与自检报告，确认无误后点「确认发布」，系统才会部署到沙箱并对成员生效。", ['run_id' => $run->id, 'step' => 'deploy', 'awaiting_publish' => true]);
    }

    private function heartbeat(HsPmSession $s, HsPipelineRun $run, string $message): void
    {
        // 心跳处也看状态：单步可能跑几十分钟（按实体 / 按页生成），取消要在步内就生效
        $this->assertStillRunning($run);
        $run->mergeStats(['heartbeat_at' => now()->toIso8601String(), 'message' => $message]);
        $this->emit->emit($s, 'pipeline', ['run_id' => $run->id, 'version' => $run->version, 'status' => 'running', 'step' => $run->step, 'step_status' => 'running', 'message' => $message]);
    }

    private function sessionTokens(HsPmSession $s): int
    {
        $s->refresh();
        $st = $s->statsArray();

        return (int) $st['prompt_tokens'] + (int) $st['completion_tokens'];
    }

    /** 原型里每页涉及的文件（相对原型 web 根） @param array<string, mixed> $protoSpec  @return array<string, list<string>> */
    private function protoPageFiles(HsPrototype $proto, array $protoSpec): array
    {
        $all = array_map(fn (array $f): string => (string) $f['path'], array_filter((array) ($proto->files ?? []), 'is_array'));
        $out = [];
        foreach ((array) $protoSpec['pages'] as $p) {
            $dir = dirname($p['file']);
            $own = array_values(array_filter($all, fn (string $f): bool => $f === $p['file'] || str_starts_with($f, 'src/pages/'.strtolower($p['key']).'/') || ($dir !== 'src/pages' && str_starts_with($f, $dir.'/'))));
            $out[$p['key']] = array_values(array_unique(array_merge([$p['file']], $own)));
        }

        return $out;
    }

    /** @param array<string, mixed> $spec  @return array<string, mixed>|null */
    private function pageByKey(array $spec, string $key): ?array
    {
        foreach ((array) $spec['pages'] as $p) {
            if ($p['key'] === $key) {
                return $p;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $spec  @param array<string, mixed> $ctx */
    private function changelog(HsPipelineRun $run, array $spec, array $ctx, int $files): string
    {
        $lines = ["# v{$run->version}（".now()->format('Y-m-d H:i').'）', ''];
        $lines[] = '## 实体';
        foreach ((array) $spec['entities'] as $e) {
            $lines[] = "- {$e['name']}（表 `{$e['table']}`，".count($e['fields']).' 个字段'.($e['state_machine'] ? '，状态机 '.count($e['state_machine']['transitions']).' 个流转' : '').($e['doc_no'] ? "，单据号 {$e['doc_no']['prefix']}" : '').'）';
        }
        $lines[] = '';
        $lines[] = '## 接口';
        foreach (CodeSpec::endpoints($spec) as $ep) {
            $lines[] = "- `{$ep['method']} /api{$ep['path']}` {$ep['label']}".($ep['permission'] ? "（`{$ep['permission']}`）" : '');
        }
        $lines[] = '';
        $lines[] = '## 页面 / 菜单';
        foreach ((array) $spec['menus'] as $m) {
            $lines[] = "- {$m['title']}（{$m['path']}".(! empty($m['permission']) ? "，`{$m['permission']}`" : '').'）';
        }
        $lines[] = '';
        $lines[] = '## 权限点';
        foreach ((array) $spec['permissions'] as $p) {
            $lines[] = "- `{$p['key']}` {$p['label']}：默认 ".implode('/', $p['default']['levels']);
        }
        $lines[] = '';
        $lines[] = '## 自检';
        foreach ((array) ($ctx['report']['selfcheck'] ?? []) as $c) {
            $lines[] = '- '.($c['ok'] ? '✓' : '✗')." {$c['label']}：{$c['detail']}";
        }
        if (isset($ctx['report']['smoke'])) {
            $lines[] = '- '.($ctx['report']['smoke']['ok'] ? '✓' : '✗').' 沙箱冒烟：'.$ctx['report']['smoke']['detail'];
        }
        $stats = (array) ($run->stats ?? []);
        $lines[] = '';
        $lines[] = sprintf('回修 %d 轮（冒烟 %d 轮）；%d 个文件；commit %s', (int) ($stats['repairs'] ?? 0), (int) ($stats['smoke_repairs'] ?? 0), $files, substr((string) $ctx['commit'], 0, 12));

        return implode("\n", $lines)."\n";
    }
}
