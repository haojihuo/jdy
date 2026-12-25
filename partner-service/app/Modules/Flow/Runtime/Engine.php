<?php

namespace App\Modules\Flow\Runtime;

use App\Modules\Eligibility\Services\RuleEvaluator;
use App\Modules\Eligibility\Services\ThresholdService;
use App\Modules\Flow\Definition\FormSchema;
use App\Modules\Flow\Definition\NodeTypes;
use App\Modules\Flow\Ports\CorePort;
use App\Modules\Flow\Services\DefinitionService;
use App\Modules\Flow\Support\FlowException;
use App\Modules\Flow\Support\J;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 伙伴流程运行时（P2 §4）。
 *
 * 并发：所有推进都在 tx() 里、先 SELECT … FOR UPDATE 锁实例行；企业办理带 node_run.rev 乐观锁（P2 §4.10）。
 * 事务提交后再做：发进程内事件（A 的 PartnerEvents）、立即尝试发外发箱。
 *
 * 实例状态：draft → running → approved / rejected / withdrawn / terminated / expired；running ⇄ suspended；draft → discarded。
 * 节点运行：active / waiting → completed；superseded（被退回，数据保留）/ skipped / cancelled / timed_out / failed。
 *
 * actor 形如 ['type' => company|platform|system, 'id' => userId, 'ip' => ?]。
 */
class Engine
{
    public const TERMINAL = DefinitionService::TERMINAL;

    public const OPEN_RUN = ['active', 'waiting', 'failed'];

    /** 已开始的用途要求的身份状态（P1 §6） */
    private const MEMBERSHIP_STATES = [
        'upgrade' => ['ACTIVE'],
        'downgrade' => ['ACTIVE', 'GRACE'],
        'renew' => ['ACTIVE', 'GRACE', 'SUSPENDED'],
        'exit' => ['ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED'],
        'reactivate' => ['SUSPENDED', 'DEACTIVATED'],
        'profile_change' => ['ACTIVE', 'GRACE', 'SUSPENDED'],
    ];

    /** @var list<callable> 事务提交后执行 */
    private array $after = [];

    /** @var list<int> 本次推进新写的外发箱行 */
    private array $outboxIds = [];

    private int $txDepth = 0;

    public function __construct(
        public readonly DefinitionService $defs,
        public readonly ThresholdService $thresholds,
        public readonly RuleEvaluator $evaluator,
        public readonly CorePort $core,
        public readonly Timers $timers,
        public readonly Outbox $outbox,
    ) {
        $this->outbox->onSuccess('partner_flow_payment', fn (array $data, object $row) => app(PaymentService::class)->onOrderCreated($data, $row));
    }

    // =====================================================================
    // 事务与通用
    // =====================================================================

    /** @template T @param callable():T $fn @return T */
    public function tx(callable $fn): mixed
    {
        $this->txDepth++;
        try {
            $res = DB::transaction($fn, 3);
        } catch (\Throwable $e) {
            $this->txDepth--;
            if ($this->txDepth === 0) {
                $this->after = [];
                $this->outboxIds = [];
            }
            throw $e;
        }
        $this->txDepth--;
        if ($this->txDepth === 0) {
            $after = $this->after;
            $ids = $this->outboxIds;
            $this->after = [];
            $this->outboxIds = [];
            foreach ($after as $cb) {
                try {
                    $cb();
                } catch (\Throwable $e) {
                    Log::warning('partner.flow.after_commit_failed', ['error' => $e->getMessage()]);
                }
            }
            if ($ids !== []) {
                try {
                    $this->outbox->dispatch($ids);
                } catch (\Throwable $e) {
                    Log::warning('partner.flow.outbox_immediate_failed', ['error' => $e->getMessage()]);
                }
            }
        }

        return $res;
    }

    public function afterCommit(callable $cb): void
    {
        $this->after[] = $cb;
    }

    public function pushOutbox(string $method, string $path, array $payload, string $idemKey, ?string $refType = null, ?int $refId = null): void
    {
        $this->outboxIds[] = $this->outbox->push($method, $path, $payload, $idemKey, $refType, $refId);
    }

    public function lock(int $instanceId): object
    {
        $i = DB::table('pf_instances')->where('id', $instanceId)->lockForUpdate()->first();
        if ($i === null) {
            throw FlowException::notFound('申请不存在');
        }

        return $i;
    }

    public function compiled(object $inst): array
    {
        return J::dec($inst->compiled_snapshot);
    }

    public function node(object $inst, string $nodeId): array
    {
        $n = $this->compiled($inst)['nodes'][$nodeId] ?? null;
        if ($n === null) {
            throw FlowException::notFound('节点不存在');
        }

        return $n;
    }

    public function vars(object $inst): array
    {
        return J::dec($inst->vars);
    }

    public function setVars(object $inst, array $set): void
    {
        $v = $this->vars($inst);
        foreach ($set as $k => $val) {
            if ($val === null) {
                unset($v[$k]);
            } else {
                $v[$k] = $val;
            }
        }
        DB::table('pf_instances')->where('id', $inst->id)->update(['vars' => J::enc($v)]);
        $inst->vars = J::enc($v);
    }

    public function updateInstance(object $inst, array $upd): void
    {
        $upd['rev'] = (int) $inst->rev + 1;
        $upd['updated_at'] = now();
        $upd['last_activity_at'] = now();
        DB::table('pf_instances')->where('id', $inst->id)->update($upd);
        foreach ($upd as $k => $v) {
            $inst->{$k} = $v;
        }
    }

    public function event(object $inst, string $type, array $actor, ?int $runId = null, array $payload = [], ?string $reason = null, ?string $from = null, ?string $to = null): void
    {
        DB::table('pf_events')->insert([
            'instance_id' => $inst->id, 'node_run_id' => $runId, 'event_type' => $type, 'actor_type' => $actor['type'] ?? 'system',
            'actor_id' => $actor['id'] ?? null, 'from_status' => $from, 'to_status' => $to, 'payload' => J::enc($payload),
            'reason' => $reason !== null ? mb_substr($reason, 0, 500) : null, 'ip' => $actor['ip'] ?? null, 'created_at' => now(),
        ]);
    }

    /** 标准事件载荷（给 A / D / E 订阅） */
    public function basePayload(object $inst): array
    {
        return [
            'instance_no' => $inst->instance_no, 'company_id' => (int) $inst->company_id, 'subject_id' => $inst->subject_id ? (int) $inst->subject_id : null,
            'membership_id' => $inst->membership_id ? (int) $inst->membership_id : null, 'role_type_code' => $inst->role_type_code,
            'purpose' => $inst->purpose, 'from_plan_code' => $inst->from_plan_code, 'to_plan_code' => $inst->to_plan_code,
            'status' => $inst->status, 'applicant_user_id' => $inst->applicant_user_id ? (int) $inst->applicant_user_id : null,
            'flow_code' => $inst->flow_code, 'flow_version' => (int) $inst->flow_version,
        ];
    }

    public function emitAfter(object $inst, string $type, array $extra = [], ?string $uidSuffix = null): void
    {
        $payload = $this->basePayload($inst) + $extra;
        $uid = 'flow:'.$inst->instance_no.':'.$type.($uidSuffix !== null ? ':'.$uidSuffix : '');
        $this->afterCommit(fn () => $this->core->emit($type, $payload, $uid));
    }

    public static function platformCompanyId(): int
    {
        $ids = (array) config('partner.platform_company_ids', [1]);

        return (int) ($ids[0] ?? 1);
    }

    // =====================================================================
    // 发起
    // =====================================================================

    /**
     * 发起申请（P2 §7.1 POST applications / §7.3 flows/start）。
     *
     * @param  array{company_id:int, user_id?:?int, role_type_code:string, plan_code?:?string, purpose:string, by?:string, membership_id?:?int, reuse_last?:bool, reason?:?string, flow_code?:?string, change_id?:?int, threshold?:string, subject_id?:?int}  $p
     *
     * A 的申请入口发事件后由监听器调用时（FlowEventListener）：带 membership_id / flow_code / change_id；
     * threshold=cached 表示 A 刚经 ApplicationGate 强制重算过，这里读刚算好的值冻结即可；skip 表示不看门槛（续费 / 退出）。
     * 自然人主体没有企业：company_id=0，带 subject_id。
     */
    public function start(array $p, array $actor): object
    {
        $companyId = (int) $p['company_id'];
        $purpose = (string) $p['purpose'];
        $role = (string) $p['role_type_code'];
        $by = (string) ($p['by'] ?? 'user');
        if (! isset(NodeTypes::PURPOSES[$purpose]) || $purpose === 'fragment') {
            throw FlowException::invalid(['purpose' => ['用途不对']]);
        }
        if (in_array($companyId, array_merge((array) config('partner.platform_company_ids', []), (array) config('partner.bridge_company_ids', [])), true)) {
            throw FlowException::state('PLATFORM_COMPANY', [], '平台企业和身份桥企业不能申请成为合作伙伴');
        }
        // ---- 身份前置条件 ----
        $subject = $companyId > 0 ? $this->core->subjectByCompany($companyId) : null;
        if ($subject === null && ! empty($p['subject_id'])) {
            $subject = ['id' => (int) $p['subject_id'], 'subject_type' => $p['subject_type'] ?? 'NATURAL_PERSON', 'company_id' => $companyId ?: null];
        }
        $owner = $companyId > 0 ? (string) $companyId : 's'.(int) ($subject['id'] ?? 0); // 唯一键用：企业按企业，自然人按主体
        $memberships = $subject === null ? [] : $this->core->memberships((int) $subject['id']);
        foreach ($memberships as $ms) {
            if (in_array('EXPELLED', (array) ($ms['flags'] ?? []), true)) {
                throw FlowException::state('EXPELLED', [], '已被清退，不能再申请');
            }
        }
        $mine = array_values(array_filter($memberships, static fn ($m) => ($m['role_type_code'] ?? '') === $role
            && ! in_array($m['status'] ?? '', ['REJECTED', 'WITHDRAWN', 'EXITED'], true)));
        $membership = null;
        if (! empty($p['membership_id'])) {
            foreach ($memberships as $m) {
                if ((int) $m['id'] === (int) $p['membership_id']) {
                    $membership = $m;
                }
            }
            if ($membership === null) {
                throw FlowException::partnerNotFound('身份不存在');
            }
        } else {
            $membership = $mine[0] ?? null;
        }
        $fromPlan = $membership['plan_code'] ?? null;
        $toPlan = $p['plan_code'] ?? null;
        if (in_array($purpose, ['onboard', 'add_role'], true)) {
            if ($membership !== null && ! in_array($membership['status'], ['APPLYING', 'ONBOARDING'], true)) {
                throw FlowException::state((string) $membership['status'], ['（无该角色身份）'], '已经持有这个角色');
            }
            if ($purpose === 'add_role' && $subject === null) {
                $purpose = 'onboard';
            }
            if ($purpose === 'onboard' && $subject !== null && array_filter($memberships, static fn ($m) => ! in_array($m['status'] ?? '', ['REJECTED', 'WITHDRAWN', 'EXITED', 'APPLYING', 'ONBOARDING'], true)) !== []) {
                $purpose = 'add_role'; // 已是伙伴再申请新角色 = 加身份
            }
        } else {
            if ($membership === null) {
                throw FlowException::partnerNotFound('还没有这个角色的身份');
            }
            $allowed = self::MEMBERSHIP_STATES[$purpose] ?? [];
            if ($allowed !== [] && ! in_array($membership['status'], $allowed, true)) {
                throw FlowException::state((string) $membership['status'], $allowed);
            }
            if (in_array($purpose, ['renew', 'exit', 'reactivate', 'profile_change'], true)) {
                $toPlan ??= $fromPlan;
            }
            if (in_array($purpose, ['upgrade', 'downgrade'], true)) {
                if ($toPlan === null || $toPlan === $fromPlan) {
                    throw FlowException::invalid(['plan_code' => ['请选择目标套餐']]);
                }
                $a = $this->core->plan((string) $fromPlan);
                $b = $this->core->plan((string) $toPlan);
                if ($a !== null && $b !== null) {
                    if ($purpose === 'upgrade' && $b['tier_rank'] <= $a['tier_rank']) {
                        throw FlowException::invalid(['plan_code' => ['升级的目标套餐必须更高']]);
                    }
                    if ($purpose === 'downgrade' && $b['tier_rank'] >= $a['tier_rank']) {
                        throw FlowException::invalid(['plan_code' => ['降级的目标套餐必须更低']]);
                    }
                }
            }
        }
        // ---- 冷却期（被驳回后，P2 §4.6）----
        $last = DB::table('pf_instances')->where('company_id', $companyId)->when($companyId === 0, fn ($q) => $q->where('subject_id', (int) ($subject['id'] ?? 0)))
            ->where('role_type_code', $role)->where('purpose', $purpose)
            ->where('status', 'rejected')->whereNotNull('cooldown_until')->orderByDesc('id')->first();
        if ($last !== null && $by === 'user' && strtotime((string) $last->cooldown_until) > time()) {
            throw FlowException::state('COOLDOWN', [], '被驳回后的冷却期内，'.$last->cooldown_until.' 之后可以再申请', ['until' => (string) $last->cooldown_until]);
        }
        // ---- 流程 ----
        // A 在事件里带了套餐 / 角色上配置的流程编码时优先用（PlanCatalog::flowCode），否则按 B 的绑定解析
        $flowCode = ! empty($p['flow_code']) && $this->defs->liveVersion((string) $p['flow_code']) !== null
            ? (string) $p['flow_code'] : $this->defs->resolveFlowCode($role, $toPlan, $purpose);
        $ver = $flowCode === null ? null : $this->defs->liveVersion($flowCode);
        if ($ver === null) {
            throw FlowException::state('NO_FLOW', [], '这个角色暂时没有可用的申请流程');
        }
        // ---- 门槛：服务端强制重算并冻结（系统发起的续费等不看门槛）----
        $snapshot = null;
        $thMode = (string) ($p['threshold'] ?? ($by === 'user' ? 'force' : 'skip'));
        if ($thMode !== 'skip') {
            $eval = $this->thresholds->evaluateFor($companyId, $role, $toPlan, $purpose, $thMode === 'force');
            $snapshot = $eval;
            if (! $eval['passed'] && $eval['block_apply']) {
                throw FlowException::eligibility(RuleEvaluator::failedLeaves($eval));
            }
        }
        $compiled = J::dec($ver->compiled_json);
        $reuse = null;
        if (! empty($p['reuse_last'])) {
            $reuse = DB::table('pf_instances')->where('company_id', $companyId)->where('role_type_code', $role)->where('flow_code', $flowCode)
                ->whereIn('status', self::TERMINAL)->orderByDesc('id')->value('id');
        }

        return $this->tx(function () use ($companyId, $p, $by, $subject, $membership, $role, $fromPlan, $toPlan, $purpose, $flowCode, $ver, $compiled, $snapshot, $reuse, $actor, $owner) {
            $no = 'PA'.now()->format('ymdHis').strtoupper(Str::random(6));
            $vars = [
                'apply.company_id' => $companyId, 'apply.user_id' => $p['user_id'] ?? null, 'apply.role_type_code' => $role, 'apply.plan_code' => $toPlan,
                'apply.from_plan_code' => $fromPlan, 'apply.purpose' => $purpose, 'apply.is_partner' => $subject !== null, 'apply.by' => $by,
                'apply.subject_type' => $subject['subject_type'] ?? null, 'apply.change_id' => $p['change_id'] ?? null,
                'apply.membership_id' => $membership['id'] ?? null, 'apply.reason' => $p['reason'] ?? null,
            ];
            try {
                $id = DB::table('pf_instances')->insertGetId([
                    'instance_no' => $no, 'company_id' => $companyId, 'applicant_user_id' => $p['user_id'] ?? null, 'started_by' => $by,
                    'subject_id' => $subject['id'] ?? null, 'membership_id' => $membership['id'] ?? null, 'role_type_code' => $role,
                    'from_plan_code' => $fromPlan, 'to_plan_code' => $toPlan, 'purpose' => $purpose, 'flow_code' => $flowCode, 'flow_version' => (int) $ver->version,
                    'compiled_snapshot' => $ver->compiled_json, 'threshold_snapshot' => J::enc($snapshot), 'vars' => J::enc(array_filter($vars, static fn ($v) => $v !== null)),
                    'status' => $by === 'user' ? 'draft' : 'running', 'rev' => 0, 'started_at' => now(), 'reuse_from_id' => $reuse,
                    'active_key' => $owner.':'.$role.':'.$purpose,
                    'tier_key' => in_array($purpose, NodeTypes::TIER_PURPOSES, true) ? 'tier:'.$owner : null,
                    'last_activity_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (QueryException $e) {
                // 唯一索引 active_key / tier_key：同类申请或改档位类申请已有进行中的
                $open = DB::table('pf_instances')->where('company_id', $companyId)->whereNotIn('status', self::TERMINAL)
                    ->where(fn ($q) => $q->where('active_key', $owner.':'.$role.':'.$purpose)->orWhere('tier_key', 'tier:'.$owner))->first();
                throw new FlowException('DUPLICATE', '已有进行中的同类申请', 409, ['instance_no' => $open?->instance_no, 'status' => $open?->status]);
            }
            $inst = DB::table('pf_instances')->where('id', $id)->lockForUpdate()->first();
            $this->event($inst, 'started', $actor, null, ['flow_code' => $flowCode, 'version' => (int) $ver->version, 'by' => $by], $p['reason'] ?? null, null, $inst->status);
            if ($inst->status === 'draft') {
                $this->timers->add($id, null, 'draft_expire', now()->addDays((int) ($compiled['settings']['draft_expire_days'] ?? 30)));
            }
            $this->emitAfter($inst, 'flow.started');
            if (in_array($purpose, ['onboard', 'add_role'], true) && ! empty($membership['id']) && ($membership['status'] ?? '') === 'APPLYING') {
                // A 的身份 APPLYING → ONBOARDING（P1 §6.1：入驻流程开始）
                $core = $this->core;
                $mid = (int) $membership['id'];
                $this->afterCommit(fn () => $core->startOnboarding($mid, $no));
            }
            $this->run($inst, $compiled['start'], null, $actor);
            $inst = DB::table('pf_instances')->where('id', $id)->first();
            if ($inst->status === 'draft' && $inst->current_actor !== 'E') {
                // 第一个等待节点不是企业办理（如升级流程直接进平台审核）：没有「待提交」阶段，直接进入办理中
                $this->updateInstance($inst, ['status' => 'running', 'submitted_at' => now()]);
                $this->timers->cancelInstance($id, ['draft_expire']);
                $inst = DB::table('pf_instances')->where('id', $id)->first();
            }

            return $inst;
        });
    }

    // =====================================================================
    // 推进
    // =====================================================================

    /** 从 $nodeId 开始往下走，直到遇到需要等待的节点或结束 */
    public function run(object $inst, ?string $nodeId, ?array $notice, array $actor): void
    {
        $guard = 0;
        while ($nodeId !== null && $guard++ < 500) {
            $nodeId = $this->enter($inst, $nodeId, $notice, $actor);
            $notice = null;
        }
    }

    /** 进入一个节点；自动节点直接完成并返回下一个节点 id，需要等待时返回 null */
    private function enter(object $inst, string $nodeId, ?array $notice, array $actor): ?string
    {
        if (in_array($inst->status, self::TERMINAL, true) || $inst->status === 'suspended') {
            return null;
        }
        // 内置伪节点
        if ($nodeId === '__reject__') {
            $this->finish($inst, 'rejected', '平台审核驳回', $actor);

            return null;
        }
        if ($nodeId === '__expire__') {
            $this->finish($inst, 'expired', '超时未办理，申请已关闭', $actor);

            return null;
        }
        $c = $this->compiled($inst);
        $node = $c['nodes'][$nodeId] ?? null;
        if ($node === null) {
            $this->suspend($inst, '流程定义里找不到节点 '.$nodeId, $actor);

            return null;
        }
        // 运行时兜底（P2 §3.6）
        $visits = DB::table('pf_node_runs')->where('instance_id', $inst->id)->where('node_id', $nodeId)->count();
        if ($visits >= (int) $c['settings']['max_visits'] || (int) $inst->step_count >= (int) $c['settings']['max_steps']) {
            $this->suspend($inst, $visits >= (int) $c['settings']['max_visits'] ? "节点「{$node['name']}」进入次数超过上限" : '实例步数超过上限', $actor);

            return null;
        }
        $prev = DB::table('pf_node_runs')->where('instance_id', $inst->id)->where('node_id', $nodeId)->orderByDesc('id')->first();
        $runId = (int) DB::table('pf_node_runs')->insertGetId([
            'instance_id' => $inst->id, 'node_id' => $nodeId, 'node_type' => $node['type'], 'node_name' => $node['name'],
            'attempt' => $visits + 1, 'prev_run_id' => $prev?->id, 'status' => 'active', 'actor' => $node['actor'],
            'notice' => J::enc($notice), 'entered_at' => now(), 'rev' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $run = DB::table('pf_node_runs')->where('id', $runId)->first();
        $this->updateInstance($inst, [
            'current_node_id' => $nodeId, 'current_run_id' => $runId, 'current_actor' => $node['actor'],
            'waiting_for' => null, 'step_count' => (int) $inst->step_count + 1,
        ]);

        return match ($node['type']) {
            'start' => $this->autoNext($inst, $run, $node, 'next', [], $actor),
            'end_pass' => $this->endPass($inst, $run, $node, $actor),
            'end_reject' => $this->endReject($inst, $run, $node, $actor),
            'form', 'upload', 'self_check', 'esign' => $this->waitEnterprise($inst, $run, $node, $node['type']),
            'exam' => $this->waitEnterprise($inst, $run, $node, 'exam'),
            'review' => app(ReviewService::class)->enter($inst, $run, $node),
            'payment' => app(PaymentService::class)->enter($inst, $run, $node, $actor),
            'wait' => $this->enterWait($inst, $run, $node),
            'condition' => $this->enterCondition($inst, $run, $node, $actor),
            'goto' => $this->enterGoto($inst, $run, $node, $actor),
            'action' => $this->enterAction($inst, $run, $node, $actor),
            'notify' => $this->enterNotify($inst, $run, $node, $actor),
            default => $this->failRun($inst, $run, '节点类型一期不支持：'.$node['type'], $actor),
        };
    }

    /** 自动节点完成并返回下一个节点 */
    private function autoNext(object $inst, object $run, array $node, string $port, array $data, array $actor): ?string
    {
        DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'completed', 'result' => $port, 'data' => J::enc($data), 'finished_at' => now(), 'updated_at' => now()]);

        return $this->target($inst, $node, $port);
    }

    /** 出口 → 目标节点（处理 __next__ / __stay__ / 退回续走 resume） */
    public function target(object $inst, array $node, string $port): ?string
    {
        $to = $node['outs'][$port] ?? null;
        if ($to === '__next__') {
            $to = $node['outs']['next'] ?? null;
        }
        if ($to === '__stay__') {
            return null;
        }
        if ($to === null) {
            $this->suspend($inst, "节点「{$node['name']}」的出口 {$port} 没有去向", ['type' => 'system']);

            return null;
        }

        return $to;
    }

    private function waitEnterprise(object $inst, object $run, array $node, string $waitingFor): ?string
    {
        $c = $node['config'];
        $sla = (float) ($c['sla_hours'] ?? 336);
        $due = now()->addMinutes((int) round($sla * 60));
        DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'waiting', 'due_at' => $due, 'updated_at' => now()]);
        $this->updateInstance($inst, ['waiting_for' => $waitingFor]);
        if ($sla > 24) {
            $this->timers->add($inst->id, $run->id, 'remind', $due->copy()->subHours(24), ['who' => 'company']);
        }
        $this->timers->add($inst->id, $run->id, 'timeout', $due, ['who' => 'company', 'reminds' => 0]);
        $this->afterCommit(fn () => $this->core->todo('flow_node', (int) $inst->company_id, null, '伙伴申请待办理：'.$node['name'], 'partner-join?no='.$inst->instance_no, $due->toDateTimeString(), 'flow-run:'.$run->id));

        return null;
    }

    private function enterWait(object $inst, object $run, array $node): ?string
    {
        $c = $node['config'];
        $mode = (string) ($c['mode'] ?? 'delay');
        $fire = null;
        if ($mode === 'delay') {
            $fire = now()->addMinutes((int) round((float) ($c['hours'] ?? 24) * 60));
        } elseif ($mode === 'until') {
            $raw = ! empty($c['until_var']) ? ($this->vars($inst)[(string) $c['until_var']] ?? null) : ($c['until'] ?? null);
            $ts = $raw !== null ? strtotime((string) $raw) : false;
            $fire = $ts === false ? now() : \Illuminate\Support\Carbon::createFromTimestamp($ts);
        }
        DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'waiting', 'due_at' => $fire, 'updated_at' => now()]);
        $this->updateInstance($inst, ['waiting_for' => $mode === 'manual' ? 'event' : 'timer', 'current_actor' => $mode === 'manual' ? 'P' : 'S']);
        if ($fire !== null) {
            $this->timers->add($inst->id, $run->id, 'wait', $fire);
        }
        if (! empty($c['timeout_hours'])) {
            $this->timers->add($inst->id, $run->id, 'timeout', now()->addMinutes((int) round((float) $c['timeout_hours'] * 60)), ['who' => 'wait']);
        }

        return null;
    }

    private function enterCondition(object $inst, object $run, array $node, array $actor): ?string
    {
        $refresh = (bool) ($node['config']['refresh'] ?? false);
        $vars = $this->vars($inst);
        $resolver = static fn (string $k) => $vars[$k] ?? null;
        foreach ($node['branches'] as $b) {
            if ($b['when'] === null) {
                return $this->goBranch($inst, $run, $node, $b, ['branch' => 'default'], $actor);
            }
            $r = $this->evaluator->evaluate($b['when'], (int) $inst->company_id, $refresh, $resolver);
            if ($r['passed']) {
                return $this->goBranch($inst, $run, $node, $b, ['branch' => $b['id'], 'evaluation' => $r], $actor);
            }
        }

        return $this->failRun($inst, $run, '条件节点没有可走的分支', $actor);
    }

    private function goBranch(object $inst, object $run, array $node, array $b, array $data, array $actor): ?string
    {
        DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'completed', 'result' => $b['id'], 'data' => J::enc($data), 'finished_at' => now(), 'updated_at' => now()]);
        if ($b['to'] === null) {
            return $this->failRun($inst, $run, '条件分支没有去向', $actor);
        }
        if (in_array($b['id'], $node['back'] ?? [], true)) {
            $this->supersedeFrom($inst, $b['to'], $run->id);

            return $this->enterReturned($inst, $b['to'], ['type' => 'return', 'reason' => $node['config']['notice'] ?? ('条件「'.$node['name'].'」未满足，请重新办理'), 'by' => 'system', 'at' => now()->toDateTimeString()], $actor);
        }

        return $b['to'];
    }

    private function enterGoto(object $inst, object $run, array $node, array $actor): ?string
    {
        $target = (string) ($node['config']['target'] ?? '');
        DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'completed', 'result' => 'next', 'finished_at' => now(), 'updated_at' => now()]);
        $this->supersedeFrom($inst, $target, $run->id);

        return $this->enterReturned($inst, $target, ['type' => 'return', 'reason' => (string) ($node['config']['notice'] ?? '请重新办理'), 'by' => 'system', 'at' => now()->toDateTimeString()], $actor);
    }

    /** 退回后进入目标节点（带黄条提示），返回 null（目标节点会自己继续） */
    private function enterReturned(object $inst, string $target, array $notice, array $actor): ?string
    {
        $this->event($inst, 'returned', $actor, null, ['target' => $target], $notice['reason'] ?? null);
        $this->emitAfter($inst, 'flow.returned', ['target_node_id' => $target, 'reason' => $notice['reason'] ?? null], (string) DB::table('pf_node_runs')->where('instance_id', $inst->id)->max('id'));
        $this->run($inst, $target, $notice, $actor);

        return null;
    }

    private function enterAction(object $inst, object $run, array $node, array $actor): ?string
    {
        try {
            DB::transaction(fn () => app(ActionRunner::class)->run($inst, $run, $node, $this));
        } catch (\Throwable $e) {
            return $this->failRun($inst, $run, '自动动作失败：'.$e->getMessage(), $actor);
        }
        $this->setVars($inst, ['action.'.$node['id'].'.ok' => true]);

        return $this->autoNext($inst, $run, $node, 'next', ['ok' => true], $actor);
    }

    private function enterNotify(object $inst, object $run, array $node, array $actor): ?string
    {
        $c = $node['config'];
        $to = app(ActionRunner::class)->recipients($inst, (array) ($c['to'] ?? ['applicant']));
        $vars = ['title' => (string) ($c['title'] ?? $node['name']), 'content' => (string) ($c['content'] ?? ''), 'instance_no' => $inst->instance_no, 'link' => 'partner-join?no='.$inst->instance_no];
        $channels = (array) ($c['channels'] ?? ['inbox']);
        $this->afterCommit(fn () => $this->core->notify('flow.notify', $to, $vars, $channels));

        return $this->autoNext($inst, $run, $node, 'next', ['to' => $to, 'channels' => $channels], $actor);
    }

    /** 自动节点失败：节点 failed，实例挂起并告警，等平台「重试动作」 */
    public function failRun(object $inst, object $run, string $error, array $actor): ?string
    {
        DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'failed', 'error' => mb_substr($error, 0, 500), 'updated_at' => now()]);
        $this->updateInstance($inst, ['waiting_for' => 'retry', 'current_actor' => 'P']);
        $this->suspend($inst, $error, $actor);

        return null;
    }

    public function suspend(object $inst, string $reason, array $actor): void
    {
        if ($inst->status === 'suspended' || in_array($inst->status, self::TERMINAL, true)) {
            return;
        }
        $from = $inst->status;
        $this->setVars($inst, ['__prev_status' => $from]);
        $this->updateInstance($inst, ['status' => 'suspended']);
        $this->timers->pauseInstance($inst->id);
        $this->event($inst, 'suspended', $actor, null, [], $reason, $from, 'suspended');
        $this->emitAfter($inst, 'flow.suspended', ['reason' => $reason], (string) $inst->rev);
        Log::warning('partner.flow.suspended', ['instance' => $inst->instance_no, 'reason' => $reason]);
    }

    public function resume(object $inst, array $actor, ?string $reason = null): void
    {
        if ($inst->status !== 'suspended') {
            throw FlowException::state((string) $inst->status, ['suspended']);
        }
        $prev = (string) ($this->vars($inst)['__prev_status'] ?? 'running');
        $this->setVars($inst, ['__prev_status' => null]);
        $this->updateInstance($inst, ['status' => $prev === 'draft' ? 'draft' : 'running']);
        $this->timers->resumeInstance($inst->id);
        $this->event($inst, 'resumed', $actor, null, [], $reason, 'suspended', $inst->status);
    }

    /**
     * 完成一个等待中的节点运行，按出口往下走（企业提交、审核汇聚、缴费到账、等待到期等都走这里）。
     * 调用方必须已在 tx() 里锁住实例。
     */
    public function complete(object $inst, int $runId, string $port, array $data, array $actor, array $varsSet = []): void
    {
        $run = DB::table('pf_node_runs')->where('id', $runId)->first();
        if ($run === null || ! in_array($run->status, ['active', 'waiting', 'failed'], true)) {
            throw FlowException::state((string) ($run->status ?? 'missing'), ['active', 'waiting'], '这个节点已经办理过了');
        }
        if (in_array($inst->status, self::TERMINAL, true) || $inst->status === 'suspended') {
            throw FlowException::state((string) $inst->status, ['draft', 'running']);
        }
        $node = $this->node($inst, $run->node_id);
        DB::table('pf_node_runs')->where('id', $runId)->update([
            'status' => 'completed', 'result' => $port, 'data' => J::enc($data), 'draft' => null, 'finished_at' => now(),
            'rev' => (int) $run->rev + 1, 'updated_at' => now(),
        ]);
        $this->timers->cancelRun($runId);
        $this->afterCommit(fn () => $this->core->resolveTodo('flow-run:'.$runId));
        if ($varsSet !== []) {
            $this->setVars($inst, $varsSet);
        }
        if ($inst->status === 'draft' && $node['actor'] === 'E') {
            $this->updateInstance($inst, ['status' => 'running', 'submitted_at' => now()]);
            $this->timers->cancelInstance($inst->id, ['draft_expire']);
            $this->event($inst, 'submitted', $actor, $runId, [], null, 'draft', 'running');
            $this->emitAfter($inst, 'flow.submitted');
        }
        $this->event($inst, 'node_completed', $actor, $runId, ['node_id' => $run->node_id, 'port' => $port]);
        // 退回时选了「直接回到退回发起节点」（resumeMode=current）
        $vars = $this->vars($inst);
        if (! empty($vars['__resume']) && ($vars['__resume']['target'] ?? '') === $run->node_id) {
            $back = (string) $vars['__resume']['from'];
            $this->setVars($inst, ['__resume' => null]);
            $this->run($inst, $back, null, $actor);

            return;
        }
        if (in_array($port, $node['back'] ?? [], true)) {
            $to = $node['outs'][$port];
            $this->supersedeFrom($inst, $to, $runId);
            $this->enterReturned($inst, $to, ['type' => 'return', 'reason' => '请重新办理', 'by' => $actor['type'], 'at' => now()->toDateTimeString()], $actor);

            return;
        }
        $this->run($inst, $this->target($inst, $node, $port), null, $actor);
    }

    /**
     * 退回到前序节点（P2 §4.4）：目标节点最近一次运行之后的已完成运行全部标 superseded（数据保留），
     * 在目标节点新建运行（预填上次数据），后续节点重新走。
     */
    public function returnTo(object $inst, int $fromRunId, string $target, string $reason, array $actor, string $resumeMode = 'restart'): void
    {
        $c = $this->compiled($inst);
        if (! isset($c['nodes'][$target])) {
            throw FlowException::invalid(['target_node_id' => ['退回目标不存在']]);
        }
        $from = DB::table('pf_node_runs')->where('id', $fromRunId)->first();
        $this->supersedeFrom($inst, $target, $fromRunId);
        if ($resumeMode === 'current' && $from !== null) {
            $this->setVars($inst, ['__resume' => ['target' => $target, 'from' => $from->node_id]]);
        }
        $by = $actor['type'] === 'platform' ? '平台审核' : '系统';
        $this->enterReturned($inst, $target, ['type' => 'return', 'reason' => $reason, 'by' => $by, 'at' => now()->toDateTimeString()], $actor);
    }

    private function supersedeFrom(object $inst, string $target, int $exceptRunId): void
    {
        $lastTarget = DB::table('pf_node_runs')->where('instance_id', $inst->id)->where('node_id', $target)->orderByDesc('id')->value('id');
        $q = DB::table('pf_node_runs')->where('instance_id', $inst->id)->where('id', '!=', $exceptRunId);
        if ($lastTarget !== null) {
            $q->where('id', '>=', $lastTarget);
        }
        // 仍在办理中的（比如平台退回时企业节点）也一并作废
        foreach ((clone $q)->whereIn('status', ['active', 'waiting'])->pluck('id') as $rid) {
            $this->cancelRunSideEffects((int) $rid);
        }
        $q->whereIn('status', ['completed', 'active', 'waiting', 'timed_out'])->update(['status' => 'superseded', 'updated_at' => now()]);
    }

    /** 作废进行中的节点运行：定时器、审核任务、待办 */
    public function cancelRunSideEffects(int $runId): void
    {
        $this->timers->cancelRun($runId);
        DB::table('pf_tasks')->where('node_run_id', $runId)->whereIn('status', ['pending', 'waiting'])->update(['status' => 'cancelled', 'updated_at' => now()]);
        $this->afterCommit(fn () => $this->core->resolveTodo('flow-run:'.$runId));
        foreach (DB::table('pf_tasks')->where('node_run_id', $runId)->pluck('id') as $tid) {
            $this->afterCommit(fn () => $this->core->resolveTodo('flow-task:'.$tid));
        }
    }

    // =====================================================================
    // 结束
    // =====================================================================

    private function endPass(object $inst, object $run, array $node, array $actor): ?string
    {
        $err = app(EndEffects::class)->apply($inst, $node, $this);
        if ($err !== null) {
            // 终态效果失败：保持 running，结束节点 failed，告警，等人工重试（P2 §4.2）
            DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'failed', 'error' => mb_substr($err, 0, 500), 'updated_at' => now()]);
            $this->updateInstance($inst, ['waiting_for' => 'retry', 'current_actor' => 'P']);
            $this->event($inst, 'end_effect_failed', $actor, $run->id, [], $err);
            Log::error('partner.flow.end_effect_failed', ['instance' => $inst->instance_no, 'error' => $err]);

            return null;
        }
        DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'completed', 'result' => 'pass', 'finished_at' => now(), 'updated_at' => now()]);
        $this->finish($inst, 'approved', (string) ($node['config']['message'] ?? '申请已通过'), $actor);

        return null;
    }

    private function endReject(object $inst, object $run, array $node, array $actor): ?string
    {
        DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'completed', 'result' => 'reject', 'finished_at' => now(), 'updated_at' => now()]);
        $this->finish($inst, 'rejected', (string) ($node['config']['message'] ?? '申请未通过'), $actor, $node['config']['cooldown_days'] ?? null);

        return null;
    }

    /** 进入终态：清理定时器、任务、在办节点；失败类终态按退款策略退款；发事件 */
    public function finish(object $inst, string $status, string $reason, array $actor, mixed $cooldownDays = null): void
    {
        $from = $inst->status;
        $upd = [
            'status' => $status, 'ended_at' => now(), 'end_reason' => mb_substr($reason, 0, 255), 'active_key' => null, 'tier_key' => null,
            'waiting_for' => null, 'current_actor' => null,
        ];
        if ($status === 'rejected') {
            $days = $cooldownDays !== null && $cooldownDays !== '' ? (int) $cooldownDays
                : (int) (J::dec($inst->threshold_snapshot)['reapply_cooldown_days'] ?? 30);
            $upd['cooldown_until'] = $days > 0 ? now()->addDays($days) : null;
        }
        foreach (DB::table('pf_node_runs')->where('instance_id', $inst->id)->whereIn('status', ['active', 'waiting', 'failed'])->pluck('id') as $rid) {
            $this->cancelRunSideEffects((int) $rid);
        }
        DB::table('pf_node_runs')->where('instance_id', $inst->id)->whereIn('status', ['active', 'waiting', 'failed'])->update(['status' => 'cancelled', 'updated_at' => now()]);
        $this->timers->cancelInstance($inst->id);
        $this->updateInstance($inst, $upd);
        $this->event($inst, 'ended', $actor, null, ['status' => $status], $reason, $from, $status);
        app(PaymentService::class)->settleOnEnd($inst, $status, $this);
        $this->emitAfter($inst, 'flow.'.$status, ['reason' => $reason, 'payments' => app(PaymentService::class)->summary($inst->id)]);
        $this->afterCommit(fn () => $this->endCoreSideEffects($inst, $status, $reason, $actor));
        $this->afterCommit(fn () => $this->core->notify('flow.'.$status, [['company_id' => (int) $inst->company_id, 'role' => 'SUPER_ADMIN']], [
            'instance_no' => $inst->instance_no, 'purpose' => NodeTypes::PURPOSES[$inst->purpose] ?? $inst->purpose, 'reason' => $reason, 'link' => 'partner-join?no='.$inst->instance_no,
        ], ['inbox']));
    }

    /**
     * 非通过结束时同步 A 的身份侧（只有 A 改身份状态）：
     *   入驻 / 加身份：驳回、终止、超时 → reject；撤回、草稿放弃 → withdraw（A 负责全额退回已付年费与保证金）
     *   升级：撤销 A 的变更单
     * 由 A 自己的事件（membership.withdrawn / rejected）触发的结束带 actor.type=core，不回调，避免循环。
     * 失败只记日志：A 侧可由平台在身份管理里处理，流程实例已是终态。
     */
    private function endCoreSideEffects(object $inst, string $status, string $reason, array $actor): void
    {
        if ($status === 'approved' || ($actor['type'] ?? '') === 'core' || empty($inst->membership_id)) {
            return;
        }
        try {
            if (in_array($inst->purpose, ['onboard', 'add_role'], true)) {
                $outcome = in_array($status, ['withdrawn', 'discarded'], true) ? 'WITHDRAWN' : 'REJECTED';
                $op = ($actor['type'] ?? '') === 'platform' && ! empty($actor['id']) ? (int) $actor['id'] : null;
                $this->core->endApplication((int) $inst->membership_id, $outcome, mb_substr($reason, 0, 200), $op);
            } elseif ($inst->purpose === 'upgrade' && ! empty($this->vars($inst)['apply.change_id'])) {
                $this->core->cancelChange((int) $inst->membership_id, isset($actor['id']) ? (int) $actor['id'] : null);
            }
        } catch (\Throwable $e) {
            Log::warning('partner.flow.core_end_failed', ['instance' => $inst->instance_no, 'status' => $status, 'error' => $e->getMessage()]);
        }
    }

    // =====================================================================
    // 企业办理
    // =====================================================================

    /** 企业暂存（form / upload / self_check） */
    public function saveDraft(object $instRow, int $runId, array $data, int $rev, array $actor, ?string $clientId = null): array
    {
        return $this->tx(function () use ($instRow, $runId, $data, $rev, $actor, $clientId) {
            $inst = $this->lock($instRow->id);
            $run = $this->openEnterpriseRun($inst, $runId, null);
            if (! in_array($run->node_type, ['form', 'upload', 'self_check'], true)) {
                throw FlowException::state($run->node_type, ['form', 'upload', 'self_check'], '这个节点不能暂存');
            }
            unset($data[self::DRAFT_META]);
            $old = J::dec($run->draft);
            $meta = (array) ($old[self::DRAFT_META] ?? []);
            unset($old[self::DRAFT_META]);
            // 内容和已存的一样：不改版本号。自动保存会反复来；断网重发时上一次可能已经存进去了
            if ($run->draft !== null && self::canon($old) === self::canon($data)) {
                return ['run_id' => $runId, 'rev' => (int) $run->rev, 'saved_at' => $meta['at'] ?? null];
            }
            // 版本号对不上就拒绝，不覆盖别人的。只有一种例外：现存的草稿就是同一个页面自己存的（它没收到上次的回包）
            $own = $clientId !== null && $clientId !== '' && hash_equals((string) ($meta['client'] ?? ''), $clientId) && (int) ($meta['by'] ?? 0) === (int) ($actor['id'] ?? 0);
            if (! $own) {
                $this->assertRev($run, $rev);
            }
            $at = now()->toDateTimeString();
            $data[self::DRAFT_META] = ['at' => $at, 'by' => $actor['id'] ?? null, 'client' => $clientId];
            DB::table('pf_node_runs')->where('id', $runId)->update(['draft' => J::enc($data), 'rev' => (int) $run->rev + 1, 'updated_at' => now()]);
            // 自动保存几秒一次：同一个人连续存只记第一条，换人才再记
            $last = DB::table('pf_events')->where('instance_id', $inst->id)->orderByDesc('id')->first(['event_type', 'node_run_id', 'actor_id']);
            if ($last === null || $last->event_type !== 'draft_saved' || (int) $last->node_run_id !== $runId || (int) $last->actor_id !== (int) ($actor['id'] ?? 0)) {
                $this->event($inst, 'draft_saved', $actor, $runId);
            }

            return ['run_id' => $runId, 'rev' => (int) $run->rev + 1, 'saved_at' => $at];
        });
    }

    /** 草稿里记「谁、什么时候、哪个页面存的」；只在服务端用，给页面前由 InstancePresenter 去掉 */
    public const DRAFT_META = '_meta';

    /** 严格比较用：键排好序再转文本（"01" 和 "1"、空和 0 都算不同） */
    private static function canon(array $a): string
    {
        $sort = static function (array $x) use (&$sort): array {
            array_is_list($x) || ksort($x);

            return array_map(static fn ($v) => is_array($v) ? $sort($v) : $v, $x);
        };

        return (string) J::enc($sort($a));
    }

    private function assertRev(object $run, int $rev): void
    {
        if ((int) $run->rev !== $rev) {
            $meta = (array) (J::dec($run->draft)[self::DRAFT_META] ?? []);
            throw FlowException::state('STALE_REV', ['rev='.$run->rev], '这个节点已被其他人更新，请刷新后再提交', ['current_rev' => (int) $run->rev, 'saved_at' => $meta['at'] ?? null]);
        }
    }

    /** 企业提交节点（P2 §7.1 submit）：带 rev 乐观锁 */
    public function submit(object $instRow, int $runId, array $data, int $rev, array $actor): void
    {
        $this->tx(function () use ($instRow, $runId, $data, $rev, $actor): void {
            $inst = $this->lock($instRow->id);
            $run = $this->openEnterpriseRun($inst, $runId, $rev);
            $node = $this->node($inst, $run->node_id);
            [$clean, $vars] = match ($node['type']) {
                'form' => $this->checkForm($node, $data),
                'upload' => $this->checkUpload($node, $data),
                'self_check' => $this->checkSelfCheck($node, $run, $data),
                default => throw FlowException::state($node['type'], ['form', 'upload', 'self_check'], '这个节点不能直接提交'),
            };
            $clean['_submitted_by'] = $actor['id'] ?? null;
            $this->complete($inst, $runId, 'next', $clean, $actor, $vars);
        });
    }

    /** 校验节点运行可由企业办理，并核对 rev */
    public function openEnterpriseRun(object $inst, int $runId, ?int $rev): object
    {
        if (! in_array($inst->status, ['draft', 'running'], true)) {
            throw FlowException::state((string) $inst->status, ['draft', 'running'], '申请当前状态不能办理');
        }
        $run = DB::table('pf_node_runs')->where('id', $runId)->where('instance_id', $inst->id)->first();
        if ($run === null) {
            throw FlowException::notFound('节点不存在');
        }
        if ($run->actor !== 'E' || ! in_array($run->status, ['active', 'waiting'], true)) {
            throw FlowException::state((string) $run->status, ['waiting'], '这个节点现在不需要企业办理');
        }
        if ($rev !== null) {
            $this->assertRev($run, $rev);
        }

        return $run;
    }

    private function fields(array $node): array
    {
        return (array) ($node['config']['fields'] ?? []);
    }

    private function checkForm(array $node, array $data): array
    {
        [$clean, $errs] = FormSchema::validateData($this->fields($node), (array) ($data['values'] ?? $data));
        if ($errs !== []) {
            throw FlowException::invalid($errs, '表单填写不完整或格式不对');
        }
        $vars = [];
        foreach ($clean as $k => $v) {
            $vars['form.'.$node['id'].'.'.$k] = $v;
        }

        return [['values' => $clean], $vars];
    }

    private function checkUpload(array $node, array $data): array
    {
        $slots = (array) ($node['config']['slots'] ?? []);
        $in = (array) ($data['slots'] ?? []);
        $errs = [];
        $clean = [];
        $vars = [];
        foreach ($slots as $s) {
            $key = (string) ($s['key'] ?? '');
            $files = array_values(array_filter((array) ($in[$key] ?? []), static fn ($f) => is_array($f) && ! empty($f['id'])));
            $files = array_map(static fn ($f) => array_intersect_key($f, array_flip(['id', 'name', 'size', 'type'])), $files);
            if ($files === [] && ! empty($s['required'])) {
                $errs[$key][] = ($s['name'] ?? $key).'必须上传';
            }
            if (count($files) > 1 && empty($s['multiple'])) {
                $errs[$key][] = ($s['name'] ?? $key).'只能上传一个文件';
            }
            $clean[$key] = $files;
            $vars['file.'.$node['id'].'.'.$key] = array_column($files, 'id');
        }
        if ($errs !== []) {
            throw FlowException::invalid($errs, '文件没有上传完整');
        }

        return [['slots' => $clean], $vars];
    }

    private function checkSelfCheck(array $node, object $run, array $data): array
    {
        $c = $node['config'];
        $checked = array_map('strval', (array) ($data['checked'] ?? []));
        $errs = [];
        foreach ((array) ($c['items'] ?? []) as $it) {
            if (! empty($it['required']) && ! in_array((string) $it['key'], $checked, true)) {
                $errs[(string) $it['key']][] = '请确认：'.($it['text'] ?? $it['key']);
            }
        }
        if (! empty($c['agreement'])) {
            if (empty($data['agreement_accepted'])) {
                $errs['agreement'][] = '请阅读并同意协议';
            }
            $min = (int) ($c['agreement']['min_read_seconds'] ?? 0);
            // 阅读计时以服务端节点进入时间为下限，防止前端伪造
            if ($min > 0 && strtotime((string) $run->entered_at) + $min > time()) {
                $errs['agreement'][] = "协议至少阅读 {$min} 秒";
            }
        }
        if ($errs !== []) {
            throw FlowException::invalid($errs, '还有检查项没有确认');
        }
        $allOk = true;
        foreach ((array) ($c['items'] ?? []) as $it) {
            $allOk = $allOk && in_array((string) $it['key'], $checked, true);
        }

        $clean = ['checked' => $checked, 'notes' => (array) ($data['notes'] ?? []), 'agreement_accepted' => (bool) ($data['agreement_accepted'] ?? false)];
        if (! empty($c['agreement'])) {
            $clean['agreement_record'] = self::agreementRecord((array) $c['agreement']);
        }

        return [$clean, ['check.'.$node['id'].'.all_ok' => $allOk]];
    }

    /** 企业看得到的协议是哪种：content 页面里的正文 / url 外部链接 / none 平台还没提供。编辑器留下的空标签不算正文 */
    public static function agreementSource(array $agreement): string
    {
        $html = (string) ($agreement['content'] ?? '');
        $text = preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', html_entity_decode(strip_tags($html, '<img>'), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return $text !== '' && $text !== null ? 'content' : (trim((string) ($agreement['url'] ?? '')) !== '' ? 'url' : 'none');
    }

    /** 随提交记下同意时协议是什么样（只由服务端写，不收页面传来的）。needs_reconfirm：当时没有正文，补上后要重新确认 */
    private static function agreementRecord(array $agreement): array
    {
        $source = self::agreementSource($agreement);

        return [
            'title' => (string) ($agreement['title'] ?? ''), 'source' => $source, 'needs_reconfirm' => $source === 'none',
            'content_sha256' => $source === 'content' ? hash('sha256', (string) $agreement['content']) : null,
            'url' => $source === 'url' ? trim((string) $agreement['url']) : null,
            'accepted_at' => now()->toDateTimeString(),
        ];
    }

    /** 企业撤回（P2 §4.6） */
    public function withdraw(object $instRow, array $actor, ?string $reason): object
    {
        return $this->tx(function () use ($instRow, $actor, $reason) {
            $inst = $this->lock($instRow->id);
            if (! in_array($inst->status, ['draft', 'running', 'suspended'], true)) {
                throw FlowException::state((string) $inst->status, ['draft', 'running']);
            }
            $rule = (string) ($this->compiled($inst)['settings']['withdraw_rule'] ?? 'before_payment');
            $hasReview = DB::table('pf_node_runs')->where('instance_id', $inst->id)->where('node_type', 'review')->exists();
            $hasPaid = DB::table('pf_payments')->where('instance_id', $inst->id)->where('status', 'PAID')->exists();
            $ok = $inst->status === 'draft' || match ($rule) {
                'none' => false,
                'before_first_review' => ! $hasReview,
                'before_payment' => ! $hasPaid,
                default => true,
            };
            if (! $ok) {
                throw FlowException::state('WITHDRAW_FORBIDDEN', [$rule], $rule === 'before_payment' ? '已缴费的申请不能自行撤回，请联系平台' : '当前阶段不能撤回');
            }
            $this->finish($inst, 'withdrawn', $reason ?? '申请人撤回', $actor);

            return $inst;
        });
    }
}
