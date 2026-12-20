<?php

namespace App\Modules\Flow\Runtime;

use App\Modules\Flow\Support\J;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * partner:flow-tick（每分钟）：扫到期定时器，逐条锁实例执行（P2 §4.5）。
 *
 * 超时动作：
 *   企业节点（form/upload/self_check/exam）：remind 仅提醒（每 24 小时再提醒）/ close 关闭申请（expired，默认）
 *   平台审核：remind / escalate 升级给岗位主管（默认）/ auto_pass / auto_reject / timeout_port 走「超时」出口
 *   缴费：先查单，未付则关单走「超时未付」出口
 *   等待：到期走 next；超时走 timeout
 */
class TickService
{
    public function __construct(private readonly Timers $timers) {}

    private function engine(): Engine
    {
        return app(Engine::class);
    }

    /** @return array{fired:int, failed:int} */
    public function tick(int $limit = 200): array
    {
        $fired = 0;
        $failed = 0;
        $due = DB::table('pf_timers')->whereNull('fired_at')->whereNull('cancelled_at')->where('fire_at', '<=', now())->orderBy('fire_at')->limit($limit)->get();
        foreach ($due as $t) {
            try {
                $this->engine()->tx(function () use ($t): void {
                    $inst = $this->engine()->lock((int) $t->instance_id);
                    $timer = DB::table('pf_timers')->where('id', $t->id)->whereNull('fired_at')->whereNull('cancelled_at')->first();
                    if ($timer === null) {
                        return; // 别的进程已处理
                    }
                    DB::table('pf_timers')->where('id', $t->id)->update(['fired_at' => now(), 'updated_at' => now()]);
                    $this->fire($inst, $timer);
                });
                $fired++;
            } catch (\Throwable $e) {
                $failed++;
                Log::warning('partner.flow.timer_failed', ['timer' => $t->id, 'error' => $e->getMessage()]);
                // 出错的定时器 10 分钟后再试，避免卡死队头
                DB::table('pf_timers')->where('id', $t->id)->whereNull('fired_at')->update(['fire_at' => now()->addMinutes(10), 'updated_at' => now()]);
            }
        }

        return ['fired' => $fired, 'failed' => $failed];
    }

    private function fire(object $inst, object $timer): void
    {
        $e = $this->engine();
        $p = J::dec($timer->payload);
        $sys = ['type' => 'system'];
        if ($timer->kind === 'draft_expire') {
            if ($inst->status === 'draft') {
                $e->finish($inst, 'discarded', '草稿超过 30 天未提交，已自动放弃', $sys);
            }

            return;
        }
        if ($timer->kind === 'claim_release') {
            $task = DB::table('pf_tasks')->where('id', $timer->task_id)->first();
            if ($task !== null && $task->status === 'pending' && (int) $task->claimed_by === (int) ($p['claimed_by'] ?? 0) && $task->assignee_type === 'post') {
                DB::table('pf_tasks')->where('id', $task->id)->update(['claimed_by' => null, 'claimed_at' => null, 'updated_at' => now()]);
                $e->event($inst, 'task_released', $sys, (int) $task->node_run_id, ['task_id' => (int) $task->id], '认领超时自动释放');
            }

            return;
        }
        if (! in_array($inst->status, ['draft', 'running'], true)) {
            return;
        }
        $run = $timer->node_run_id ? DB::table('pf_node_runs')->where('id', $timer->node_run_id)->first() : null;
        if ($run === null || ! in_array($run->status, ['active', 'waiting'], true)) {
            return;
        }
        $node = $e->node($inst, $run->node_id);
        $core = $e->core;
        switch ($timer->kind) {
            case 'remind':
                $this->remind($inst, $run, $node, $p['who'] ?? 'company');
                break;
            case 'wait':
                $e->setVars($inst, ['wait.'.$node['id'].'.reason' => 'timer']);
                $e->complete($inst, (int) $run->id, 'next', ['fired_at' => now()->toDateTimeString()], $sys);
                break;
            case 'pay_expire':
                app(PaymentService::class)->expire($inst, $run, $p);
                break;
            case 'timeout':
                $who = (string) ($p['who'] ?? 'company');
                if ($who === 'wait') {
                    $e->setVars($inst, ['wait.'.$node['id'].'.reason' => 'timeout']);
                    $e->complete($inst, (int) $run->id, isset($node['outs']['timeout']) ? 'timeout' : 'next', ['timeout' => true], $sys);
                } elseif ($who === 'platform') {
                    $this->reviewTimeout($inst, $run, $node, (int) ($p['reminds'] ?? 0));
                } else {
                    $action = (string) ($node['config']['timeout_action'] ?? 'close');
                    if ($action === 'close') {
                        DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'timed_out', 'updated_at' => now()]);
                        $e->finish($inst, 'expired', "「{$node['name']}」超过办理期限未提交，申请已关闭", $sys);
                    } else {
                        $this->remind($inst, $run, $node, 'company');
                        if ((int) ($p['reminds'] ?? 0) < 30) {
                            $this->timers->add($inst->id, $run->id, 'timeout', now()->addHours(24), ['who' => 'company', 'reminds' => (int) ($p['reminds'] ?? 0) + 1]);
                        }
                    }
                }
                break;
        }
    }

    private function remind(object $inst, object $run, array $node, string $who): void
    {
        $e = $this->engine();
        $core = $e->core;
        if ($who === 'company') {
            $e->afterCommit(fn () => $core->notify('flow.remind', [['company_id' => (int) $inst->company_id, 'role' => 'SUPER_ADMIN']], [
                'instance_no' => $inst->instance_no, 'node' => $node['name'], 'due_at' => (string) $run->due_at, 'link' => 'partner-join?no='.$inst->instance_no,
            ], ['inbox', 'sms']));
        } else {
            $users = [];
            foreach (DB::table('pf_tasks')->where('node_run_id', $run->id)->where('status', 'pending')->get() as $t) {
                if ($t->claimed_by) {
                    $users[] = (int) $t->claimed_by;
                } elseif ($t->assignee_type === 'post') {
                    $users = array_merge($users, DB::table('pf_review_post_members')->where('post_id', $t->assignee_id)->pluck('user_id')->map(fn ($v) => (int) $v)->all());
                }
            }
            $to = array_map(static fn ($u) => ['company_id' => Engine::platformCompanyId(), 'user_id' => $u], array_values(array_unique($users)));
            $e->afterCommit(fn () => $core->notify('flow.review_remind', $to, ['instance_no' => $inst->instance_no, 'node' => $node['name'], 'due_at' => (string) $run->due_at], ['inbox']));
        }
        $e->event($inst, 'reminded', ['type' => 'system'], (int) $run->id, ['who' => $who]);
    }

    private function reviewTimeout(object $inst, object $run, array $node, int $reminds): void
    {
        $e = $this->engine();
        $sys = ['type' => 'system'];
        $action = (string) ($node['config']['timeout_action'] ?? 'escalate');
        DB::table('pf_tasks')->where('node_run_id', $run->id)->where('status', 'pending')->where('due_at', '<', now())->update(['updated_at' => now()]);
        switch ($action) {
            case 'auto_pass':
            case 'auto_reject':
                $result = $action === 'auto_pass' ? 'pass' : 'reject';
                DB::table('pf_tasks')->where('node_run_id', $run->id)->whereIn('status', ['pending', 'waiting'])->update(['status' => 'cancelled', 'updated_at' => now()]);
                $e->event($inst, 'review_timeout_'.$result, $sys, (int) $run->id);
                app(ReviewService::class)->completeNode($inst, $run, $node, $result, $sys, '审核超时自动'.($result === 'pass' ? '通过' : '驳回'));
                break;
            case 'timeout_port':
                if (isset($node['outs']['timeout']) && $node['outs']['timeout'] !== '__stay__') {
                    DB::table('pf_tasks')->where('node_run_id', $run->id)->whereIn('status', ['pending', 'waiting'])->update(['status' => 'cancelled', 'updated_at' => now()]);
                    $e->complete($inst, (int) $run->id, 'timeout', ['timeout' => true], $sys);
                    break;
                }
                // 没连超时出口：按提醒处理
                // no break
            case 'escalate':
                if ($action === 'escalate' && $reminds === 0) {
                    $post = ! empty($node['config']['post_code']) ? DB::table('pf_review_posts')->where('code', (string) $node['config']['post_code'])->first() : null;
                    if ($post !== null && $post->leader_user_id) {
                        $exists = DB::table('pf_tasks')->where('node_run_id', $run->id)->where('assignee_type', 'user')->where('assignee_id', $post->leader_user_id)->exists();
                        if (! $exists) {
                            // 升级：给岗位主管加一份同等任务（或签语义，主管办了即生效）
                            $tid = (int) DB::table('pf_tasks')->insertGetId([
                                'instance_id' => $inst->id, 'node_run_id' => $run->id, 'assignee_type' => 'user', 'assignee_id' => $post->leader_user_id,
                                'claimed_by' => $post->leader_user_id, 'claimed_at' => now(), 'seq' => 1, 'sign_mode' => 'any', 'status' => 'pending',
                                'due_at' => now()->addHours(24), 'created_at' => now(), 'updated_at' => now(),
                            ]);
                            $e->event($inst, 'review_escalated', $sys, (int) $run->id, ['task_id' => $tid, 'leader' => (int) $post->leader_user_id]);
                        }
                    }
                }
                // no break
            default:
                $this->remind($inst, $run, $node, 'platform');
                if ($reminds < 30) {
                    $this->timers->add($inst->id, $run->id, 'timeout', now()->addHours(24), ['who' => 'platform', 'reminds' => $reminds + 1]);
                }
        }
    }
}
