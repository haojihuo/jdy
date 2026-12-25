<?php

namespace App\Domain\CubeBuild;

use App\Domain\CubeBuild\Contracts\CubePlanner;
use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\Models\CubeBinding;
use App\Domain\CubeBuild\Models\CubeObject;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Domain\CubeBuild\Models\CubeStep;
use App\Domain\CubeBuild\Models\CubeSystem;
use App\Domain\CubeBuild\Models\CubeTicket;
use App\Domain\Generation\Pipeline\PipelineProgress;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 一次搭建怎么往下走（契约 37 · 6.3～6.6）：领批、收回执、重排、暂停、停止、撤回。
 * 规矩：要发网络请求的先在事务外面做完；改状态的都在 LeaseService::within 里，系统行锁着，一个接一个。
 */
class RunService
{
    /** 手上至少留几批没做的，少了就问规划方要 */
    private const AHEAD = 2;

    private const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly LeaseService $leases,
        private readonly BatchStore $store,
        private readonly SystemReader $reader,
        private readonly Reality $reality,
    ) {}

    public static function planner(): CubePlanner
    {
        if (! app()->bound(CubePlanner::class)) {
            throw new CubeError('CUBE_PLANNER_MISSING', 'AI 搭建还没有准备好，请稍后再试。', 503);
        }

        return app(CubePlanner::class);
    }

    public function find(int $companyId, int $runId): CubeRun
    {
        return CubeRun::query()->where('company_id', $companyId)->find($runId) ?? throw CubeError::notFound('这次搭建');
    }

    public function batch(CubeRun $run, string $uid): CubeBatch
    {
        $seq = preg_match('/^r'.$run->id.'b(\d{1,6})$/', $uid, $m) === 1 ? (int) $m[1] : 0;

        return CubeBatch::query()->where('run_id', $run->id)->where('seq', $seq)->first() ?? throw CubeError::step('找不到这一项，请刷新后再试。');
    }

    public function step(CubeRun $run, string $uid): CubeStep
    {
        return CubeStep::query()->where('run_id', $run->id)->where('uid', $uid)->first() ?? throw CubeError::step('找不到这一步，请刷新后再试。');
    }

    /** 系统现状，另外标出哪些是 AI 建的、保存过没有（规划方据此决定跳过、接着搭还是引用） @return array<string, mixed> */
    public function snapshot(int $companyId, int $userId, int $app, int $sessionId, bool $versions = true): array
    {
        $snap = $this->reader->catalog($companyId, $userId, $app, $versions);
        $objects = CubeObject::query()->where('session_id', $sessionId)->whereNotNull('real_id')->where('removed', false)->get()->keyBy('real_id');
        foreach (['groups', 'forms'] as $list) {
            foreach ($snap[$list] as $i => $c) {
                if (($o = $objects->get($c['column_id'])) !== null) {
                    $snap[$list][$i] += ['key' => $o->obj_key, 'origin' => $o->origin, 'saved' => $o->kind === 'group' || $o->version_id !== null];
                }
            }
        }

        return $snap;
    }

    /** @param array<string, mixed> $lease  @param array<string, mixed> $checklist */
    public function start(int $companyId, int $userId, int $app, AiGenSession $session, string $clientId, string $speed, array $lease, array $checklist): CubeRun
    {
        return $this->leases->within($companyId, $userId, $app, $lease, function () use ($companyId, $userId, $app, $session, $clientId, $speed, $checklist): CubeRun {
            $base = CubeRun::query()->where('company_id', $companyId)->where('system_app_id', $app);
            if (($same = (clone $base)->where('client_id', $clientId)->first()) !== null) {
                return $same;
            }
            if (($active = (clone $base)->whereIn('status', CubeRun::ACTIVE)->first()) !== null) {
                throw new CubeError('CUBE_RUN_ACTIVE', '上一次搭建还没结束，请先接着搭，或者停掉它再开始新的。', 409, ['run_id' => $active->id]);
            }
            $run = CubeRun::query()->create([
                'company_id' => $companyId, 'system_app_id' => $app, 'session_id' => $session->id, 'user_id' => $userId, 'client_id' => $clientId,
                'status' => 'planning', 'plan_version' => 1, 'plan_complete' => false, 'free_replans' => 0, 'speed' => $speed, 'checklist_json' => $checklist, 'started_at' => now(),
            ]);
            CubeEvents::status($run);

            return $run;
        });
    }

    public function abortStart(CubeRun $run, string $why): void
    {
        $run->update(['status' => 'stopped', 'pause_text' => mb_substr($why, 0, 300), 'finished_at' => now()]);
        CubeEvents::status($run);
    }

    /**
     * 领下一批。手上有没做完的就还给它同一批；刚刷新或换了页面，先把「不知道成没成」的落库步骤查清楚，再把没保存的画布步骤重排。
     *
     * @param  array<string, mixed>  $lease
     * @return array{batch: array<string, mixed>|null, wait: array<string, mixed>|null}
     */
    public function claim(CubeRun $run, int $userId, array $lease, bool $fresh): array
    {
        $this->leases->within($run->company_id, $userId, $run->system_app_id, $lease, static fn () => null); // 停着也先看执行权：换走了要说换走了
        for ($round = 0; $round < 6; $round++) {
            $run->refresh();
            if (! in_array($run->status, ['planning', 'running'], true)) {
                return $this->wait($run, $run->status === 'paused' ? 'paused' : 'done');
            }
            $current = CubeBatch::query()->where('run_id', $run->id)->where('status', 'claimed')->first();
            $recovering = $current !== null && ($fresh || $current->claimed_epoch !== (int) ($lease['epoch'] ?? 0));
            if ($recovering) {
                foreach ($this->store->steps($current) as $s) {
                    if ($s->writes && $s->status === 'issued' && CubeTicket::query()->where('step_id', $s->id)->whereNotNull('used_json')->exists()) {
                        $this->verify($run, $s, $userId, $lease);
                    }
                }
            }
            $snapshot = $current === null ? $this->snapshot($run->company_id, $userId, $run->system_app_id, $run->session_id, ! $run->plan_complete) : null;

            $picked = $this->leases->within($run->company_id, $userId, $run->system_app_id, $lease, function (CubeSystem $sys) use ($run, $recovering, $snapshot): CubeBatch|array|null {
                $run = CubeRun::query()->lockForUpdate()->find($run->id);
                if (! in_array($run->status, ['planning', 'running'], true)) {
                    return $this->wait($run, $run->status === 'paused' ? 'paused' : 'done');
                }
                $current = CubeBatch::query()->where('run_id', $run->id)->where('status', 'claimed')->first();
                if ($current !== null) {
                    if ($recovering) {
                        $this->rewind($run, $current);
                        $current->update(['claimed_epoch' => $sys->lease_epoch]);
                    }

                    return $current;
                }
                if ($snapshot === null) {
                    return null; // 刚刚核对完发现这一批其实做完了：再转一圈，领下一批
                }
                $this->reconcile($run, $snapshot);
                // 手上的几批可能上次就搭好了，或者依赖的没做成：接着要，别让页面干等一轮
                for ($i = 0; $i < 10; $i++) {
                    $had = CubeBatch::query()->where('run_id', $run->id)->count();
                    $full = CubeBatch::query()->where('run_id', $run->id)->where('status', 'pending')->count() >= self::AHEAD;
                    $waitText = $this->plan($run, $snapshot);
                    $next = $this->pick($run, $sys->lease_epoch);
                    if ($next !== null || $run->plan_complete || (! $full && CubeBatch::query()->where('run_id', $run->id)->count() === $had)) {
                        return $next ?? $this->finishOrWait($run, $waitText);
                    }
                }

                return $this->wait($run, 'drawing');
            });
            if ($picked === null) {
                $fresh = false;

                continue;
            }
            if (is_array($picked)) {
                return $picked;
            }
            if (! $recovering && $current === null && ! $this->fillBase($run, $picked, $userId, $lease)) {
                continue;
            }
            $view = $this->store->present($run, $picked->refresh(), $recovering);
            if ($view === null) {
                $this->leases->within($run->company_id, $userId, $run->system_app_id, $lease, fn () => $this->park($run, $picked, '要引用的表单或字段还没有做好，先放着没做'));

                continue;
            }

            return ['batch' => $view, 'wait' => null];
        }

        return $this->wait($run, 'drawing');
    }

    /** @return array{batch: null, wait: array<string, mixed>} */
    private function wait(CubeRun $run, string $reason, string $say = ''): array
    {
        $say = $say !== '' ? $say : match ($reason) {
            'paused' => $run->pause_text ?: '已暂停，点「接着搭」继续',
            'done' => $run->status === 'stopped' ? '已经停止' : '已经搭完',
            default => '正在画下一张表单的图纸',
        };

        return ['batch' => null, 'wait' => ['reason' => $reason, 'retry_ms' => $reason === 'drawing' ? 2500 : 0, 'say' => $say]];
    }

    /** 把人在搭建以外做的改动认下来：删掉的不再补，改了名的用新名字 @param array<string, mixed> $snapshot  @return list<string> */
    private function reconcile(CubeRun $run, array $snapshot): array
    {
        $real = collect([...$snapshot['groups'], ...$snapshot['forms']])->keyBy('column_id');
        $changes = [];
        $working = CubeBatch::query()->where('run_id', $run->id)->where('status', 'claimed')->get()->map(static fn ($b) => $b->target_json['key'] ?? '')->all();
        foreach (CubeObject::query()->where('session_id', $run->session_id)->whereIn('kind', ['group', 'form'])->whereNotNull('real_id')->where('removed', false)->get() as $o) {
            $now = $real->get($o->real_id);
            if ($now === null) {
                $o->update(['removed' => true]);
                $changes[] = '「'.$o->name.'」被删掉了，AI 不会再建回来';
                foreach (CubeBatch::query()->where('run_id', $run->id)->whereIn('status', ['pending', 'claimed', 'parked'])->get() as $b) {
                    if (($b->target_json['key'] ?? '') === $o->obj_key && ($b->target_json['kind'] ?? '') === $o->kind) {
                        $b->update(['status' => 'void', 'error' => '已经被人删掉，不再搭']);
                        CubeStep::query()->where('batch_id', $b->id)->whereNotIn('status', CubeStep::SETTLED)->update(['status' => 'void']);
                    }
                }

                continue;
            }
            // 停止时最后一次保存已经发出去了，或者停着的时候人自己存了：都算「已经保存过」，以后按补存处理，不从头再搭一遍
            if ($o->kind === 'form' && $o->version_id === null && ($now['definition_id'] ?? null) !== null && ! in_array($o->obj_key, $working, true)) {
                $o->update(['version_id' => $now['definition_id']]);
            }
            if ($o->version_id !== null && $now['name'] !== $o->name) {
                $changes[] = '「'.$o->name.'」改名成了「'.$now['name'].'」，照您的来';
                $o->update(['name' => mb_substr($now['name'], 0, 120)]);
            }
        }
        if ($changes !== []) {
            CubeEvents::emit($run, 'human.change', ['changes' => $changes]);
        }

        return $changes;
    }

    /** 手上的批不够就问规划方要 @param array<string, mixed> $snapshot */
    private function plan(CubeRun $run, array $snapshot): string
    {
        $pending = CubeBatch::query()->where('run_id', $run->id)->where('status', 'pending')->count();
        if ($run->plan_complete || $pending >= self::AHEAD) {
            return '';
        }
        $existing = CubeBatch::query()->where('run_id', $run->id)->orderBy('seq')->get()->all();
        $chunk = self::planner()->nextBatches($run, $snapshot, $existing);
        foreach ($chunk->batches as $plan) {
            $this->store->adopt($run, $plan['adopt'] ?? null, $snapshot);
            $this->store->append($run, $plan);
        }
        $forms = CubeBatch::query()->where('run_id', $run->id)->where('kind', 'form')->distinct()->count('ref');
        if ($forms > (int) config('cube_build.max_forms', 40) * 3) {
            throw new CubeError('CUBE_TOO_MANY_FORMS', '这次要搭的表单太多了，建议用 AI 工作台来做。');
        }
        $run->update(['plan_complete' => $chunk->complete, 'status' => 'running']);
        if ($chunk->complete && ($run->checklist_json['max_forms'] ?? null) !== null) {
            // 点数不够、只搭前几张：张数够了，没画的图纸就不再画，不多花点数
            $session = AiGenSession::query()->find($run->session_id);
            if ($session !== null && PipelineProgress::isAlive($session)) {
                PipelineProgress::requestStop($session);
            }
        }

        return $chunk->waitText;
    }

    /** 按顺序挑下一批；依赖没做成的标成「依赖的没做成」，不硬做 */
    private function pick(CubeRun $run, int $epoch): ?CubeBatch
    {
        $all = CubeBatch::query()->where('run_id', $run->id)->orderBy('seq')->get();
        $byRef = $all->keyBy('ref');
        foreach ($all as $b) {
            if ($b->status !== 'pending') {
                continue;
            }
            $ready = true;
            foreach ($b->depends_json ?? [] as $ref) {
                $status = $byRef->get($ref)?->status ?? 'missing';
                // 计划已经给完了还找不到依赖：永远等不到，放着，不让整次搭建卡在「正在画图纸」
                if (in_array($status, ['parked', 'blocked', 'retracted', 'void'], true) || ($status === 'missing' && $run->plan_complete)) {
                    $b->update(['status' => 'blocked', 'error' => '它要用到的「'.($byRef->get($ref)?->title ?? '前一项').'」没有做成，先放着']);
                    CubeEvents::emit($run, 'batch.parked', ['batch_id' => $b->uid(), 'title' => $b->title, 'message' => $b->error]);
                }
                $ready = $ready && $status === 'done';
            }
            if ($ready) {
                $b->update(['status' => 'claimed', 'claimed_epoch' => $epoch]);
                CubeStep::query()->where('batch_id', $b->id)->where('status', 'pending')->update(['status' => 'issued']);

                return $b;
            }
        }

        return null;
    }

    private function finishOrWait(CubeRun $run, string $waitText): array
    {
        $open = CubeBatch::query()->where('run_id', $run->id)->whereIn('status', ['pending', 'claimed'])->exists();
        if (! $run->plan_complete || $open) {
            return $this->wait($run, 'drawing', $waitText);
        }
        $run->update(['status' => 'done', 'finished_at' => now()]);
        CubeEvents::status($run);

        return $this->wait($run, 'done');
    }

    /**
     * 动手前记下「我是照着哪一版改的」，顺便把已有字段的真实编号补上。false = 这一批现在做不了，已经放着。
     *
     * @param  array<string, mixed>  $lease
     */
    private function fillBase(CubeRun $run, CubeBatch $batch, int $userId, array $lease): bool
    {
        $column = $this->store->columnId($run, $batch);
        if ($batch->kind === 'structure' || $column === null) {
            return true;
        }
        $problem = null;
        $values = [];
        if ($batch->kind === 'form') {
            $def = $this->reader->definition($run->company_id, $userId, $run->system_app_id, $column);
            $live = array_column($def['fields'], null, 'id');
            $fields = $batch->fields_json ?? [];
            foreach ($this->store->target($run, $batch)?->fields_json ?? [] as $k => $f) {
                // 人删掉的字段不再提；人改过的标题以人的为准
                if (($f['id'] ?? null) !== null && isset($live[$f['id']])) {
                    $fields[$k] = ['label' => $live[$f['id']]['label']] + $f + ($fields[$k] ?? []);
                } elseif (($f['id'] ?? null) !== null) {
                    unset($fields[$k]);
                }
            }
            $values = ['base_json' => ['definition_id' => $def['id']], 'fields_json' => $fields];
        } else {
            $flow = $this->reader->flow($run->company_id, $userId, $run->system_app_id, $column);
            if ($flow['id'] !== null && $flow['status'] !== 'draft') {
                $problem = '这张表单的审批流已经启用过，AI 不能改。要改的话，请您在审批设计里点「新增版本」自己改';
            }
            $values = ['base_json' => ['flow_id' => $flow['id'], 'flow_updated_at' => $flow['mark']]];
        }

        return $this->leases->within($run->company_id, $userId, $run->system_app_id, $lease, function () use ($run, $batch, $problem, $values): bool {
            $batch->refresh();
            if ($batch->status !== 'claimed') {
                return false;
            }
            if ($problem !== null) {
                $this->park($run, $batch, $problem);

                return false;
            }
            $batch->update($values);

            return true;
        });
    }

    /** 画布内容没了：没保存进系统的步骤重做；已经落库的不重做；前面补一步「打开这张表单」 */
    private function rewind(CubeRun $run, CubeBatch $batch): void
    {
        $steps = $this->store->steps($batch);
        // 已经存进系统了：存之前的画布步骤都在里面，不重画（审批流存完还有一步核对）
        foreach ($steps as $i => $s) {
            if (in_array($s->action, ['form.save', 'approval.save_draft'], true) && $s->status === 'done') {
                foreach (array_slice($steps, $i + 1) as $after) {
                    if (in_array($after->status, ['done', 'skipped', 'failed', 'pending'], true)) {
                        $after->update(['status' => 'issued', 'attempts' => 0, 'receipt_json' => null]);
                    }
                }

                return;
            }
        }
        $redo = false;
        $created = false;
        foreach ($steps as $s) {
            if ($s->action === 'tree.newForm' && $s->settled()) {
                $created = true;
            }
            if ($s->action === 'tree.openForm' && str_contains($s->uid, 'o')) {
                $s->update(['status' => 'void']); // 上次恢复时补的

                continue;
            }
            if (! $s->writes && in_array($s->status, ['done', 'skipped', 'failed', 'issued', 'pending'], true)) {
                $s->update(['status' => 'issued', 'attempts' => 0, 'receipt_json' => null]);
                $redo = true;
            } elseif ($s->writes && in_array($s->status, ['failed', 'pending'], true)) {
                $s->update(['status' => 'issued', 'attempts' => 0]);
            }
        }
        if ($batch->kind === 'form') {
            $fields = $batch->fields_json ?? [];
            foreach ($steps as $s) {
                // 没保存过的字段编号作废，重做时会有新的
                if ($s->action === 'field.add' && isset($fields[$s->params_json['field']]) && $redo) {
                    $fields[$s->params_json['field']]['id'] = null;
                    unset($fields[$s->params_json['field']]['mine']);
                }
            }
            $batch->update(['fields_json' => $fields]);
        } elseif ($batch->kind === 'approval') {
            $batch->update(['refs_json' => [], 'written_json' => []]);
        }
        $opens = array_filter($steps, static fn (CubeStep $s) => $s->action === 'tree.openForm' && $s->status === 'issued') !== [];
        if ($batch->kind === 'form' && $created && ! $opens && ($column = $this->store->columnId($run, $batch)) !== null) {
            $n = CubeStep::query()->where('batch_id', $batch->id)->where('uid', 'like', $batch->uid().'o%')->count() + 1;
            CubeStep::query()->create([
                'company_id' => $run->company_id, 'run_id' => $run->id, 'batch_id' => $batch->id, 'uid' => $batch->uid().'o'.$n, 'seq' => 0, 'plan_version' => $batch->plan_version,
                'action' => 'tree.openForm', 'params_json' => ['column_id' => $column], 'writes' => false, 'risk' => 'normal', 'say' => '打开刚才没搭完的「'.mb_substr((string) $batch->target_json['name'], 0, 60).'」', 'status' => 'issued',
            ]);
        }
    }

    /**
     * 收回执。落库步骤以网关回报为准：没有回报就不算成。
     *
     * @param  list<array<string, mixed>>  $receipts  @param array<string, mixed> $lease
     * @return array{results: list<array{id: string, result: string}>, next: array<string, mixed>}
     */
    public function receipts(CubeRun $run, int $userId, array $lease, array $receipts): array
    {
        return $this->leases->within($run->company_id, $userId, $run->system_app_id, $lease, function () use ($run, $userId, $receipts): array {
            $run = CubeRun::query()->lockForUpdate()->find($run->id);
            $results = [];
            $next = ['action' => 'continue'];
            foreach ($receipts as $r) {
                $step = CubeStep::query()->where('run_id', $run->id)->where('uid', $r['id'])->first();
                if ($step === null) {
                    $results[] = ['id' => $r['id'], 'result' => 'unknown'];

                    continue;
                }
                [$result, $directive] = $this->receipt($run, $step, $r, $userId);
                $results[] = ['id' => $r['id'], 'result' => $result];
                $next = $directive ?? $next;
            }
            if (! in_array($run->status, ['planning', 'running'], true) && $next['action'] !== 'stop') {
                $next = ['action' => 'stop', 'code' => 'CUBE_RUN_STATE', 'message' => $run->status === 'paused' ? '已暂停' : '这次搭建已经结束'];
            }

            return ['results' => $results, 'next' => $next];
        });
    }

    /** @param array<string, mixed> $r  @return array{0: string, 1: array<string, mixed>|null} */
    private function receipt(CubeRun $run, CubeStep $step, array $r, int $userId): array
    {
        $batch = CubeBatch::query()->find($step->batch_id);
        $keep = ['status' => $r['status'], 'ms' => $r['ms'] ?? null, 'observed' => $r['observed'] ?? null, 'error' => $r['error'] ?? null];
        if ($step->status === 'void' || $batch->status !== 'claimed' || ! $run->active()) {
            // 迟到的：只记下来，不改结果
            if ($step->receipt_json === null) {
                $step->update(['receipt_json' => $keep + ['late' => true]]);
            }

            return [$step->settled() && $step->status !== 'void' ? 'duplicate' : 'late', null];
        }
        if ($step->settled()) {
            if ($r['status'] === 'undone' && $step->status === 'done' && ! $step->writes) {
                $step->update(['status' => 'undone', 'receipt_json' => $keep]);
                $this->forgetField($batch, $step);

                return ['accepted', null];
            }

            return ['duplicate', null];
        }
        if ($step->status !== 'issued') {
            return ['unknown', null];
        }
        if ($r['status'] === 'failed') {
            return ['accepted', $this->failed($run, $batch, $step, $keep)];
        }
        if ($step->writes && ! $step->landed()) {
            $step->update(['receipt_json' => $keep]);

            return ['unverified', ['action' => 'verify', 'step_id' => $step->uid]];
        }
        if ($r['status'] === 'done' && $step->action === 'field.add' && ! is_string($r['refs'][$step->params_json['field']] ?? null)) {
            return ['unverified', ['action' => 'retry', 'step_id' => $step->uid, 'wait_ms' => 1000]];
        }
        $this->settle($run, $batch, $step, $r['status'], $userId, $keep, $r['refs'] ?? [], $r['written'] ?? []);

        return ['accepted', null];
    }

    /** @param array<string, string> $refs  @param array<string, string> $written  @param array<string, mixed> $receipt */
    private function settle(CubeRun $run, CubeBatch $batch, CubeStep $step, string $status, int $userId, array $receipt, array $refs = [], array $written = []): void
    {
        $step->update(['status' => $status, 'receipt_json' => $receipt, 'actor_user_id' => $userId, 'done_at' => now()]);
        if ($batch->kind === 'form' && $step->action === 'field.add' && $status !== 'undone') {
            $key = $step->params_json['field'];
            $fields = $batch->fields_json ?? [];
            if (isset($refs[$key])) {
                $fields[$key] = ['id' => $refs[$key], 'mine' => $status === 'done'] + ($fields[$key] ?? ['label' => '', 'type' => $step->params_json['type'], 'parent' => $step->params_json['into'] ?? null]);
            }
            $batch->fields_json = $fields;
        } elseif ($batch->kind === 'form' && $status === 'done' && $step->action === 'field.remove') {
            $this->forgetField($batch, $step);
        } elseif ($batch->kind === 'approval') {
            $batch->refs_json = $refs + ($batch->refs_json ?? []);
            $batch->written_json = $written + ($batch->written_json ?? []);
        }
        $batch->save();
        if ($step->writes) {
            $this->landed($run, $batch, $step);
        }
        $this->closeIfDone($run, $batch);
    }

    private function forgetField(CubeBatch $batch, CubeStep $step): void
    {
        if (in_array($step->action, ['field.add', 'field.remove'], true)) {
            $fields = $batch->fields_json ?? [];
            unset($fields[$step->params_json['field']]);
            $batch->update(['fields_json' => $fields]);
        }
    }

    /** 落库步骤成了：记下真实编号、版本、内容指纹 */
    public function landed(CubeRun $run, CubeBatch $batch, CubeStep $step): void
    {
        $ev = $step->evidence_json ?? [];
        $o = $this->store->target($run, $batch) ?? $this->store->object($run, $batch->target_json['kind'], $batch->target_json['key'], ['name' => $batch->target_json['name']]);
        switch ($step->action) {
            case 'tree.addGroup':
            case 'tree.newForm':
                $o->update(['real_id' => $ev['column_id'] ?? $o->real_id, 'removed' => false] + (($ev['adopted'] ?? false) ? ['origin' => 'human'] : []));
                break;
            case 'form.rename':
                $o->update(['name' => $step->params_json['name']]);
                break;
            case 'form.save':
                $o->update(['version_id' => $ev['definition_id'] ?? null, 'fields_json' => $batch->fields_json, 'fingerprint' => hash('sha256', (string) json_encode($batch->fields_json))]);
                $batch->update(['base_json' => ['definition_id' => $ev['definition_id'] ?? null]]);
                break;
            case 'approval.save_draft':
                $o->update(['real_id' => $ev['flow_id'] ?? null, 'version_id' => $ev['flow_id'] ?? null, 'version_mark' => $ev['flow_updated_at'] ?? null, 'fields_json' => $batch->refs_json, 'fingerprint' => hash('sha256', (string) json_encode($batch->refs_json))]);
                $batch->update(['base_json' => ['flow_id' => $ev['flow_id'] ?? null, 'flow_updated_at' => $ev['flow_updated_at'] ?? null]]);
        }
    }

    private function closeIfDone(CubeRun $run, CubeBatch $batch): void
    {
        if (CubeStep::query()->where('batch_id', $batch->id)->whereNotIn('status', CubeStep::SETTLED)->exists()) {
            return;
        }
        $batch->update(['status' => 'done', 'error' => null]);
        CubeEvents::emit($run, 'batch.done', ['batch_id' => $batch->uid(), 'title' => $batch->title, 'kind' => $batch->kind]);
    }

    /** @param array<string, mixed> $receipt  @return array<string, mixed> 告诉引擎下一步怎么办 */
    private function failed(CubeRun $run, CubeBatch $batch, CubeStep $step, array $receipt): array
    {
        $code = (string) ($receipt['error']['code'] ?? 'INVALID');
        $step->update(['attempts' => $step->attempts + 1, 'receipt_json' => $receipt]);
        // 请求发出去了但不知道结果：一律先查，不重试
        if ($step->writes && in_array($code, ['TIMEOUT', 'NETWORK'], true)) {
            return ['action' => 'verify', 'step_id' => $step->uid];
        }
        if ($code === 'FORBIDDEN') {
            $step->update(['status' => 'failed']);
            $this->pauseRow($run, 'failed', '您的搭建权限可能被收回了，请联系企业超级管理员');

            return ['action' => 'stop', 'code' => 'CUBE_FORBIDDEN', 'message' => $run->pause_text];
        }
        if ($code === 'SKIPPED_BY_USER') {
            $step->update(['status' => 'failed']);
            $this->park($run, $batch, '您让我先放着这一张');

            return ['action' => 'next_batch', 'message' => $batch->error];
        }
        if ($code === 'CONFLICT') {
            return ['action' => 'replan', 'reason' => 'conflict', 'batch_id' => $batch->uid()];
        }
        if (in_array($code, ['TARGET_NOT_FOUND', 'BLOCKED', 'TIMEOUT', 'NETWORK'], true) && $step->attempts < self::MAX_ATTEMPTS) {
            return ['action' => 'retry', 'step_id' => $step->uid, 'wait_ms' => $step->attempts === 1 ? 1000 : 3000];
        }
        $step->update(['status' => 'failed']);
        $batch->update(['failures' => $batch->failures + 1]);
        if ($code !== 'UNSUPPORTED' && $batch->failures < 2) {
            return ['action' => 'replan', 'reason' => 'failed', 'batch_id' => $batch->uid()];
        }
        $this->park($run, $batch, '试了几次都没做成，先放进待处理');

        return ['action' => 'next_batch', 'message' => $batch->error];
    }

    private function park(CubeRun $run, CubeBatch $batch, string $why): void
    {
        $batch->update(['status' => 'parked', 'error' => mb_substr($why, 0, 300)]);
        CubeEvents::emit($run, 'batch.parked', ['batch_id' => $batch->uid(), 'title' => $batch->title, 'message' => $batch->error]);
    }

    /**
     * 查一步到底成没成，成了就记上。
     *
     * @param  array<string, mixed>  $lease
     * @return array<string, mixed>
     */
    public function verify(CubeRun $run, CubeStep $step, int $userId, array $lease): array
    {
        $batch = CubeBatch::query()->find($step->batch_id);
        $found = $step->settled() && $step->status !== 'void' ? ['state' => 'done', 'ids' => $step->evidence_json ?? []] : $this->reality->inspect($run, $batch, $step, $userId);

        return $this->leases->within($run->company_id, $userId, $run->system_app_id, $lease, function () use ($run, $step, $found, $userId): array {
            $step = CubeStep::query()->find($step->id);
            $batch = CubeBatch::query()->find($step->batch_id);
            if ($found['state'] === 'done' && $step->writes && in_array($step->status, ['issued', 'failed'], true) && $batch->status === 'claimed') {
                $step->evidence_json = ['landed' => true, 'verified' => true] + array_filter($found['ids'], static fn ($v) => $v !== null) + ($step->evidence_json ?? []);
                $step->save();
                $this->settle($run, $batch, $step, 'done', $userId, ['status' => 'done', 'verified' => true] + ($step->receipt_json ?? []));
            }

            // 真实编号在外层也放一份，引擎直接取
            $ids = array_intersect_key($found['ids'], array_flip(['column_id', 'definition_id', 'flow_id', 'flow_updated_at']));

            return array_filter(['state' => $found['state'], 'retry_ms' => $found['retry_ms'] ?? null, 'observed' => (object) $found['ids']] + $ids, static fn ($v) => $v !== null);
        });
    }

    /**
     * 重排：人插手了、撞上别人的修改、AI 自己做不成。
     *
     * @param  array<string, mixed>  $lease  @param array<string, mixed>|null $current
     * @return array<string, mixed>
     */
    public function replan(CubeRun $run, CubeBatch $batch, int $userId, array $lease, string $reason, ?array $current): array
    {
        $snapshot = $this->snapshot($run->company_id, $userId, $run->system_app_id, $run->session_id);
        $column = $this->store->columnId($run, $batch);
        $live = $column === null || $batch->kind === 'structure' ? null : ($batch->kind === 'form'
            ? $this->reader->definition($run->company_id, $userId, $run->system_app_id, $column)
            : $this->reader->flow($run->company_id, $userId, $run->system_app_id, $column));

        $out = $this->leases->within($run->company_id, $userId, $run->system_app_id, $lease, function (CubeSystem $sys) use ($run, $batch, $reason, $current, $snapshot, $live): array|CubeError {
            $run = CubeRun::query()->lockForUpdate()->find($run->id);
            $batch->refresh();
            if (! in_array($run->status, ['planning', 'running', 'paused'], true) || ! in_array($batch->status, ['claimed', 'parked'], true)) {
                throw CubeError::runState('这一项已经结束，不用重新安排了。');
            }
            $changes = $this->reconcile($run, $snapshot);
            $batch->refresh();
            if ($batch->status === 'void') {
                return $this->replanned($run, null, $changes, 'next_batch');
            }
            if ($reason === 'failed') {
                if ($run->free_replans >= (int) config('cube_build.free_replans', 3)) {
                    // 页面会自动重发：已经放进去的不再记一遍
                    $batch->status === 'parked' || $this->park($run, $batch, '已经重新安排过几次还是没做成，先放进待处理');

                    // 只能带出去再抛：在事务里抛，刚放进待处理的又被撤掉，这一批就一直占着「正在做」
                    return new CubeError('CUBE_REPLAN_LIMIT', 'AI 已经重新安排了几次还是没做成。这一张先放进待处理，您可以自己改，或者告诉 AI 怎么做。', 409, ['next' => ['action' => 'next_batch']]);
                }
                $run->update(['free_replans' => $run->free_replans + 1]);
            }
            $result = self::planner()->replan($run, $batch, $reason, $current, $snapshot);
            $changes = [...$changes, ...$result->changes];
            if ($result->question !== null) {
                // 人启用旧版、又新建了一个设计中的版本：以后照新版本写，不然会一直说「被别人改过」
                if ($batch->kind === 'approval' && $live !== null && $live['status'] === 'draft' && $live['id'] !== ($batch->base_json['flow_id'] ?? null)) {
                    $batch->update(['base_json' => ['flow_id' => $live['id'], 'flow_updated_at' => $live['mark']]]);
                }
                $this->pauseRow($run, 'failed', $result->question);

                return $this->replanned($run, null, $changes, 'stop') + ['question' => $result->question];
            }
            // 别人存过新版本：以后照最新这一版改，画布要重新打开
            $reload = $reason === 'conflict' || $batch->status === 'parked';
            if ($live !== null) {
                $batch->base_json = $batch->kind === 'form' ? ['definition_id' => $live['id']] : ['flow_id' => $live['id'], 'flow_updated_at' => $live['mark']];
            }
            $restart = in_array($result->batch['steps'][0]['action'] ?? null, ['tree.openForm', 'tree.newForm', 'approval.open'], true);
            if (($result->batch === null ? $reload : $restart) && ($unsaved = $this->unsavedHuman($batch, $current, $live)) !== []) {
                // 重新打开会丢掉人在画布上还没保存的内容：先请人保存，不替他做决定
                $question = '您在「'.$batch->title.'」里加的「'.implode('」「', $unsaved).'」还没有保存，AI 重新打开会丢掉。请先点保存，再让 AI 接着搭。';
                $this->pauseRow($run, 'failed', $question);

                return $this->replanned($run, null, $changes, 'stop') + ['question' => $question];
            }
            $batch->status = 'claimed';
            $batch->claimed_epoch = $sys->lease_epoch;
            $batch->error = null;
            $batch->save();
            if ($result->batch === null) {
                if ($reload) {
                    $this->rewind($run, $batch);
                }
                CubeStep::query()->where('batch_id', $batch->id)->where('status', 'failed')->update(['status' => 'issued', 'attempts' => 0]);

                return $this->replanned($run, $reason === 'takeover' ? null : $this->store->present($run, $batch, $reload), $changes, 'continue');
            }

            $fields = $this->mergeFields($batch, BatchStore::cleanFields($result->batch['fields'] ?? null), $restart ? null : $current, $live, $restart);
            $plan = ['kind' => $batch->kind, 'target' => $batch->target_json, 'fields' => $fields, 'steps' => $result->batch['steps'] ?? []];
            // 表单已经建出来了：规划方再写「新建」就换成「打开」，绝不建第二张
            $column = $this->store->columnId($run, $batch);
            if ($batch->kind === 'form' && $column !== null && ($plan['steps'][0]['action'] ?? null) === 'tree.newForm') {
                $plan['steps'][0] = ['action' => 'tree.openForm', 'params' => ['column_id' => $column], 'say' => '打开「'.mb_substr($batch->title, 0, 60).'」'];
            }
            // 审批流接着做时，已经放好的节点和分支照样认得
            $problems = $this->store->validate($run, $batch->kind === 'approval' ? ['steps' => [...$this->doneSteps($batch, $plan['steps']), ...$plan['steps']]] + $plan : $plan);
            if ($problems !== []) {
                Log::warning('ai.cube.replan_invalid', ['run_id' => $run->id, 'batch' => $batch->uid(), 'problems' => $problems]);
                $this->park($run, $batch, '重新安排的步骤不合规矩，先放着没做：'.implode('；', $problems));

                return $this->replanned($run, null, $changes, 'next_batch');
            }
            CubeStep::query()->where('batch_id', $batch->id)->whereNotIn('status', ['done', 'skipped', 'taken_over', 'undone', 'void'])->update(['status' => 'void']);
            if ($restart) {
                // 从头打开重做：画布上做过但没保存的不算数了，免得刷新后又重做一遍
                CubeStep::query()->where('batch_id', $batch->id)->where('writes', false)->update(['status' => 'void']);
            }
            CubeTicket::query()->where('run_id', $run->id)->where('expires_at', '>', now())->update(['expires_at' => now()]);
            $run->update(['plan_version' => $run->plan_version + 1]);
            $batch->update(['plan_version' => $run->plan_version, 'fields_json' => $fields]);
            if ($batch->kind === 'form' && ($o = $this->store->target($run, $batch)) !== null) {
                $saved = array_filter(array_column($o->fields_json ?? [], 'id'));
                $o->update(['fields_json' => array_map(static fn ($f) => ['id' => in_array($f['id'], $saved, true) ? $f['id'] : null] + $f, $fields)]);
            }
            $seq = (int) CubeStep::query()->where('batch_id', $batch->id)->max('seq') + 1;
            $this->store->addSteps($run, $batch, $plan['steps'], $seq);
            CubeStep::query()->where('batch_id', $batch->id)->where('status', 'pending')->update(['status' => 'issued']);
            CubeEvents::emit($run, 'plan.version', ['batch_id' => $batch->uid(), 'plan_version' => $run->plan_version, 'reason' => $reason, 'changes' => $changes]);

            return $this->replanned($run, $this->store->present($run, $batch, $reload), $changes, 'continue');
        });

        return $out instanceof CubeError ? throw $out : $out;
    }

    /** @param array<string, mixed>|null $view  @param list<string> $changes  @return array<string, mixed> */
    private function replanned(CubeRun $run, ?array $view, array $changes, string $next): array
    {
        return ['batch' => $view, 'changes' => $changes, 'next' => ['action' => $next], 'run' => $this->store->presentRun($run)];
    }

    /** 重来一遍的计划以 approval.open 开头，就不用带上以前做过的 @param list<array<string, mixed>> $steps  @return list<array<string, mixed>> */
    private function doneSteps(CubeBatch $batch, array $steps): array
    {
        if (($steps[0]['action'] ?? null) === 'approval.open') {
            return [];
        }

        return array_map(static fn (CubeStep $s) => ['action' => $s->action, 'params' => $s->params_json, 'say' => $s->say],
            array_values(array_filter($this->store->steps($batch), static fn (CubeStep $s) => in_array($s->status, ['done', 'skipped'], true))));
    }

    /**
     * 规划方给的字段表整体替换，但有两样不能丢：人加的字段、字段是不是 AI 自己加的（契约 37 · 6.13）。
     * 这张表只是「AI 认得哪些字段」，真正的表单内容不从这里写回去，看不懂的设置因此不会被冲掉。
     *
     * @param  array<string, array<string, mixed>>  $new  @param array<string, mixed>|null $current  @param array<string, mixed>|null $live
     * @return array<string, array<string, mixed>>
     */
    private function mergeFields(CubeBatch $batch, array $new, ?array $current, ?array $live, bool $restart): array
    {
        if ($batch->kind !== 'form') {
            return $batch->fields_json ?? [];
        }
        if ($restart) {
            // 重新打开以后画布上只剩保存过的字段
            $saved = array_column($live['fields'] ?? [], 'id');
            $new = array_map(static fn ($f) => ['id' => in_array($f['id'], $saved, true) ? $f['id'] : null] + $f, $new);
        }
        $mine = [];
        foreach ($batch->fields_json ?? [] as $k => $f) {
            if (($f['id'] ?? null) !== null) {
                $mine[$f['id']] = ($f['mine'] ?? false) === true;
                if (! in_array($f['id'], array_column($new, 'id'), true) && ! isset($new[$k]) && $current === null && ! $restart) {
                    $new[$k] = $f;
                }
            }
        }
        foreach ($new as $k => $f) {
            if ($f['id'] !== null && ($mine[$f['id']] ?? false)) {
                $new[$k]['mine'] = true;
            }
        }
        $n = 0;
        $canvas = $current['fields'] ?? $live['fields'] ?? [];
        $keyOf = array_flip(array_filter(array_map(static fn ($f) => $f['id'], $new)));
        foreach ($canvas as $f) {
            $id = $f['id'] ?? null;
            if (is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1 && ! isset($keyOf[$id])) {
                do {
                    $key = 'human_'.(++$n);
                } while (isset($new[$key]));
                $new[$key] = ['label' => mb_substr((string) ($f['label'] ?? ''), 0, 100), 'type' => (string) ($f['type'] ?? ''), 'parent' => $keyOf[$f['parent'] ?? ''] ?? null, 'id' => $id, 'human' => true];
                $keyOf[$id] = $key;
            }
        }

        return $new;
    }

    /** 画布上人加的、还没保存进系统的字段标题 @return list<string> */
    private function unsavedHuman(CubeBatch $batch, ?array $current, ?array $live): array
    {
        if ($batch->kind !== 'form' || ! is_array($current['fields'] ?? null)) {
            return [];
        }
        $known = array_column($live['fields'] ?? [], 'id');
        foreach ($batch->fields_json ?? [] as $f) {
            if ($f['mine'] ?? false) {
                $known[] = $f['id'];
            }
        }
        // 引擎加了但回执还没交的，按本批的标题认
        $planned = array_column($batch->fields_json ?? [], 'label');

        return array_values(array_map(static fn ($f) => mb_substr((string) ($f['label'] ?? '新字段'), 0, 30),
            array_filter($current['fields'], static fn ($f) => ! in_array($f['id'] ?? null, $known, true) && ! in_array($f['label'] ?? null, $planned, true))));
    }

    private function pauseRow(CubeRun $run, string $reason, string $text): void
    {
        $run->update(['status' => 'paused', 'pause_reason' => $reason, 'pause_text' => mb_substr($text, 0, 300)]);
        CubeEvents::status($run);
    }

    /** @param array<string, mixed> $lease */
    public function pause(CubeRun $run, int $userId, array $lease, string $reason, string $text): void
    {
        $this->leases->within($run->company_id, $userId, $run->system_app_id, $lease, function () use ($run, $reason, $text): void {
            $run->refresh();
            if (! $run->active()) {
                throw CubeError::runState('这次搭建已经结束了。');
            }
            $this->pauseRow($run, $reason, $text !== '' ? $text : '已暂停，点「接着搭」继续');
        });
    }

    /** @param array<string, mixed> $lease  @return list<string> 停着的时候人改了什么 */
    public function resume(CubeRun $run, int $userId, array $lease): array
    {
        $snapshot = $this->snapshot($run->company_id, $userId, $run->system_app_id, $run->session_id, false);

        return $this->leases->within($run->company_id, $userId, $run->system_app_id, $lease, function () use ($run, $snapshot): array {
            $run->refresh();
            if (! $run->active()) {
                throw CubeError::runState('这次搭建已经结束了，请重新开始。');
            }
            $changes = $this->reconcile($run, $snapshot);
            if ($run->status === 'paused') {
                $run->update(['status' => 'running', 'pause_reason' => null, 'pause_text' => null]);
                // 没做成的那一步（例如权限刚被收回又恢复）可以重做
                CubeStep::query()->whereIn('batch_id', CubeBatch::query()->where('run_id', $run->id)->where('status', 'claimed')->select('id'))->where('status', 'failed')->update(['status' => 'issued', 'attempts' => 0]);
                CubeEvents::status($run);
            }

            return $changes;
        });
    }

    /** 停止不看执行权：页面卡死了也要停得下来。做完的保留，没做的作废，已经发出去的凭证马上失效 */
    public function stop(CubeRun $run): void
    {
        DB::transaction(function () use ($run): void {
            $this->leases->lockRow($run->company_id, $run->system_app_id);
            $run->refresh();
            if (! $run->active()) {
                return;
            }
            $run->update(['status' => 'stopped', 'pause_reason' => null, 'pause_text' => null, 'finished_at' => now()]);
            CubeTicket::query()->where('run_id', $run->id)->where('expires_at', '>', now())->update(['expires_at' => now()]);
            CubeStep::query()->where('run_id', $run->id)->whereNotIn('status', CubeStep::SETTLED)->update(['status' => 'void']);
            CubeBatch::query()->where('run_id', $run->id)->whereIn('status', ['pending', 'claimed'])->update(['status' => 'void', 'error' => '已停止，没有做']);
            CubeEvents::status($run);
        });
        $run->refresh();
    }

    /**
     * 权限收回以后，这个人还在跑的搭建自动停下（S11-3）：不然他自己停不掉（接口都 403），库里一直是 running。
     * 画图任务也一起叫停。只停 AI 这边的状态，已经建出来的不动。$app 为空时停他在本企业的全部。
     */
    public function stopForUser(int $companyId, int $userId, ?int $app = null): int
    {
        $runs = CubeRun::query()->where('company_id', $companyId)->where('user_id', $userId)->whereIn('status', CubeRun::ACTIVE)
            ->when($app !== null, static fn ($q) => $q->where('system_app_id', $app))->get();
        foreach ($runs as $run) {
            try {
                $this->stop($run);
                $session = AiGenSession::query()->where('company_id', $companyId)->find($run->session_id);
                if ($session !== null && PipelineProgress::isAlive($session)) {
                    app(\App\Domain\Generation\Pipeline\PipelineService::class)->requestStop($session);
                }
                Log::info('ai.cube.run_stopped_on_revoke', ['run_id' => $run->id]);
            } catch (\Throwable $e) {
                Log::warning('ai.cube.stop_on_revoke_failed', ['run_id' => $run->id, 'error' => (new \ReflectionClass($e))->getShortName()]);
            }
        }

        return $runs->count();
    }

    /**
     * 定时巡查（ai:cube-prune --sweep，每 5 分钟）：执行权已经失效 $idleMinutes 分钟以上、还没结束的搭建，
     * 现查发起人还能不能搭这个系统。没权限了（授权行没了、离开企业、账号停用、范围收回）或系统没了，就停下置为结束。
     * 查不了（企业服务出错）的这轮跳过。人只是关了页面、权限还在的，不动，回来还能接着搭。
     *
     * @return array{checked: int, stopped: int}
     */
    public function sweepOrphans(int $idleMinutes = 5): array
    {
        $runs = CubeRun::query()->whereIn('status', CubeRun::ACTIVE)->get();
        $checked = 0;
        $stopped = 0;
        foreach ($runs as $run) {
            $lease = CubeSystem::query()->where('company_id', $run->company_id)->where('system_app_id', $run->system_app_id)->first(['lease_expires_at']);
            if ($lease?->lease_expires_at !== null && $lease->lease_expires_at > now()->subMinutes($idleMinutes)) {
                continue;
            }
            $checked++;
            try {
                // 账号停用、离开企业：权限查询照样回原来的级别，所以先单独看成员状态（S11-7）
                if ($this->reader->memberStatus((int) $run->company_id, (int) $run->user_id) !== 'active') {
                    $stopped += $this->stopForUser((int) $run->company_id, (int) $run->user_id);

                    continue;
                }
                app(CubeAccess::class)->check((int) $run->company_id, (int) $run->user_id, (int) $run->system_app_id);
            } catch (CubeError $e) {
                if (in_array($e->errorCode, ['CUBE_FORBIDDEN', 'CUBE_NOT_FOUND'], true)) {
                    $stopped += $this->stopForUser((int) $run->company_id, (int) $run->user_id, (int) $run->system_app_id);
                }
            } catch (\Throwable $e) {
                Log::warning('ai.cube.sweep_check_failed', ['run_id' => $run->id, 'error' => (new \ReflectionClass($e))->getShortName()]);
            }
        }

        return ['checked' => $checked, 'stopped' => $stopped];
    }

    /** @param array<string, mixed> $lease  @return array<string, mixed> 已经建出来的要人自己点删除，AI 不删 */
    public function retract(CubeRun $run, CubeBatch $batch, int $userId, array $lease): array
    {
        return $this->leases->within($run->company_id, $userId, $run->system_app_id, $lease, function () use ($run, $batch): array {
            $batch->refresh();
            if (in_array($batch->status, ['retracted', 'void'], true) || ! $run->active()) {
                throw CubeError::runState('这一项已经不在搭建里了。');
            }
            $o = $this->store->target($run, $batch);
            $column = $this->store->columnId($run, $batch);
            $built = $batch->kind === 'approval' ? $o?->real_id !== null : $column !== null;
            $o?->update(['withdrawn' => true]);
            $batch->update(['status' => 'retracted', 'error' => '已撤回']);
            CubeStep::query()->where('batch_id', $batch->id)->whereNotIn('status', CubeStep::SETTLED)->update(['status' => 'void']);
            CubeEvents::emit($run, 'batch.retracted', ['batch_id' => $batch->uid(), 'title' => $batch->title]);

            return ['cleanup' => $built ? 'user_delete' : 'canvas', 'column_id' => $column, 'name' => $batch->target_json['name'], 'message' => $built
                ? ($batch->kind === 'approval' ? '审批流草稿已经存进系统，不要的话请您在审批设计里自己删除。' : '「'.$batch->target_json['name'].'」已经建在系统里，不要的话请您在左侧自己点删除。')
                : '已经从画布上退回。'];
        });
    }

    /** @param array<string, mixed> $lease */
    public function retry(CubeRun $run, CubeBatch $batch, int $userId, array $lease): void
    {
        $this->leases->within($run->company_id, $userId, $run->system_app_id, $lease, function () use ($run, $batch): void {
            $batch->refresh();
            if (! $run->active() || ! in_array($batch->status, ['parked', 'blocked'], true) || ! CubeStep::query()->where('batch_id', $batch->id)->exists()) {
                throw CubeError::runState('这一项现在不能重新做。');
            }
            $this->rewind($run, $batch);
            $batch->update(['status' => 'pending', 'failures' => 0, 'error' => null]);
            CubeBatch::query()->where('run_id', $run->id)->where('status', 'blocked')->update(['status' => 'pending', 'error' => null]);
        });
    }

    public static function boundSession(int $companyId, int $app, int $sessionId): AiGenSession
    {
        $ok = CubeBinding::query()->where('company_id', $companyId)->where('system_app_id', $app)->where('session_id', $sessionId)->exists();
        $session = $ok ? AiGenSession::query()->where('company_id', $companyId)->find($sessionId) : null;

        return $session ?? throw CubeError::notFound('这个系统的搭建对话');
    }
}
