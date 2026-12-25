<?php

namespace App\Jdy2;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * jdy2 overlay 新增文件（G7 2026-12-19，缺口第 10 项「不发通知」）：审批 / 告知确认 / 下发办理的站内信。
 *
 * 不改审批引擎：引擎做完事以后（请求结束后、或超时命令跑完后），按库里「这段时间新出现的」任务和流水补发通知：
 *   - 新的待办（status=pending，含转交、退回重审、超时升级、按顺序轮到）→ 通知处理人：待审批 / 待确认 / 待办理；
 *   - 退回给发起人的「重新提交」待办 → 通知发起人；
 *   - 新的抄送 → 通知抄送人；
 *   - 流水 instance_approved / instance_rejected → 通知发起人结果（驳回带意见）；
 *   - 流水 remind（发起人催办）/ deadline_remind（超时提醒）→ 通知还没处理的人；
 *   - 流水 node_paused（找不到审批人 / 条件都不满足，流程暂停）→ 通知发起人 + 企业管理员。
 *
 * 去重：每条任务 / 每条流水一个键（wf:<企业>:<应用>:task:<号> / act:<号>），Jdy2Notify 和通知接口各去重一次。
 * 出任何错都只记日志，不影响审批。
 */
final class FlowNotifier
{
    public function __construct(private readonly TenantConnectionManager $connections) {}

    /** 一次最多看多少条，防止补发时一下子发太多 */
    private const LIMIT = 300;

    /**
     * 把某家企业某个应用里 $since 以来新出现的事发出去。
     *
     * @return int 发出（或已去重）的通知条数
     */
    public function notifySince(int $companyId, int $systemId, string $since, int $actorId = 0): int
    {
        if ($companyId <= 0 || $systemId <= 0 || ! config('tenant.enabled')) {
            return 0;
        }
        $n = 0;
        try {
            $this->connections->configureMysql($companyId);
            $conn = TenantConnectionManager::MYSQL_CONNECTION;
            $tasksT = ApprovalRuntimeSchema::tasksTable($systemId);
            $instT = ApprovalRuntimeSchema::instancesTable($systemId);
            $actT = ApprovalRuntimeSchema::actionsTable($systemId);
            if (! Schema::connection($conn)->hasTable($instT) || ! Schema::connection($conn)->hasTable($tasksT)) {
                return 0;
            }
            $ctx = new FlowNotifyContext($conn, $companyId, $systemId);

            $tasks = DB::connection($conn)->table($tasksT)
                ->where(function ($q) use ($since): void {
                    $q->where('created_at', '>=', $since)->orWhere('updated_at', '>=', $since);
                })
                ->where(function ($q): void {
                    $q->where('status', 'pending')->orWhere('task_type', 'cc');
                })
                ->orderBy('id')->limit(self::LIMIT)
                ->get(['id', 'instance_id', 'node_id', 'node_name', 'assignee_id', 'task_type', 'status', 'source', 'created_at']);
            foreach ($tasks as $t) {
                if ((string) $t->task_type === 'cc' && (string) $t->created_at < $since) {
                    continue; // 抄送只在刚建出来时通知一次
                }
                $n += $this->notifyTask($ctx, $t, $actorId) ? 1 : 0;
            }

            if (Schema::connection($conn)->hasTable($actT)) {
                $acts = DB::connection($conn)->table($actT)
                    ->where('created_at', '>=', $since)
                    ->whereIn('action', ['instance_approved', 'instance_rejected', 'remind', 'deadline_remind', 'node_paused'])
                    ->orderBy('id')->limit(self::LIMIT)
                    ->get(['id', 'instance_id', 'task_id', 'actor_id', 'action', 'from_node_id', 'payload']);
                foreach ($acts as $a) {
                    $n += $this->notifyAction($ctx, $a) ? 1 : 0;
                }
            }
        } catch (Throwable $e) {
            Log::warning('jdy2.flow_notify.failed', ['company_id' => $companyId, 'system_id' => $systemId, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        } finally {
            try {
                DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
            } catch (Throwable) {
            }
        }

        return $n;
    }

    /**
     * 扫一家企业所有有审批的应用（超时命令跑完以后补发 / 手工补发用）。
     *
     * @return int
     */
    public function notifyCompanySince(int $companyId, string $since): int
    {
        $total = 0;
        foreach ($this->systemIds($companyId) as $systemId) {
            $total += $this->notifySince($companyId, $systemId, $since);
        }

        return $total;
    }

    /** @return list<int> */
    public function systemIds(int $companyId): array
    {
        try {
            $db = $this->connections->tenantMysqlDatabaseName($companyId);
            $prefix = ApprovalRuntimeSchema::tablePrefix();
            $rows = DB::select(
                'select TABLE_NAME as t from information_schema.TABLES where TABLE_SCHEMA = ? and TABLE_NAME like ?',
                [$db, str_replace('_', '\\_', $prefix).'%\\_approval\\_actions']
            );
            $ids = [];
            foreach ($rows as $r) {
                if (preg_match('/^'.preg_quote($prefix, '/').'(\d+)_approval_actions$/', (string) $r->t, $m)) {
                    $ids[] = (int) $m[1];
                }
            }
            sort($ids);

            return $ids;
        } catch (Throwable $e) {
            Log::warning('jdy2.flow_notify.systems_failed', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return [];
        }
    }

    private function notifyTask(FlowNotifyContext $ctx, object $t, int $actorId): bool
    {
        $assignee = (int) $t->assignee_id;
        if ($assignee <= 0 || ($actorId > 0 && $assignee === $actorId)) {
            return false; // 自己刚办的事交给自己的，不用再提醒自己
        }
        $inst = $ctx->instance((int) $t->instance_id);
        if ($inst === null) {
            return false;
        }
        $form = $ctx->formLabel($inst);
        $who = $ctx->userName((int) $inst->initiator_id);
        $sys = $ctx->systemId;
        $iid = (int) $inst->id;
        $tid = (int) $t->id;
        $type = (string) $t->task_type;
        $source = (string) ($t->source ?? '');
        $nodeName = trim((string) ($t->node_name ?? ''));
        $key = "wf:{$ctx->companyId}:{$sys}:task:{$tid}";

        if ($type === 'cc') {
            return Jdy2Notify::send($ctx->companyId, [$assignee], false,
                "抄送给你：{$form}",
                "{$who}提交的「{$form}」抄送给你，点开可以查看内容和审批进度。",
                "/approval-app/cc-detail?id={$iid}&taskId={$tid}&systemId={$sys}", $key);
        }
        if ($type === 'resubmit') {
            $why = $ctx->lastComment($iid, ['rollback', 'admin_return']);

            return Jdy2Notify::send($ctx->companyId, [$assignee], false,
                "被退回：{$form}",
                "你提交的「{$form}」被退回了".($why !== '' ? "，意见：{$why}" : '')."。请修改后重新提交。",
                "/approval-app/initiated-detail?id={$iid}&systemId={$sys}", $key, '审批', 'important');
        }

        $kind = FlowNodeKinds::kindOf($ctx->node($inst, (string) $t->node_id));
        [$verb, $tag] = match ($kind) {
            FlowNodeKinds::NOTIFY => ['确认', '待确认'],
            FlowNodeKinds::HANDLE => ['办理', '待办理'],
            default => ['审批', '待审批'],
        };
        $lead = match ($source) {
            'transfer' => "有人把「{$form}」转交给你{$verb}",
            'rollback' => "「{$form}」被退回到你这一步，需要重新{$verb}",
            'escalate' => "「{$form}」在上一位处理人那里超时了，已升级给你{$verb}",
            default => "{$who}提交的「{$form}」等你{$verb}",
        };
        $content = $lead.($nodeName !== '' && $nodeName !== $form ? "（环节：{$nodeName}）" : '').'。点开就能处理。';

        return Jdy2Notify::send($ctx->companyId, [$assignee], false,
            "{$tag}：{$form}", $content,
            "/approval-app/todo-detail?id={$iid}&taskId={$tid}&systemId={$sys}", $key);
    }

    private function notifyAction(FlowNotifyContext $ctx, object $a): bool
    {
        $inst = $ctx->instance((int) $a->instance_id);
        if ($inst === null) {
            return false;
        }
        $form = $ctx->formLabel($inst);
        $sys = $ctx->systemId;
        $iid = (int) $inst->id;
        $initiator = (int) $inst->initiator_id;
        $key = "wf:{$ctx->companyId}:{$sys}:act:".(int) $a->id;
        $payload = json_decode((string) ($a->payload ?? ''), true);
        $payload = is_array($payload) ? $payload : [];
        $mine = "/approval-app/initiated-detail?id={$iid}&systemId={$sys}";

        switch ((string) $a->action) {
            case 'instance_approved':
                return Jdy2Notify::send($ctx->companyId, [$initiator], false,
                    "已通过：{$form}", "你提交的「{$form}」已经全部通过。", $mine, $key);
            case 'instance_rejected':
                $why = trim((string) ($inst->result_comment ?? ''));
                if ($why === '') {
                    $why = $ctx->lastComment($iid, ['reject']);
                }

                return Jdy2Notify::send($ctx->companyId, [$initiator], false,
                    "被驳回：{$form}", "你提交的「{$form}」被驳回了".($why !== '' ? "，意见：{$why}" : '').'。', $mine, $key, '审批', 'important');
            case 'remind':
            case 'deadline_remind':
                $ids = is_array($payload['user_ids'] ?? null) ? array_values(array_filter(array_map('intval', $payload['user_ids']))) : [];
                $sent = false;
                foreach ($ids as $uid) {
                    $task = $ctx->pendingTaskOf($iid, $uid);
                    $link = $task !== null ? "/approval-app/todo-detail?id={$iid}&taskId={$task}&systemId={$sys}" : '/approval-app/todo';
                    $text = (string) $a->action === 'remind'
                        ? $ctx->userName($initiator)."在催你处理「{$form}」，请尽快处理。"
                        : "「{$form}」已经到了限定的处理时间，你还没有处理，请尽快处理。";
                    $sent = Jdy2Notify::send($ctx->companyId, [$uid], false,
                        ((string) $a->action === 'remind' ? '催办：' : '超时提醒：').$form, $text, $link, $key.':'.$uid, '审批', 'important') || $sent;
                }

                return $sent;
            case 'node_paused':
                $node = $ctx->node($inst, (string) ($a->from_node_id ?? ''));
                $nodeName = trim((string) ($node['name'] ?? $node['title'] ?? ''));
                $reason = (string) ($payload['reason'] ?? '');
                $branch = $reason === 'no_branch_matched';
                $why = $branch
                    ? '没有一条分支的条件满足'
                    : (($nodeName !== '' ? "「{$nodeName}」" : '这一步').'找不到审批人');
                $app = $ctx->appName();
                $where = '「流转设置」选中「'.($app !== '' ? $app.' / ' : '')."{$form}」，在「走不动的单子」里";
                $toMe = "{$why}，流程已暂停。企业管理员处理好以后会继续往下走，你也可以联系管理员。";
                $toAdmin = "{$why}，流程已暂停。请到{$where}处理，并把审批人设好。";
                $cause = '';
                if (! $branch) {
                    // 把原因、去哪里设、设好后每一步怎么做写清楚；单子没法原地接着走，不能再说「处理好会继续往下走」
                    $r = FlowPauseReason::of($ctx, $inst, $node, $where);
                    $why .= $r['why'] !== '' ? '，'.$r['why'] : '';
                    $toMe = "{$why}。单子没有通过，也没有作废。已经通知企业管理员。{$r['me']}";
                    $toAdmin = "{$why}。{$r['admin']}";
                    $cause = "{$ctx->companyId}:{$sys}:{$r['cause']}";
                    $toMe .= '十分钟内你再有单子因为这个停住，不再逐张通知。';
                    $toAdmin .= '一小时内再有单子因为这个停住，不再逐张通知，都在「流转设置」各张单据的「走不动的单子」里。';
                }
                $ok1 = self::once($cause === '' ? '' : "{$cause}:u{$initiator}", 10, static fn (): bool => Jdy2Notify::send($ctx->companyId, [$initiator], false,
                    "流程暂停：{$form}", "你提交的「{$form}」停住了：{$toMe}",
                    $mine, $key.':i', '审批', 'important'));
                $ok2 = self::once($cause === '' ? '' : "{$cause}:admin", 60, static fn (): bool => Jdy2Notify::send($ctx->companyId, [], true,
                    "有单据卡住了：{$form}",
                    $ctx->userName($initiator)."提交的「{$form}」停住了：{$toAdmin}",
                    '/basic-settings/approval-flow', $key.':a', '审批', 'important'));

                return $ok1 || $ok2;
        }

        return false;
    }

    /**
     * 同一件事没设好，一段时间里只通知一次：发布时生成演示数据、有人连着提好几张单，会一张张停在同一个地方，逐张发就成了刷屏。
     * $what 为空时照常每次都发；没发成的不占名额，下一张会再发。
     */
    private static function once(string $what, int $minutes, \Closure $send): bool
    {
        if ($what === '') {
            return $send();
        }
        $key = 'jdy2:notify:pause:'.sha1($what);
        try {
            if (! Cache::add($key, 1, now()->addMinutes($minutes))) {
                return true;
            }
        } catch (Throwable) {
            return $send(); // 缓存不可用：宁可多发，不能漏发
        }
        $ok = $send();
        if (! $ok) {
            try {
                Cache::forget($key);
            } catch (Throwable) {
            }
        }

        return $ok;
    }
}
