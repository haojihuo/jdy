<?php

namespace App\Modules\Flow\Runtime;

use App\Modules\Core\Services\DualReview;
use App\Modules\Flow\Support\FlowException;
use App\Modules\Flow\Support\J;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 平台人工干预（P2 §4.7）。全部要填原因、写事件。
 * 双人复核（12 §3 总控补的漏洞 + Q13）：强制终止、强制通过、跳过缴费 / 考试节点 → 先生成待复核单，另一位平台管理员通过后才执行；
 * 发起人与复核人相同返回 409 DUAL_REVIEW_REQUIRED。
 */
class Interventions
{
    public const OPS = ['skip', 'suspend', 'resume', 'terminate', 'force_pass', 'return_to', 'fix_data', 'retry_action', 'remind', 'release'];

    public function __construct(private readonly Timers $timers) {}

    private function engine(): Engine
    {
        return app(Engine::class);
    }

    public function needsDual(object $inst, string $op): bool
    {
        if (in_array($op, ['terminate', 'force_pass'], true)) {
            return true;
        }
        if ($op === 'skip') {
            $run = $inst->current_run_id ? DB::table('pf_node_runs')->where('id', $inst->current_run_id)->first() : null;

            return $run !== null && in_array($run->node_type, ['payment', 'exam'], true);
        }

        return false;
    }

    /** @return array{intervention_id:int, status:string, result?:mixed} */
    public function request(object $inst, string $op, array $params, string $reason, array $actor): array
    {
        if (! in_array($op, self::OPS, true)) {
            throw FlowException::invalid(['op' => ['不支持的操作']]);
        }
        if (trim($reason) === '') {
            throw FlowException::invalid(['reason' => ['请填写原因']]);
        }
        $dual = $this->needsDual($inst, $op);
        if ($dual) {
            self::staff(static fn () => DualReview::assertStaff((int) $actor['id']));
        }
        $id = (int) DB::table('pf_interventions')->insertGetId([
            'instance_id' => $inst->id, 'op' => $op, 'params' => J::enc($params), 'reason' => mb_substr($reason, 0, 500),
            'requested_by' => (int) $actor['id'], 'status' => 'PENDING', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->engine()->event($inst, 'intervention_requested', $actor, null, ['intervention_id' => $id, 'op' => $op, 'dual' => $dual], $reason);
        if ($dual) {
            return ['intervention_id' => $id, 'status' => 'PENDING', 'dual_review' => true];
        }
        $res = $this->execute($id, $actor);

        return ['intervention_id' => $id, 'status' => 'EXECUTED', 'dual_review' => false, 'result' => $res];
    }

    public function review(int $id, bool $approve, ?string $comment, array $actor): array
    {
        $iv = DB::table('pf_interventions')->where('id', $id)->first();
        if ($iv === null) {
            throw FlowException::notFound('复核单不存在');
        }
        if ($iv->status !== 'PENDING') {
            throw FlowException::state($iv->status, ['PENDING'], '复核单已处理');
        }
        if (DualReview::samePerson((int) $iv->requested_by, (int) $actor['id'])) {
            throw FlowException::dualReview();
        }
        if ($approve) { // 驳回不要求登记：查不到身份的旧单子靠驳回收尾
            self::staff(static fn () => DualReview::assertTwoPeople((int) $iv->requested_by, (int) $actor['id']));
        }
        if (! $approve) {
            DB::table('pf_interventions')->where('id', $id)->where('status', 'PENDING')->update(['status' => 'REJECTED', 'reviewed_by' => $actor['id'], 'reviewed_at' => now(), 'review_comment' => $comment, 'updated_at' => now()]);
            $inst = DB::table('pf_instances')->where('id', $iv->instance_id)->first();
            $this->engine()->event($inst, 'intervention_rejected', $actor, null, ['intervention_id' => $id], $comment);

            return ['intervention_id' => $id, 'status' => 'REJECTED'];
        }
        DB::table('pf_interventions')->where('id', $id)->update(['reviewed_by' => $actor['id'], 'reviewed_at' => now(), 'review_comment' => $comment, 'updated_at' => now()]);
        $res = $this->execute($id, $actor);

        return ['intervention_id' => $id, 'status' => 'EXECUTED', 'result' => $res];
    }

    /** 把公共双审判断抛的错换成本模块的错误类型 */
    private static function staff(callable $check): void
    {
        try {
            $check();
        } catch (PartnerException $e) {
            throw new FlowException($e->errorCode, $e->getMessage(), $e->status);
        }
    }

    private function execute(int $id, array $actor): mixed
    {
        $e = $this->engine();
        try {
            $res = $e->tx(function () use ($id, $actor, $e) {
                $iv = DB::table('pf_interventions')->where('id', $id)->lockForUpdate()->first();
                if ($iv->status !== 'PENDING') {
                    throw FlowException::state($iv->status, ['PENDING'], '复核单已处理');
                }
                $inst = $e->lock((int) $iv->instance_id);
                $p = J::dec($iv->params);
                $res = $this->apply($inst, (string) $iv->op, $p, (string) $iv->reason, $actor + ['requested_by' => (int) $iv->requested_by]);
                DB::table('pf_interventions')->where('id', $id)->update(['status' => 'EXECUTED', 'result' => J::enc($res), 'updated_at' => now()]);
                $e->event($inst, 'intervention_executed', $actor, null, ['intervention_id' => $id, 'op' => $iv->op, 'requested_by' => (int) $iv->requested_by], $iv->reason);

                return $res;
            });
        } catch (FlowException $ex) {
            DB::table('pf_interventions')->where('id', $id)->where('status', 'PENDING')->update(['status' => 'FAILED', 'result' => J::enc(['code' => $ex->errorCode, 'message' => $ex->getMessage()]), 'updated_at' => now()]);
            throw $ex;
        }

        return $res;
    }

    private function currentRun(object $inst): object
    {
        $run = $inst->current_run_id ? DB::table('pf_node_runs')->where('id', $inst->current_run_id)->first() : null;
        if ($run === null || ! in_array($run->status, Engine::OPEN_RUN, true)) {
            throw FlowException::state((string) ($run->status ?? 'none'), Engine::OPEN_RUN, '当前没有进行中的节点');
        }

        return $run;
    }

    private function apply(object $inst, string $op, array $p, string $reason, array $actor): mixed
    {
        $e = $this->engine();
        $alive = ! in_array($inst->status, Engine::TERMINAL, true);
        switch ($op) {
            case 'suspend':
                if (! in_array($inst->status, ['draft', 'running'], true)) {
                    throw FlowException::state((string) $inst->status, ['draft', 'running']);
                }
                $e->suspend($inst, $reason, $actor);

                return ['status' => 'suspended'];
            case 'resume':
                $e->resume($inst, $actor, $reason);

                return ['status' => $inst->status];
            case 'terminate':
                if (! $alive) {
                    throw FlowException::state((string) $inst->status, ['draft', 'running', 'suspended']);
                }
                $e->finish($inst, 'terminated', $reason, $actor);

                return ['status' => 'terminated'];
            case 'force_pass':
                if (! $alive) {
                    throw FlowException::state((string) $inst->status, ['draft', 'running', 'suspended']);
                }
                $this->ensureRunning($inst, $e, $actor);
                // 强制通过（双人）视同免缴未付费用
                $e->setVars($inst, ['pay.waived' => true, 'pay.waived_by' => (int) ($actor['id'] ?? 0)]);
                $end = null;
                foreach ($e->compiled($inst)['nodes'] as $nid => $n) {
                    if ($n['type'] === 'end_pass') {
                        $end = $nid;
                        break;
                    }
                }
                foreach (DB::table('pf_node_runs')->where('instance_id', $inst->id)->whereIn('status', Engine::OPEN_RUN)->pluck('id') as $rid) {
                    $e->cancelRunSideEffects((int) $rid);
                }
                DB::table('pf_node_runs')->where('instance_id', $inst->id)->whereIn('status', Engine::OPEN_RUN)->update(['status' => 'skipped', 'updated_at' => now()]);
                $e->run($inst, $end, null, $actor);

                return ['status' => DB::table('pf_instances')->where('id', $inst->id)->value('status')];
            case 'skip':
                $run = $this->currentRun($inst);
                $this->ensureRunning($inst, $e, $actor);
                $node = $e->node($inst, $run->node_id);
                $port = null;
                foreach (['next', 'pass', 'paid', 'default'] as $cand) {
                    if (isset($node['outs'][$cand])) {
                        $port = $cand;
                        break;
                    }
                }
                if ($port === null) {
                    throw FlowException::state($node['type'], [], '这个节点没有可跳过的默认出口');
                }
                $e->cancelRunSideEffects((int) $run->id);
                DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'skipped', 'result' => $port, 'finished_at' => now(), 'updated_at' => now()]);
                $e->event($inst, 'node_skipped', $actor, (int) $run->id, ['port' => $port], $reason);
                if ($node['type'] === 'payment') {
                    // 双人审核通过的「免缴」：A 开通时凭 payment_waived 放行未付的年费（契约：B 负责双人）
                    $e->setVars($inst, ['pay.'.$node['id'].'.status' => 'WAIVED', 'pay.waived' => true, 'pay.waived_by' => (int) ($actor['id'] ?? 0)]);
                }
                $e->run($inst, $e->target($inst, $node, $port), null, $actor);

                return ['skipped_run_id' => (int) $run->id];
            case 'return_to':
                $target = (string) ($p['target_node_id'] ?? '');
                $walked = DB::table('pf_node_runs')->where('instance_id', $inst->id)->whereIn('status', ['completed', 'superseded'])->pluck('node_id')->all();
                if (! in_array($target, $walked, true)) {
                    throw FlowException::invalid(['target_node_id' => ['只能退回到已经走过的节点']]);
                }
                $this->ensureRunning($inst, $e, $actor);
                $run = $inst->current_run_id ? DB::table('pf_node_runs')->where('id', $inst->current_run_id)->first() : null;
                if ($run !== null && in_array($run->status, Engine::OPEN_RUN, true)) {
                    $e->cancelRunSideEffects((int) $run->id);
                    DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'superseded', 'updated_at' => now()]);
                }
                $e->returnTo($inst, (int) ($run->id ?? 0), $target, $reason, $actor);

                return ['target_node_id' => $target];
            case 'fix_data':
                $runId = (int) ($p['run_id'] ?? 0);
                $run = DB::table('pf_node_runs')->where('id', $runId)->where('instance_id', $inst->id)->first();
                if ($run === null) {
                    throw FlowException::notFound('节点运行不存在');
                }
                $before = J::dec($run->data);
                $after = $before;
                $vars = [];
                // 键：values（原定）或 data / data.values（C 包前端传 data）
                $vals = $p['values'] ?? (is_array($p['data'] ?? null) ? ($p['data']['values'] ?? $p['data']) : []);
                foreach ((array) $vals as $k => $v) {
                    $after['values'][$k] = $v;
                    if ($run->node_type === 'form') {
                        $vars['form.'.$run->node_id.'.'.$k] = $v;
                    }
                }
                DB::table('pf_node_runs')->where('id', $runId)->update(['data' => J::enc($after), 'rev' => (int) $run->rev + 1, 'updated_at' => now()]);
                if ($vars !== []) {
                    $e->setVars($inst, $vars);
                }
                $e->event($inst, 'data_fixed', $actor, $runId, ['before' => $before['values'] ?? $before, 'after' => $after['values'] ?? $after], $reason);

                return ['run_id' => $runId];
            case 'retry_action':
                $run = $this->currentRun($inst);
                if ($run->status !== 'failed') {
                    throw FlowException::state($run->status, ['failed'], '只有失败的节点可以重试');
                }
                if ($inst->status === 'suspended') {
                    $e->resume($inst, $actor, $reason);
                }
                DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'superseded', 'updated_at' => now()]);
                // 重新进入同一节点（访问次数 +1）
                $e->run($inst, $run->node_id, null, $actor);

                return ['status' => DB::table('pf_instances')->where('id', $inst->id)->value('status')];
            case 'release':
                $run = $this->currentRun($inst);
                if ($run->node_type !== 'wait') {
                    throw FlowException::state($run->node_type, ['wait'], '只有等待节点可以手动放行');
                }
                $this->ensureRunning($inst, $e, $actor);
                $e->setVars($inst, ['wait.'.$run->node_id.'.reason' => 'manual.release']);
                $e->complete($inst, (int) $run->id, 'next', ['released_by' => $actor['id'], 'reason' => $reason], $actor);

                return ['released_run_id' => (int) $run->id];
            case 'remind':
                $run = $this->currentRun($inst);
                $core = $e->core;
                if ($run->actor === 'E') {
                    $e->afterCommit(fn () => $core->notify('flow.remind', [['company_id' => (int) $inst->company_id, 'role' => 'SUPER_ADMIN']], ['instance_no' => $inst->instance_no, 'node' => $run->node_name, 'reason' => $reason, 'link' => 'partner-join?no='.$inst->instance_no], ['inbox', 'sms']));
                } else {
                    $to = DB::table('pf_tasks')->where('node_run_id', $run->id)->where('status', 'pending')->whereNotNull('claimed_by')->pluck('claimed_by')->map(fn ($u) => ['company_id' => Engine::platformCompanyId(), 'user_id' => (int) $u])->all();
                    $e->afterCommit(fn () => $core->notify('flow.remind', $to, ['instance_no' => $inst->instance_no, 'node' => $run->node_name, 'reason' => $reason, 'link' => 'platform-manage_partner-reviews?instance='.$inst->instance_no], ['inbox']));
                }

                return ['reminded' => true];
        }

        return null;
    }

    /** 挂起中的实例做推进类操作前先恢复 */
    private function ensureRunning(object $inst, Engine $e, array $actor): void
    {
        if ($inst->status === 'suspended') {
            $e->resume($inst, $actor, '平台干预前自动恢复');
        }
    }
}
