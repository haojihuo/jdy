<?php

namespace App\Modules\Flow\Services;

use App\Modules\Eligibility\Sources\TenantStats;
use App\Modules\Flow\Definition\NodeTypes;
use App\Modules\Flow\Ports\CorePort;
use App\Modules\Flow\Runtime\Engine;
use App\Modules\Flow\Runtime\PaymentService;
use App\Modules\Flow\Runtime\ReviewService;
use App\Modules\Flow\Support\J;
use Illuminate\Support\Facades\DB;

/**
 * 实例 / 节点的接口输出（企业端与平台端共用，企业端隐藏平台内部信息：审核人、内部意见、条件分支细节）。
 */
class InstancePresenter
{
    public const STATUS_NAMES = [
        'draft' => '待提交', 'running' => '办理中', 'suspended' => '已暂停', 'approved' => '已通过', 'rejected' => '未通过',
        'withdrawn' => '已撤回', 'terminated' => '已终止', 'expired' => '已过期关闭', 'discarded' => '已放弃',
    ];

    /** 企业端能看到的时间线事件 */
    private const PUBLIC_EVENTS = [
        'started', 'submitted', 'node_completed', 'returned', 'payment_paid', 'payment_timeout', 'suspended', 'resumed', 'ended', 'refund_requested', 'reminded',
    ];

    /** 企业端页面可见的节点配置键（其余如审核岗位、超时策略、条件表达式不外露） */
    private const PUBLIC_CONFIG = [
        'form' => ['fields', 'description', 'form_code'],
        'upload' => ['slots', 'description'],
        'self_check' => ['items', 'agreement', 'description'],
        'exam' => ['mode', 'who', 'paper_code', 'training_code', 'min_people', 'max_attempts', 'description'],
        'payment' => ['items', 'pay_channels', 'allow_gift', 'refund_policy', 'expire_hours', 'description'],
        'wait' => ['description'],
    ];

    public function __construct(private readonly CorePort $core) {}

    public function brief(object $i): array
    {
        return [
            'instance_no' => $i->instance_no, 'purpose' => $i->purpose, 'purpose_name' => NodeTypes::PURPOSES[$i->purpose] ?? $i->purpose,
            'role_type_code' => $i->role_type_code, 'role_type_name' => $this->core->roleType((string) $i->role_type_code)['name'] ?? $i->role_type_code,
            'from_plan_code' => $i->from_plan_code, 'to_plan_code' => $i->to_plan_code,
            'to_plan_name' => $i->to_plan_code ? ($this->core->plan((string) $i->to_plan_code)['name'] ?? $i->to_plan_code) : null, 'membership_id' => $i->membership_id ? (int) $i->membership_id : null,
            'company_id' => (int) $i->company_id, 'flow_code' => $i->flow_code, 'flow_version' => (int) $i->flow_version,
            'status' => $i->status, 'status_name' => self::STATUS_NAMES[$i->status] ?? $i->status,
            'waiting_for' => $i->waiting_for, 'current_actor' => $i->current_actor, 'current_node_id' => $i->current_node_id,
            'current_run_id' => $i->current_run_id ? (int) $i->current_run_id : null,
            'started_at' => $this->t($i->started_at), 'submitted_at' => $this->t($i->submitted_at ?? null), 'ended_at' => $this->t($i->ended_at ?? null),
            'end_reason' => $i->end_reason ?? null, 'cooldown_until' => $this->t($i->cooldown_until ?? null),
        ];
    }

    /**
     * 详情：步骤条 + 当前节点 + 时间线 + 缴费 + 冻结的门槛。
     * 平台端另给：企业 / 申请人、各次运行（含冻结的节点配置）、我能办的任务 my_task、可退回节点 return_targets。
     */
    public function detail(object $i, bool $platform, ?int $viewerId = null): array
    {
        $c = J::dec($i->compiled_snapshot);
        $runs = DB::table('pf_node_runs')->where('instance_id', $i->id)->orderBy('id')->get();
        $out = $this->brief($i);
        $out['steps'] = $this->steps($c, $runs, $i, $platform);
        $cur = $i->current_run_id ? $runs->firstWhere('id', $i->current_run_id) : null;
        $out['current'] = $cur === null ? null : ($platform || $cur->actor === 'E' ? $this->node($i, $cur, $platform) : [
            'run_id' => (int) $cur->id, 'node_id' => $cur->node_id, 'type' => $cur->node_type, 'name' => $cur->node_name, 'actor' => $cur->actor,
            'status' => $cur->status, 'due_at' => $this->t($cur->due_at), 'message' => $cur->actor === 'P' ? '平台审核中' : '系统处理中',
        ]);
        $out['timeline'] = $this->timeline($i, $platform);
        $out['payments'] = app(PaymentService::class)->summary((int) $i->id);
        $snap = J::dec($i->threshold_snapshot);
        $out['threshold'] = $snap === [] ? null : [
            'set_code' => $snap['set_code'] ?? null, 'set_name' => $snap['set_name'] ?? null, 'passed' => (bool) ($snap['passed'] ?? true),
            'evaluated_at' => $snap['evaluated_at'] ?? null, 'items' => $snap['items'] ?? [],
        ];
        $out['reject_comment'] = $i->status === 'rejected' ? self::rejectComment((int) $i->id) : null;
        $out['can_withdraw'] = in_array($i->status, ['draft', 'running', 'suspended'], true);
        $out['company'] = $this->company($i);
        $out['applicant'] = $i->applicant_user_id ? ['id' => (int) $i->applicant_user_id, 'name' => $this->userNames([(int) $i->applicant_user_id])[(int) $i->applicant_user_id] ?? null] : null;
        if ($platform) {
            $out['vars'] = J::dec($i->vars);
            $out['runs'] = $runs->map(fn ($r) => $this->runRow($r) + ['config' => (array) ($c['nodes'][$r->node_id]['config'] ?? [])])->all();
            $out['my_task'] = null;
            $out['return_targets'] = [];
            if ($cur !== null && $cur->node_type === 'review' && in_array($cur->status, ['active', 'waiting'], true)) {
                if ($viewerId) {
                    $out['my_task'] = $this->myTask($cur, $viewerId, $i);
                }
                $node = $c['nodes'][$cur->node_id] ?? null;
                if ($node !== null) {
                    $out['return_targets'] = array_map(static fn ($id) => ['node_id' => $id, 'name' => $c['nodes'][$id]['name'] ?? $id, 'type' => $c['nodes'][$id]['type'] ?? null],
                        app(ReviewService::class)->returnTargets($i, $node));
                }
            }
            $out['tasks'] = DB::table('pf_tasks')->where('instance_id', $i->id)->orderBy('id')->get()->map(fn ($t) => (array) $t)->all();
            $out['interventions'] = DB::table('pf_interventions')->where('instance_id', $i->id)->orderByDesc('id')->get()->map(fn ($v) => (array) $v)->all();
        }

        return $out;
    }

    /** 审核人驳回时写的意见（平台端填写框注明「企业可见」）；超时自动驳回等没有意见的返回 null */
    public static function rejectComment(int $instanceId): ?string
    {
        $c = trim((string) DB::table('pf_tasks')->where('instance_id', $instanceId)->where('action', 'reject')->orderByDesc('acted_at')->orderByDesc('id')->value('comment'));

        return $c === '' ? null : $c;
    }

    /**
     * 企业最近一次被驳回的申请：原因 + 何时可再申请，给头像入口、申请页提前说明。
     * 冷却按「企业 + 角色 + 用途」算（Engine::start），这里只看首次入驻，同一口径。
     *
     * @return array{instance_no:string, role_type_code:string, reason:?string, reapply_at:?string, cooling:bool}|null
     */
    public static function lastRejection(int $companyId): ?array
    {
        $i = DB::table('pf_instances')->where('company_id', $companyId)->where('purpose', 'onboard')->orderByDesc('id')->first();
        if ($i === null || $i->status !== 'rejected') {
            return null;
        }
        $until = $i->cooldown_until ? strtotime((string) $i->cooldown_until) : null;

        return ['instance_no' => (string) $i->instance_no, 'role_type_code' => (string) $i->role_type_code,
            'reason' => self::rejectComment((int) $i->id) ?? ($i->end_reason ?: null),
            'reapply_at' => $until === null ? null : date('Y-m-d H:i:s', $until), 'cooling' => $until !== null && $until > time()];
    }

    /** 步骤条：按主路径展示，人工节点 + 缴费 + 结束；状态 done / current / todo / skipped / returned */
    private function steps(array $c, $runs, object $i, bool $platform): array
    {
        $steps = [];
        foreach ((array) ($c['main_path'] ?? []) as $p) {
            $type = (string) $p['type'];
            if (! $platform && in_array($type, ['condition', 'goto', 'action', 'notify', 'wait', 'start'], true)) {
                continue;
            }
            $last = $runs->where('node_id', $p['id'])->last();
            $state = 'todo';
            if ($last !== null) {
                $state = match ($last->status) {
                    'completed' => 'done', 'skipped' => 'skipped', 'superseded' => 'returned', 'active', 'waiting', 'failed' => 'current', default => 'todo',
                };
            }
            if ($type === 'end_pass' && $i->status === 'approved') {
                $state = 'done';
            }
            $steps[] = ['node_id' => $p['id'], 'name' => $p['name'], 'type' => $type, 'actor' => NodeTypes::actor($type), 'state' => $state,
                'finished_at' => $last ? $this->t($last->finished_at) : null];
        }

        return $steps;
    }

    /** 节点页（企业办理页 / 平台查看）：配置 + 暂存 + 预填 + 退回提示 */
    public function node(object $i, object $run, bool $platform = false): array
    {
        $c = J::dec($i->compiled_snapshot);
        $node = $c['nodes'][$run->node_id] ?? ['config' => [], 'name' => $run->node_name, 'type' => $run->node_type];
        $cfg = (array) ($node['config'] ?? []);
        if (! $platform) {
            $cfg = array_intersect_key($cfg, array_flip(self::PUBLIC_CONFIG[$run->node_type] ?? ['description']));
        }
        $draft = J::dec($run->draft);
        $meta = (array) ($draft[Engine::DRAFT_META] ?? []);
        unset($draft[Engine::DRAFT_META]);
        $out = [
            'run_id' => (int) $run->id, 'node_id' => $run->node_id, 'type' => $run->node_type, 'name' => $node['name'] ?? $run->node_name,
            'actor' => $run->actor, 'status' => $run->status, 'attempt' => (int) $run->attempt, 'rev' => (int) $run->rev,
            'entered_at' => $this->t($run->entered_at), 'due_at' => $this->t($run->due_at), 'notice' => J::dec($run->notice) ?: null,
            'config' => $cfg, 'draft' => $draft ?: null, 'draft_saved_at' => $meta['at'] ?? null, 'data' => J::dec($run->data) ?: null, 'prefill' => $this->prefill($i, $run),
            'editable' => $run->actor === 'E' && in_array($run->status, ['active', 'waiting'], true) && in_array($i->status, ['draft', 'running'], true),
        ];
        if (! empty($meta['by'])) {
            $out['draft_saved_by'] = $this->userNames([(int) $meta['by']])[(int) $meta['by']] ?? null;
        }
        if ($run->node_type === 'self_check' && ! empty($node['config']['agreement'])) {
            $out['agreement_source'] = Engine::agreementSource((array) $node['config']['agreement']);
        }
        if ($run->node_type === 'self_check' && $out['editable']) {
            // 提交时按节点进入时间卡最短阅读时长（Engine::checkSelfCheck）；剩几秒由服务端算，不受电脑时间不准影响
            $min = (int) ($node['config']['agreement']['min_read_seconds'] ?? 0);
            $out['read_remaining_seconds'] = $min > 0 ? max(0, strtotime((string) $run->entered_at) + $min - time()) : 0;
        }
        if ($run->node_type === 'payment') {
            $out['payment'] = app(PaymentService::class)->info($i, $run);
        }
        if ($run->node_type === 'exam') {
            $out['exam'] = $this->examInfo($i, $run, (array) ($node['config'] ?? []));
        }
        if ($run->node_type === 'review' && $platform) {
            $out['tasks'] = DB::table('pf_tasks')->where('node_run_id', $run->id)->orderBy('id')->get()->map(fn ($t) => (array) $t)->all();
        }

        return $out;
    }

    /** 预填：上一次运行（退回前）的提交 → 「沿用上次申请」的源实例同节点最近一次提交 */
    private function prefill(object $i, object $run): ?array
    {
        if ($run->prev_run_id) {
            $d = DB::table('pf_node_runs')->where('id', $run->prev_run_id)->value('data');
            if ($d) {
                return ['source' => 'previous', 'data' => J::dec($d)];
            }
        }
        $prev = DB::table('pf_node_runs')->where('instance_id', $i->id)->where('node_id', $run->node_id)->where('id', '<', $run->id)
            ->whereNotNull('data')->orderByDesc('id')->value('data');
        if ($prev) {
            return ['source' => 'previous', 'data' => J::dec($prev)];
        }
        if ($i->reuse_from_id) {
            $d = DB::table('pf_node_runs')->where('instance_id', $i->reuse_from_id)->where('node_id', $run->node_id)
                ->whereIn('status', ['completed', 'superseded'])->whereNotNull('data')->orderByDesc('id')->value('data');
            if ($d) {
                return ['source' => 'last_application', 'data' => J::dec($d)];
            }
        }

        return $this->applyReasonPrefill($i, $run);
    }

    /**
     * W5（Y §4 遗留）：发起时填过的原因（POST /memberships/{id}/exit 的 reason，引擎存在实例变量 apply.reason）
     * 预填进流程里的「填写原因」表单，伙伴不用再填一次。
     * 为什么放在展示层而不是建实例时写 draft：draft 是伙伴自己的暂存，写进去会和「暂存」语义混淆，且平台改过流程、
     * 原因节点不是第一个节点时也要能带上；prefill 只是表单初值，伙伴可以改，提交时照常按表单校验。
     * 只在本节点没有任何历史提交（上面几种预填都没有）时才用；字段按编码 reason 找，找不到再按标题含「原因」的文本字段找。
     */
    private function applyReasonPrefill(object $i, object $run): ?array
    {
        if ($run->node_type !== 'form') {
            return null;
        }
        $reason = trim((string) (J::dec($i->vars)['apply.reason'] ?? ''));
        if ($reason === '') {
            return null;
        }
        $c = J::dec($i->compiled_snapshot);
        $fields = (array) ($c['nodes'][$run->node_id]['config']['fields'] ?? []);
        $target = null;
        foreach ($fields as $f) {
            if (is_array($f) && ($f['code'] ?? null) === 'reason') {
                $target = 'reason';
                break;
            }
        }
        if ($target === null) {
            foreach ($fields as $f) {
                if (is_array($f) && ! empty($f['code']) && in_array($f['type'] ?? '', ['textarea', 'input_text'], true) && str_contains((string) ($f['label'] ?? ''), '原因')) {
                    $target = (string) $f['code'];
                    break;
                }
            }
        }

        return $target === null ? null : ['source' => 'apply', 'data' => ['values' => [$target => $reason]]];
    }

    private function timeline(object $i, bool $platform): array
    {
        $q = DB::table('pf_events')->where('instance_id', $i->id)->orderBy('id');
        if (! $platform) {
            $q->whereIn('event_type', self::PUBLIC_EVENTS);
        }

        return $q->limit(500)->get()->map(fn ($e) => [
            'id' => (int) $e->id, 'type' => $e->event_type, 'at' => $this->t($e->created_at),
            // 企业端不显示平台审核人是谁（P2 §6.3），只显示「平台」
            'actor' => $platform ? ['type' => $e->actor_type, 'id' => $e->actor_id ? (int) $e->actor_id : null] : ['type' => $e->actor_type],
            'from' => $e->from_status, 'to' => $e->to_status, 'reason' => $e->reason,
            'payload' => $platform ? J::dec($e->payload) : array_intersect_key(J::dec($e->payload), array_flip(['node_id', 'port', 'status', 'amount_cents', 'order_no'])),
        ])->all();
    }

    public function runRow(object $r): array
    {
        return [
            'run_id' => (int) $r->id, 'node_id' => $r->node_id, 'type' => $r->node_type, 'name' => $r->node_name, 'actor' => $r->actor,
            'attempt' => (int) $r->attempt, 'status' => $r->status, 'result' => $r->result, 'rev' => (int) $r->rev,
            'entered_at' => $this->t($r->entered_at), 'finished_at' => $this->t($r->finished_at), 'due_at' => $this->t($r->due_at),
            'data' => J::dec($r->data) ?: null, 'error' => $r->error,
        ];
    }

    /** 平台任务列表行 */
    public function task(object $t, ?object $i = null, ?object $run = null): array
    {
        $i ??= DB::table('pf_instances')->where('id', $t->instance_id)->first();
        $run ??= DB::table('pf_node_runs')->where('id', $t->node_run_id)->first();

        return [
            'task_id' => (int) $t->id, 'status' => $t->status, 'assignee_type' => $t->assignee_type, 'assignee_id' => (int) $t->assignee_id,
            'claimed_by' => $t->claimed_by ? (int) $t->claimed_by : null, 'claimed_at' => $this->t($t->claimed_at), 'sign_mode' => $t->sign_mode, 'seq' => (int) $t->seq,
            'due_at' => $this->t($t->due_at), 'overdue' => $t->due_at !== null && strtotime((string) $t->due_at) < time() && $t->status === 'pending',
            'action' => $t->action, 'comment' => $t->comment, 'created_at' => $this->t($t->created_at),
            'node' => $run ? ['run_id' => (int) $run->id, 'node_id' => $run->node_id, 'name' => $run->node_name, 'rev' => (int) $run->rev] : null,
            'post_name' => $t->assignee_type === 'post' ? DB::table('pf_review_posts')->where('id', $t->assignee_id)->value('name') : null,
            'claimed_by_name' => $t->claimed_by ? $this->staffName((int) $t->claimed_by) : null,
            'instance' => $i ? $this->brief($i) + ['company' => $this->company($i)] : null,
        ];
    }

    /** 当前用户在这个审核运行上能办的任务：已认领 / 指派给本人 / 本人所在岗位未认领（can_claim） */
    private function myTask(object $run, int $uid, object $i): ?array
    {
        $posts = DB::table('pf_review_post_members')->where('user_id', $uid)->pluck('post_id')->all();
        foreach (DB::table('pf_tasks')->where('node_run_id', $run->id)->where('status', 'pending')->orderBy('id')->get() as $t) {
            $mine = (int) $t->claimed_by === $uid || ($t->assignee_type === 'user' && (int) $t->assignee_id === $uid);
            $claimable = $t->assignee_type === 'post' && ! $t->claimed_by && in_array($t->assignee_id, $posts);
            if ($mine || $claimable) {
                return $this->task($t, $i, $run) + ['can_act' => $mine && (int) $t->claimed_by === $uid, 'can_claim' => $claimable];
            }
        }

        return null;
    }

    /** 审核人姓名：岗位成员表里的名字，没有再查用户库 */
    private function staffName(int $uid): ?string
    {
        $n = DB::table('pf_review_post_members')->where('user_id', $uid)->whereNotNull('user_name')->value('user_name');

        return $n !== null ? (string) $n : ($this->userNames([$uid])[$uid] ?? null);
    }

    /** 企业（主体）信息：A 的主体名称；自然人申请 company_id=0 */
    public function company(object $i): array
    {
        $name = null;
        if ($i->subject_id && \Illuminate\Support\Facades\Schema::hasTable('pt_subjects')) {
            $name = DB::table('pt_subjects')->where('id', $i->subject_id)->value('display_name');
        }
        if (($name === null || $name === '') && (int) $i->company_id > 0) {
            $name = $this->core->subjectByCompany((int) $i->company_id)['name'] ?? null;
        }

        return ['id' => (int) $i->company_id, 'subject_id' => $i->subject_id ? (int) $i->subject_id : null, 'name' => $name !== '' ? $name : null];
    }

    /** @return array<int, string> */
    private function userNames(array $ids): array
    {
        try {
            return app(TenantStats::class)->userNames($ids);
        } catch (\Throwable) {
            return [];
        }
    }

    /** 考试 / 培训节点企业端信息（不含答案）：模式、试卷参数、培训资料与进度、本企业已用次数与最近成绩 */
    private function examInfo(object $i, object $run, array $cfg): array
    {
        $mode = (string) ($cfg['mode'] ?? 'exam');
        $paper = $mode === 'exam' ? DB::table('pf_exam_papers')->where('code', (string) ($cfg['paper_code'] ?? ''))->first() : null;
        $set = ExamService::settings($cfg, $paper);
        $out = ['mode' => $mode, 'min_people' => $set['min_people'], 'who' => $set['who']];
        if ($mode === 'exam') {
            $out['paper'] = $paper === null ? null : ['code' => $paper->code, 'name' => $paper->name, 'pass_score' => $set['pass_score'],
                'time_limit_minutes' => $set['time_limit_min'], 'max_attempts' => $set['max_attempts']];
            $att = $paper === null ? collect() : DB::table('pf_exam_attempts')->where('paper_id', $paper->id)->where('instance_id', $i->id)->orderByDesc('id')->get();
            $last = $att->firstWhere('submitted_at', '!=', null);
            $out['attempts_used'] = $att->count();
            $out['passed_people'] = $att->where('passed', true)->pluck('user_id')->unique()->count();
            $out['last'] = $last === null ? null : ['score' => (int) $last->score, 'passed' => (bool) $last->passed, 'submitted_at' => $this->t($last->submitted_at)];
            $open = $att->first(fn ($a) => $a->submitted_at === null && strtotime((string) $a->deadline_at) > time());
            $out['open_attempt_id'] = $open ? (int) $open->id : null;
        } else {
            $t = DB::table('pf_trainings')->where('code', (string) ($cfg['training_code'] ?? ''))->first();
            $uid = (int) (request()?->attributes->get('user_id') ?? request()?->header('X-User-Id') ?? 0);
            $out['training'] = $t === null ? null : app(ExamService::class)->trainingState($t, (int) $i->company_id, $uid);
        }

        return $out;
    }

    private function t(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : date('Y-m-d H:i:s', strtotime((string) $v));
    }
}
