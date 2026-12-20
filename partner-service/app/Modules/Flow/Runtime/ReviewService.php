<?php

namespace App\Modules\Flow\Runtime;

use App\Modules\Flow\Definition\FormSchema;
use App\Modules\Flow\Support\FlowException;
use App\Modules\Flow\Support\J;
use Illuminate\Support\Facades\DB;

/**
 * 平台审核节点与审核任务（P2 §4.3、§4.8）。
 *   方式：any 或签（一人通过即过，一人驳回即驳回；可配 or_reject_all = 全部驳回才驳回）
 *         all 会签（全部通过才过，任一驳回即驳回）
 *         order 依次（按序激活）
 *   岗位任务先认领后办理（防止两人同时审同一单），认领超 2 小时未办自动释放。
 */
class ReviewService
{
    public const CLAIM_HOURS = 2;

    public function __construct(private readonly Timers $timers) {}

    private function engine(): Engine
    {
        return app(Engine::class);
    }

    /** 进入审核节点：建任务，等待 */
    public function enter(object $inst, object $run, array $node): ?string
    {
        $e = $this->engine();
        $c = $node['config'];
        $mode = (string) ($c['mode'] ?? 'any');
        $sla = (float) ($c['sla_hours'] ?? 48);
        $due = now()->addMinutes((int) round($sla * 60));
        $assignees = [];
        if (! empty($c['post_code'])) {
            $post = DB::table('pf_review_posts')->where('code', (string) $c['post_code'])->first();
            if ($post === null) {
                $e->failRun($inst, $run, '审核岗位不存在：'.$c['post_code'], ['type' => 'system']);

                return null;
            }
            $n = $mode === 'any' ? 1 : max(1, (int) ($c['sign_count'] ?? 1));
            for ($i = 0; $i < $n; $i++) {
                $assignees[] = ['post', (int) $post->id];
            }
        } else {
            foreach (array_values(array_unique(array_map('intval', (array) ($c['user_ids'] ?? [])))) as $uid) {
                $assignees[] = ['user', $uid];
            }
        }
        if ($assignees === []) {
            $e->failRun($inst, $run, '审核节点没有审核人', ['type' => 'system']);

            return null;
        }
        foreach ($assignees as $i => [$type, $id]) {
            $status = $mode === 'order' && $i > 0 ? 'waiting' : 'pending';
            $tid = (int) DB::table('pf_tasks')->insertGetId([
                'instance_id' => $inst->id, 'node_run_id' => $run->id, 'assignee_type' => $type, 'assignee_id' => $id,
                'claimed_by' => $type === 'user' ? $id : null, 'claimed_at' => $type === 'user' ? now() : null,
                'seq' => $mode === 'order' ? $i + 1 : 1, 'sign_mode' => $mode, 'status' => $status, 'due_at' => $due,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($status === 'pending') {
                $this->todo($inst, $node, $tid, $type, $id, $due);
            }
        }
        DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'waiting', 'due_at' => $due, 'updated_at' => now()]);
        $e->updateInstance($inst, ['waiting_for' => 'review']);
        if ($sla > 4) {
            $this->timers->add($inst->id, $run->id, 'remind', $due->copy()->subHours(min(24, (int) floor($sla / 2))), ['who' => 'platform']);
        }
        $this->timers->add($inst->id, $run->id, 'timeout', $due, ['who' => 'platform', 'reminds' => 0]);

        return null;
    }

    private function todo(object $inst, array $node, int $taskId, string $type, int $id, $due): void
    {
        $pc = Engine::platformCompanyId();
        $title = '伙伴申请待审核：'.$node['name'].'（'.$inst->instance_no.'）';
        $link = 'platform-manage_partner-reviews?task='.$taskId;
        $users = $type === 'user' ? [$id] : DB::table('pf_review_post_members')->where('post_id', $id)->pluck('user_id')->map(fn ($v) => (int) $v)->all();
        $core = $this->engine()->core;
        foreach ($users as $uid) {
            $this->engine()->afterCommit(fn () => $core->todo('flow_review', $pc, $uid, $title, $link, $due->toDateTimeString(), 'flow-task:'.$taskId));
        }
    }

    public function isPostMember(int $postId, int $userId): bool
    {
        return DB::table('pf_review_post_members')->where('post_id', $postId)->where('user_id', $userId)->exists();
    }

    // ---------------- 认领 ----------------

    public function claim(int $taskId, int $userId): object
    {
        return $this->engine()->tx(function () use ($taskId, $userId) {
            $t = DB::table('pf_tasks')->where('id', $taskId)->lockForUpdate()->first();
            if ($t === null) {
                throw FlowException::notFound('任务不存在');
            }
            if ($t->status !== 'pending') {
                throw FlowException::state($t->status, ['pending'], '任务已处理');
            }
            if ($t->assignee_type === 'user') {
                if ((int) $t->assignee_id !== $userId) {
                    throw new FlowException('STAFF_FORBIDDEN', '这个任务不是派给你的', 403);
                }

                return $t;
            }
            if (! $this->isPostMember((int) $t->assignee_id, $userId)) {
                throw new FlowException('STAFF_FORBIDDEN', '你不是这个审核岗位的成员', 403);
            }
            if ($t->claimed_by !== null && (int) $t->claimed_by !== $userId) {
                throw FlowException::state('CLAIMED', [], '已被其他人认领', ['claimed_by' => (int) $t->claimed_by]);
            }
            // 会签：同一节点同一人只能认领一份
            $dup = DB::table('pf_tasks')->where('node_run_id', $t->node_run_id)->where('id', '!=', $t->id)->where('claimed_by', $userId)->whereIn('status', ['pending', 'done'])->exists();
            if ($dup) {
                throw FlowException::state('ALREADY_SIGNED', [], '会签时同一个人只能审一份');
            }
            DB::table('pf_tasks')->where('id', $taskId)->update(['claimed_by' => $userId, 'claimed_at' => now(), 'updated_at' => now()]);
            $this->timers->cancelTask($taskId, 'claim_release');
            $this->timers->add((int) $t->instance_id, null, 'claim_release', now()->addHours((int) config('partner.flow.claim_release_hours', self::CLAIM_HOURS)), ['claimed_by' => $userId], $taskId);
            $inst = DB::table('pf_instances')->where('id', $t->instance_id)->first();
            $this->engine()->event($inst, 'task_claimed', ['type' => 'platform', 'id' => $userId], (int) $t->node_run_id, ['task_id' => $taskId]);

            return DB::table('pf_tasks')->where('id', $taskId)->first();
        });
    }

    public function release(int $taskId, int $userId, bool $system = false): void
    {
        $this->engine()->tx(function () use ($taskId, $userId, $system): void {
            $t = DB::table('pf_tasks')->where('id', $taskId)->lockForUpdate()->first();
            if ($t === null || $t->status !== 'pending' || $t->assignee_type !== 'post' || $t->claimed_by === null) {
                return;
            }
            if (! $system && (int) $t->claimed_by !== $userId) {
                throw new FlowException('STAFF_FORBIDDEN', '只能释放自己认领的任务', 403);
            }
            DB::table('pf_tasks')->where('id', $taskId)->update(['claimed_by' => null, 'claimed_at' => null, 'updated_at' => now()]);
            $this->timers->cancelTask($taskId, 'claim_release');
        });
    }

    // ---------------- 办理 ----------------

    /**
     * @param  array{action:string, comment?:?string, data?:array, target_node_id?:?string, transfer_to?:?int, addsign_user_ids?:list<int>, addsign_mode?:string, resume_mode?:string, rev?:?int}  $in
     */
    public function act(int $taskId, array $in, array $actor): array
    {
        $e = $this->engine();

        return $e->tx(function () use ($taskId, $in, $actor, $e) {
            $t0 = DB::table('pf_tasks')->where('id', $taskId)->first();
            if ($t0 === null) {
                throw FlowException::notFound('任务不存在');
            }
            $inst = $e->lock((int) $t0->instance_id);
            $t = DB::table('pf_tasks')->where('id', $taskId)->lockForUpdate()->first();
            $uid = (int) $actor['id'];
            if ($t->status !== 'pending') {
                throw FlowException::state($t->status, ['pending'], '任务已处理');
            }
            if ((int) ($t->claimed_by ?? 0) !== $uid) {
                throw new FlowException('STAFF_FORBIDDEN', $t->assignee_type === 'post' ? '请先认领任务' : '这个任务不是派给你的', 403);
            }
            if ($inst->status !== 'running') {
                throw FlowException::state((string) $inst->status, ['running']);
            }
            $run = DB::table('pf_node_runs')->where('id', $t->node_run_id)->first();
            if ($run === null || ! in_array($run->status, ['waiting', 'active'], true)) {
                throw FlowException::state((string) ($run->status ?? 'missing'), ['waiting'], '节点已不在审核中');
            }
            if (isset($in['rev']) && $in['rev'] !== null && (int) $in['rev'] !== (int) $run->rev) {
                throw FlowException::state('STALE_REV', ['rev='.$run->rev], '申请已被更新，请刷新后再审', ['current_rev' => (int) $run->rev]);
            }
            $node = $e->node($inst, $run->node_id);
            $c = $node['config'];
            $action = (string) $in['action'];
            $buttons = (array) ($c['buttons'] ?? []);
            if (in_array($action, ['approve', 'reject', 'return', 'transfer', 'addsign'], true) && ($buttons[$action] ?? true) === false) {
                throw FlowException::state('BUTTON_DISABLED', [], '这个节点不允许此操作');
            }
            $comment = trim((string) ($in['comment'] ?? ''));
            if (($action !== 'approve' || ! empty($c['opinion_required'])) && $comment === '' && in_array($action, ['approve', 'reject', 'return'], true)) {
                throw FlowException::invalid(['comment' => ['请填写审核意见']]);
            }

            return match ($action) {
                'approve' => $this->approve($inst, $run, $node, $t, $comment, (array) ($in['data'] ?? []), $actor),
                'reject' => $this->reject($inst, $run, $node, $t, $comment, $actor),
                'return' => $this->returnBack($inst, $run, $node, $t, $comment, (string) ($in['target_node_id'] ?? ''), (string) ($in['resume_mode'] ?? 'restart'), $actor),
                'transfer' => $this->transfer($inst, $t, (int) ($in['transfer_to'] ?? 0), $comment, $actor),
                'addsign' => $this->addSign($inst, $node, $t, array_map('intval', (array) ($in['addsign_user_ids'] ?? [])), (string) ($in['addsign_mode'] ?? 'after'), $comment, $actor),
                default => throw FlowException::invalid(['action' => ['不支持的操作']]),
            };
        });
    }

    private function done(object $t, string $action, string $comment, array $data, array $actor): void
    {
        DB::table('pf_tasks')->where('id', $t->id)->update([
            'status' => 'done', 'action' => $action, 'comment' => $comment, 'data' => J::enc($data), 'acted_by' => $actor['id'], 'acted_at' => now(), 'updated_at' => now(),
        ]);
        $this->timers->cancelTask((int) $t->id);
        $core = $this->engine()->core;
        $this->engine()->afterCommit(fn () => $core->resolveTodo('flow-task:'.$t->id));
    }

    private function approve(object $inst, object $run, array $node, object $t, string $comment, array $data, array $actor): array
    {
        $e = $this->engine();
        [$clean, $errs] = FormSchema::validateData((array) ($node['config']['fields'] ?? []), $data);
        if ($errs !== []) {
            throw FlowException::invalid($errs, '审核字段填写不完整');
        }
        $this->done($t, 'approve', $comment, $clean, $actor);
        $e->event($inst, 'task_approved', $actor, (int) $run->id, ['task_id' => (int) $t->id], $comment);
        $mode = (string) $t->sign_mode;
        $open = DB::table('pf_tasks')->where('node_run_id', $run->id)->whereIn('status', ['pending', 'waiting'])->orderBy('seq')->orderBy('id')->get();
        if ($mode === 'order' && $open->isNotEmpty()) {
            $next = $open->first();
            DB::table('pf_tasks')->where('id', $next->id)->update(['status' => 'pending', 'updated_at' => now()]);
            $this->todo($inst, $node, (int) $next->id, $next->assignee_type, (int) $next->assignee_id, now()->addHours((int) ($node['config']['sla_hours'] ?? 48)));

            return ['task_id' => (int) $t->id, 'node_result' => null];
        }
        if ($mode === 'all' && $open->isNotEmpty()) {
            return ['task_id' => (int) $t->id, 'node_result' => null];
        }
        // 节点通过：或签时取消其余任务
        DB::table('pf_tasks')->where('node_run_id', $run->id)->whereIn('status', ['pending', 'waiting'])->update(['status' => 'cancelled', 'updated_at' => now()]);
        $this->completeNode($inst, $run, $node, 'pass', $actor);

        return ['task_id' => (int) $t->id, 'node_result' => 'pass'];
    }

    private function reject(object $inst, object $run, array $node, object $t, string $comment, array $actor): array
    {
        $e = $this->engine();
        $this->done($t, 'reject', $comment, [], $actor);
        $e->event($inst, 'task_rejected', $actor, (int) $run->id, ['task_id' => (int) $t->id], $comment);
        if ($t->sign_mode === 'any' && ! empty($node['config']['or_reject_all'])
            && DB::table('pf_tasks')->where('node_run_id', $run->id)->whereIn('status', ['pending', 'waiting'])->exists()) {
            return ['task_id' => (int) $t->id, 'node_result' => null];
        }
        DB::table('pf_tasks')->where('node_run_id', $run->id)->whereIn('status', ['pending', 'waiting'])->update(['status' => 'cancelled', 'updated_at' => now()]);
        $this->completeNode($inst, $run, $node, 'reject', $actor, $comment);

        return ['task_id' => (int) $t->id, 'node_result' => 'reject'];
    }

    /** 允许的退回目标（P2 §4.4-1） @return list<string> */
    public function returnTargets(object $inst, array $node, ?string $scope = null): array
    {
        $e = $this->engine();
        $c = $e->compiled($inst);
        $anc = $c['ancestors'][$node['id']] ?? [];
        $scope ??= (string) ($node['config']['return_scope'] ?? 'any');
        $fixed = array_map('strval', (array) ($node['config']['return_targets'] ?? []));
        // 只能退到本实例真正走过的节点
        $walked = DB::table('pf_node_runs')->where('instance_id', $inst->id)->whereIn('status', ['completed', 'superseded'])->pluck('node_id')->unique()->all();
        $cand = array_values(array_filter($anc, static fn ($n) => in_array($n, $walked, true) && in_array($c['nodes'][$n]['actor'] ?? 'S', ['E', 'P'], true)));
        if ($fixed !== []) {
            $cand = array_values(array_intersect($cand, $fixed));
        }
        if ($scope === 'enterprise') {
            $cand = array_values(array_filter($cand, static fn ($n) => ($c['nodes'][$n]['actor'] ?? '') === 'E'));
        }
        if ($scope === 'prev') {
            $last = DB::table('pf_node_runs')->where('instance_id', $inst->id)->whereIn('node_id', $cand)->where('status', 'completed')->orderByDesc('id')->value('node_id');
            $cand = $last === null ? [] : [$last];
        }

        return $cand;
    }

    private function returnBack(object $inst, object $run, array $node, object $t, string $comment, string $target, string $resumeMode, array $actor): array
    {
        $e = $this->engine();
        $allowed = $this->returnTargets($inst, $node);
        $connected = $node['outs']['return'] ?? '__chooser__';
        if ($target === '' && $connected !== '__chooser__') {
            $target = $connected;
            $allowed[] = $connected;
        }
        if ($target === '' || ! in_array($target, $allowed, true)) {
            throw FlowException::invalid(['target_node_id' => ['请选择允许的退回节点']], '退回目标不对');
        }
        if ($resumeMode === 'current' && empty($node['config']['allow_resume_current'])) {
            $resumeMode = 'restart';
        }
        $this->done($t, 'return', $comment, ['target_node_id' => $target], $actor);
        DB::table('pf_tasks')->where('node_run_id', $run->id)->whereIn('status', ['pending', 'waiting'])->update(['status' => 'cancelled', 'updated_at' => now()]);
        DB::table('pf_node_runs')->where('id', $run->id)->update([
            'status' => 'completed', 'result' => 'return', 'finished_at' => now(), 'rev' => (int) $run->rev + 1,
            'data' => J::enc(['result' => 'return', 'comment' => $comment, 'target_node_id' => $target, 'tasks' => $this->taskSummary((int) $run->id)]), 'updated_at' => now(),
        ]);
        $e->timers->cancelRun((int) $run->id);
        $e->setVars($inst, ['review.'.$node['id'].'.result' => 'return']);
        $e->event($inst, 'task_returned', $actor, (int) $run->id, ['task_id' => (int) $t->id, 'target' => $target], $comment);
        $e->returnTo($inst, (int) $run->id, $target, $comment, $actor, $resumeMode);

        return ['task_id' => (int) $t->id, 'node_result' => 'return', 'target_node_id' => $target];
    }

    private function transfer(object $inst, object $t, int $to, string $comment, array $actor): array
    {
        if ($to <= 0 || $to === (int) $actor['id']) {
            throw FlowException::invalid(['transfer_to' => ['请选择转办对象']]);
        }
        DB::table('pf_tasks')->where('id', $t->id)->update(['status' => 'transferred', 'comment' => $comment, 'acted_by' => $actor['id'], 'acted_at' => now(), 'updated_at' => now()]);
        $nid = (int) DB::table('pf_tasks')->insertGetId([
            'instance_id' => $t->instance_id, 'node_run_id' => $t->node_run_id, 'assignee_type' => 'user', 'assignee_id' => $to, 'claimed_by' => $to,
            'claimed_at' => now(), 'seq' => $t->seq, 'sign_mode' => $t->sign_mode, 'parent_task_id' => $t->id, 'status' => 'pending', 'due_at' => $t->due_at,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->timers->cancelTask((int) $t->id);
        $node = $this->engine()->node($inst, (string) DB::table('pf_node_runs')->where('id', $t->node_run_id)->value('node_id'));
        $core = $this->engine()->core;
        $this->engine()->afterCommit(fn () => $core->resolveTodo('flow-task:'.$t->id));
        $this->todo($inst, $node, $nid, 'user', $to, now()->addHours((int) ($node['config']['sla_hours'] ?? 48)));
        $this->engine()->event($inst, 'task_transferred', $actor, (int) $t->node_run_id, ['from_task' => (int) $t->id, 'to_user' => $to], $comment);

        return ['task_id' => $nid, 'node_result' => null];
    }

    /** 加签：before 前加签（新任务先审，本任务转等待）/ after 后加签（本任务之后再审）/ parallel 并加签 */
    private function addSign(object $inst, array $node, object $t, array $users, string $mode, string $comment, array $actor): array
    {
        $users = array_values(array_filter(array_unique($users), static fn ($u) => $u > 0));
        if ($users === []) {
            throw FlowException::invalid(['addsign_user_ids' => ['请选择加签人']]);
        }
        $ids = [];
        foreach ($users as $i => $u) {
            $seq = match ($mode) { 'before' => (int) $t->seq, 'parallel' => (int) $t->seq, default => (int) $t->seq + 1 + $i };
            // 后加签：新任务排在本任务之后，本任务通过后才激活；为保证节点不在本任务通过时直接结束，统一按依次处理
            $ids[] = (int) DB::table('pf_tasks')->insertGetId([
                'instance_id' => $t->instance_id, 'node_run_id' => $t->node_run_id, 'assignee_type' => 'user', 'assignee_id' => $u, 'claimed_by' => $u,
                'claimed_at' => now(), 'seq' => $seq, 'sign_mode' => $mode === 'parallel' ? 'all' : 'order', 'parent_task_id' => $t->id,
                'status' => $mode === 'after' ? 'waiting' : 'pending', 'due_at' => $t->due_at, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // 加签后本节点所有任务按「全部通过」汇聚，避免或签时加签人被跳过
        DB::table('pf_tasks')->where('node_run_id', $t->node_run_id)->whereIn('status', ['pending', 'waiting'])->where('id', '!=', $t->id)
            ->where('sign_mode', 'any')->update(['sign_mode' => 'all']);
        DB::table('pf_tasks')->where('id', $t->id)->update(['sign_mode' => $mode === 'after' ? 'order' : 'all', 'status' => $mode === 'before' ? 'waiting' : 'pending', 'seq' => $mode === 'before' ? (int) $t->seq + 1 : (int) $t->seq, 'updated_at' => now()]);
        foreach ($ids as $i => $nid) {
            if ($mode !== 'after') {
                $this->todo($inst, $node, $nid, 'user', $users[$i], now()->addHours((int) ($node['config']['sla_hours'] ?? 48)));
            }
        }
        $this->engine()->event($inst, 'task_addsign', $actor, (int) $t->node_run_id, ['task_id' => (int) $t->id, 'users' => $users, 'mode' => $mode], $comment);

        return ['task_id' => (int) $t->id, 'added_task_ids' => $ids, 'node_result' => null];
    }

    private function taskSummary(int $runId): array
    {
        return DB::table('pf_tasks')->where('node_run_id', $runId)->whereIn('status', ['done', 'transferred'])->orderBy('id')->get()
            ->map(fn ($x) => ['task_id' => (int) $x->id, 'user_id' => $x->acted_by ? (int) $x->acted_by : null, 'action' => $x->action, 'comment' => $x->comment, 'data' => J::dec($x->data), 'at' => $x->acted_at])->all();
    }

    /** 审核节点汇聚结果：写数据与变量，按出口推进 */
    public function completeNode(object $inst, object $run, array $node, string $result, array $actor, string $comment = ''): void
    {
        $e = $this->engine();
        $tasks = $this->taskSummary((int) $run->id);
        $fields = [];
        foreach ($tasks as $tk) {
            if ($tk['action'] === 'approve') {
                $fields = array_merge($fields, (array) $tk['data']);
            }
        }
        $vars = ['review.'.$node['id'].'.result' => $result];
        foreach ($fields as $k => $v) {
            $vars['review.'.$node['id'].'.'.$k] = $v;
        }
        $e->complete($inst, (int) $run->id, $result, ['result' => $result, 'comment' => $comment, 'fields' => $fields, 'tasks' => $tasks], $actor, $vars);
    }

    /** 批量通过 / 驳回（仅限同一流程同一节点，且该节点没有必填审核字段） */
    public function batch(array $taskIds, string $action, string $comment, array $actor): array
    {
        if (! in_array($action, ['approve', 'reject'], true)) {
            throw FlowException::invalid(['action' => ['批量只支持通过或驳回']]);
        }
        $tasks = DB::table('pf_tasks')->whereIn('id', $taskIds)->get();
        if ($tasks->count() !== count(array_unique($taskIds))) {
            throw FlowException::notFound('部分任务不存在');
        }
        $keys = [];
        foreach ($tasks as $t) {
            $inst = DB::table('pf_instances')->where('id', $t->instance_id)->first();
            $nodeId = (string) DB::table('pf_node_runs')->where('id', $t->node_run_id)->value('node_id');
            $keys[$inst->flow_code.':'.$nodeId] = true;
            $node = $this->engine()->node($inst, $nodeId);
            foreach ((array) ($node['config']['fields'] ?? []) as $f) {
                if (! empty($f['required'])) {
                    throw FlowException::state('HAS_REQUIRED_FIELDS', [], "节点「{$node['name']}」有必填审核字段，不能批量处理");
                }
            }
        }
        if (count($keys) > 1) {
            throw FlowException::state('MIXED_NODES', [], '批量处理只限同一流程的同一节点');
        }
        $out = [];
        foreach ($taskIds as $tid) {
            try {
                $t = DB::table('pf_tasks')->where('id', $tid)->first();
                if ($t->assignee_type === 'post' && $t->claimed_by === null) {
                    $this->claim((int) $tid, (int) $actor['id']);
                }
                $out[] = ['task_id' => (int) $tid, 'ok' => true] + $this->act((int) $tid, ['action' => $action, 'comment' => $comment === '' ? ($action === 'approve' ? '批量通过' : '') : $comment], $actor);
            } catch (FlowException $ex) {
                $out[] = ['task_id' => (int) $tid, 'ok' => false, 'code' => $ex->errorCode, 'message' => $ex->getMessage()];
            } catch (\Throwable $ex) {
                // 单条的意外错误不能让整批 500：前面已成功的条目已经提交，页面需要逐条结果（R3 P1-8）
                report($ex);
                $out[] = ['task_id' => (int) $tid, 'ok' => false, 'code' => 'INTERNAL', 'message' => '处理失败，请单独打开该申请重试'];
            }
        }

        return $out;
    }
}
