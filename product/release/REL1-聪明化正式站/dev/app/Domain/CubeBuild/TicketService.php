<?php

namespace App\Domain\CubeBuild;

use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Domain\CubeBuild\Models\CubeStep;
use App\Domain\CubeBuild\Models\CubeSystem;
use App\Domain\CubeBuild\Models\CubeTicket;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 网关短时凭证（契约 37 · 6.8）。网关每次放行 AI 写入之前都来这里核对：
 * 凭证对不对、执行权还在不在、搭建停没停、权限收没收回、是不是照着最新版本改的。任何一条不满足都不放行。
 */
class TicketService
{
    public function __construct(
        private readonly LeaseService $leases,
        private readonly BatchStore $store,
        private readonly SystemReader $reader,
        private readonly Reality $reality,
        private readonly CubeAccess $access,
        private readonly RunService $runs,
    ) {}

    /** @param array<string, mixed> $lease  @return array<string, mixed> */
    public function issue(CubeRun $run, CubeStep $step, int $userId, array $lease, ?int $base): array
    {
        $this->leases->within($run->company_id, $userId, $run->system_app_id, $lease, static fn () => null);
        $batch = CubeBatch::query()->find($step->batch_id);
        $this->assertTurn($run, $batch, $step);
        $ops = $this->opsFor($run, $batch, $step, $userId, $base);

        return $this->leases->within($run->company_id, $userId, $run->system_app_id, $lease, function (CubeSystem $sys) use ($run, $step, $userId, $ops): array {
            $run->refresh();
            $step->refresh();
            $this->assertTurn($run, CubeBatch::query()->find($step->batch_id), $step);
            // 同一步只留最后一张
            CubeTicket::query()->where('step_id', $step->id)->where('expires_at', '>', now())->update(['expires_at' => now()]);
            $secret = Str::random(40);
            $seconds = (int) config('cube_build.ticket_seconds', 120);
            $ticket = CubeTicket::query()->create([
                'company_id' => $run->company_id, 'run_id' => $run->id, 'step_id' => $step->id, 'user_id' => $userId, 'epoch' => $sys->lease_epoch,
                'hash' => hash('sha256', $secret), 'ops_json' => $ops, 'expires_at' => now()->addSeconds($seconds),
            ]);
            // 重新领 = 重新做：上一次的失败回报不再算数
            if (! $step->landed()) {
                $step->update(['evidence_json' => null]);
            }

            return ['ticket' => $ticket->id.'.'.$secret, 'expires_in' => $seconds, 'allow' => array_map(static fn ($o) => $o['method'].' '.$o['path'], $ops)];
        });
    }

    private function assertTurn(CubeRun $run, ?CubeBatch $batch, CubeStep $step): void
    {
        if (! in_array($run->status, ['planning', 'running'], true)) {
            throw CubeError::runState($run->status === 'paused' ? '搭建停着，请先点「接着搭」。' : '这次搭建已经结束了。');
        }
        if (! $step->writes || $step->status !== 'issued' || $batch?->status !== 'claimed') {
            throw CubeError::step('这一步现在不能保存，请刷新后再试。');
        }
        if (CubeStep::query()->where('batch_id', $batch->id)->where('seq', '<', $step->seq)->whereNotIn('status', CubeStep::SETTLED)->exists()) {
            throw CubeError::step('前面还有步骤没有交回执，请先交完再保存。');
        }
    }

    /**
     * 这一步允许网关放行哪几个接口，各用一次。参数约束由 consume 逐项比对。
     *
     * @return list<array<string, mixed>>
     */
    private function opsFor(CubeRun $run, CubeBatch $batch, CubeStep $step, int $userId, ?int $base): array
    {
        $app = $run->system_app_id;
        $column = $this->store->columnId($run, $batch);
        $owner = $batch->kind === 'approval' ? $this->store->find($run, 'form', (string) ($batch->target_json['form'] ?? '')) : $this->store->target($run, $batch);
        if ($owner?->origin === 'human') {
            throw CubeError::forbidden('这是人建的，AI 只引用，不修改。');
        }
        $rename = static fn (string $name): array => ['op' => 'rename', 'method' => 'PUT', 'path' => "system-apps/{$app}/columns/{$column}/name", 'match' => ['name' => $name], 'main' => false];
        switch ($step->action) {
            case 'tree.addGroup':
            case 'tree.newForm':
                $form = $step->action === 'tree.newForm';
                $parent = null;
                if ($form && isset($step->params_json['group'])) {
                    $parent = $this->store->find($run, 'group', $step->params_json['group'])?->real_id ?? throw CubeError::step('要放进去的分组还没有建好。');
                }
                $match = ['node_type' => $form ? ($step->params_json['flow'] ? 'flow_form' : 'form') : 'group', 'parent_id' => $parent] + ($form ? [] : ['name' => $step->params_json['name']]);

                return [['op' => 'column', 'method' => 'POST', 'path' => "system-apps/{$app}/columns", 'match' => $match, 'inject' => ['client_node_id' => $this->reality->clientNodeId($run, $batch)], 'main' => true]];
            case 'form.rename':
                $this->assertColumn($run, $userId, $column);

                return [['main' => true] + $rename($step->params_json['name'])];
            case 'form.save':
                $this->assertColumn($run, $userId, $column);
                if ($this->reader->published($run->company_id, $userId, $app, [$column]) !== []) {
                    throw new CubeError('CUBE_SYSTEM_PUBLISHED', '这张表单刚刚发布给人用了，AI 不再改它。');
                }
                $expect = $batch->base_json['definition_id'] ?? null;
                if ($base !== null && $base !== $expect) {
                    throw CubeError::stale('画布上的表单不是最新的，需要重新安排。');
                }
                $this->assertDefinition($run, $userId, $column, $expect);

                return [$rename((string) $this->store->target($run, $batch)?->name), [
                    'op' => 'definition', 'method' => 'POST', 'path' => 'forms/designer/definitions', 'main' => true,
                    'match' => ['system_id' => $app, 'column_id' => $column, 'base_definition_id' => $expect],
                ]];
            case 'approval.save_draft':
                $this->assertColumn($run, $userId, $column);
                $expect = $batch->base_json['flow_id'] ?? null;
                if ($base !== null && $base !== $expect) {
                    throw CubeError::stale('打开着的审批流不是最新的，需要重新安排。');
                }
                $mark = $batch->base_json['flow_updated_at'] ?? null;
                $this->assertFlow($run, $userId, $column, $expect, $mark);

                return [['op' => 'flow', 'method' => 'POST', 'path' => 'approval-flows', 'main' => true, 'mark' => $mark, 'match' => ['system_id' => $app, 'column_id' => $column, 'id' => $expect]]];
        }
        throw CubeError::step('这一步不用保存。');
    }

    private function assertColumn(CubeRun $run, int $userId, ?int $column): void
    {
        if ($column === null || ! in_array($column, array_map(static fn ($c) => (int) $c['id'], $this->reader->columns($run->company_id, $userId, $run->system_app_id)), true)) {
            throw CubeError::stale('这张表单已经被人删掉了，AI 不会再建回来。');
        }
    }

    private function assertDefinition(CubeRun $run, int $userId, int $column, ?int $expect): void
    {
        if ($this->reader->definition($run->company_id, $userId, $run->system_app_id, $column)['id'] !== $expect) {
            throw CubeError::stale('这张表单刚刚被别人保存过，需要照最新的重新安排。');
        }
    }

    private function assertFlow(CubeRun $run, int $userId, int $column, ?int $expect, ?string $mark): void
    {
        $flow = $this->reader->flow($run->company_id, $userId, $run->system_app_id, $column);
        if ($flow['id'] !== null && $flow['status'] !== 'draft') {
            throw CubeError::stale('审批流刚刚启用了，AI 不能再改。要改的话，请您在审批设计里点「新增版本」自己改。');
        }
        if ($flow['id'] !== $expect || $flow['mark'] !== $mark) {
            throw CubeError::stale('这条审批流刚刚被别人改过，需要照最新的重新安排。');
        }
    }

    /**
     * 网关放行之前来核对。通过 = 这个接口的这次机会用掉了。
     *
     * @param  array<string, mixed>  $in  {ticket, company_id, user_id, method, path, body, request_id}
     * @return array<string, mixed>
     */
    public function consume(array $in): array
    {
        CubeAccess::assertEnabled();
        $ticket = $this->lookup((string) $in['ticket'], (int) $in['company_id'], (int) $in['user_id']);
        $run = CubeRun::query()->find($ticket->run_id);
        [$index, $op] = $this->matchOp($ticket, $in);

        // 权限和现状要现查，放在事务外面
        $this->access->assert($run->company_id, $ticket->user_id, $run->system_app_id);
        if ($op['op'] === 'definition') {
            $this->assertDefinition($run, $ticket->user_id, $op['match']['column_id'], $op['match']['base_definition_id']);
        } elseif ($op['op'] === 'flow') {
            $this->assertFlow($run, $ticket->user_id, $op['match']['column_id'], $op['match']['id'], $op['mark']);
        }

        return DB::transaction(function () use ($ticket, $run, $index, $op, $in): array {
            $sys = $this->leases->lockRow($run->company_id, $run->system_app_id);
            $ticket = CubeTicket::query()->lockForUpdate()->find($ticket->id);
            $run->refresh();
            $step = CubeStep::query()->find($ticket->step_id);
            // 先看停没停：停止时凭证也会一起作废，要给对原因
            if (! in_array($run->status, ['planning', 'running'], true)) {
                throw CubeError::runState('搭建已经停下，这一步没有保存。');
            }
            if (! $sys->held() || $sys->lease_epoch !== $ticket->epoch || $sys->lease_user_id !== $ticket->user_id) {
                throw CubeError::leaseLost();
            }
            if ($ticket->expires_at->isPast() || $step->status !== 'issued' || in_array($index, $ticket->used_json ?? [], true)) {
                throw self::invalid();
            }
            $ticket->update(['used_json' => [...($ticket->used_json ?? []), $index]]);
            $step->update(['request_id' => mb_substr((string) ($in['request_id'] ?? ''), 0, 64) ?: null, 'actor_user_id' => $ticket->user_id]);

            return ['step_id' => $step->uid, 'run_id' => $run->id, 'op' => $index, 'inject' => (object) ($op['inject'] ?? [])];
        });
    }

    /** 网关把结果报回来。只认用过的凭证；同一步成功过就不会再被改成失败 @param array<string, mixed> $in */
    public function report(array $in): void
    {
        $ticket = $this->lookup((string) $in['ticket'], (int) $in['company_id'], (int) $in['user_id'], false);
        $index = (int) $in['op'];
        $op = $ticket->ops_json[$index] ?? null;
        if ($op === null || ! in_array($index, $ticket->used_json ?? [], true)) {
            throw self::invalid();
        }
        $ok = $in['status'] >= 200 && $in['status'] < 300;
        DB::transaction(function () use ($ticket, $op, $in, $ok): void {
            $step = CubeStep::query()->lockForUpdate()->find($ticket->step_id);
            if ($step->landed()) {
                return;
            }
            if (! $op['main']) {
                if ($ok && isset($in['ids']['name'])) {
                    $step->update(['evidence_json' => ['renamed' => $in['ids']['name']] + ($step->evidence_json ?? [])]);
                }

                return;
            }
            $ids = array_filter(array_intersect_key($in['ids'] ?? [], array_flip(['column_id', 'definition_id', 'flow_id', 'flow_updated_at', 'name'])), static fn ($v) => $v !== null);
            // 成功却没带回编号：不算数，等「先查再定」去核对
            $need = ['column' => 'column_id', 'definition' => 'definition_id', 'flow' => 'flow_id'][$op['op']] ?? null;
            $step->update(['evidence_json' => ['landed' => $ok && ($need === null || ! empty($ids[$need])), 'status' => (int) $in['status'], 'request_id' => $in['request_id'] ?? null] + $ids + ($step->evidence_json ?? [])]);
            // 点停止时这次保存已经发出去了：步骤作废，但东西确实在系统里，编号要记住，下次不会再建一份
            if ($step->status === 'void' && $step->landed()) {
                $this->runs->landed(CubeRun::query()->find($step->run_id), CubeBatch::query()->find($step->batch_id), $step);
            }
        });
        if ($ok) {
            Log::info('ai.cube.write', ['company_id' => $ticket->company_id, 'user_id' => $ticket->user_id, 'run_id' => $ticket->run_id, 'step_id' => $ticket->step_id, 'op' => $op['op'], 'request_id' => $in['request_id'] ?? null]);
        }
    }

    private function lookup(string $raw, int $companyId, int $userId, bool $fresh = true): CubeTicket
    {
        [$id, $secret] = array_pad(explode('.', $raw, 2), 2, '');
        $ticket = ctype_digit($id) ? CubeTicket::query()->find((int) $id) : null;
        if ($ticket === null || ! hash_equals($ticket->hash, hash('sha256', $secret)) || $ticket->company_id !== $companyId || $ticket->user_id !== $userId) {
            throw self::invalid();
        }

        return $ticket;
    }

    /** @param array<string, mixed> $in  @return array{0: int, 1: array<string, mixed>} */
    private function matchOp(CubeTicket $ticket, array $in): array
    {
        $body = is_array($in['body'] ?? null) ? $in['body'] : [];
        foreach ($ticket->ops_json as $i => $op) {
            if ($op['method'] !== strtoupper((string) $in['method']) || $op['path'] !== $in['path']) {
                continue;
            }
            foreach ($op['match'] as $key => $want) {
                $got = $body[$key] ?? null;
                $got = is_int($want) && is_numeric($got) ? (int) $got : $got;
                if ($got !== $want) {
                    // 保存时没带版本号，也算没照最新版本改
                    throw $key === 'base_definition_id' ? CubeError::stale('保存时依据的版本不对，需要照最新的重新安排。') : self::invalid();
                }
            }

            return [$i, $op];
        }
        throw self::invalid();
    }

    private static function invalid(): CubeError
    {
        return new CubeError('CUBE_TICKET_INVALID', '这一步的保存许可已经失效，请重新领取。', 403);
    }
}
