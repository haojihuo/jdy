<?php

namespace App\Modules\Flow\Runtime;

use Illuminate\Support\Facades\DB;

/**
 * 自动动作节点（P2 §3.3 action）。画布上的自动动作只做「额外动作」；用途内置效果（开通、改档、注销）在结束（通过）时由 EndEffects 做。
 * 名录、标签、礼包、主页草稿等别的包负责的动作 → 发进程内事件 flow.action.<type>（D / E / A 订阅）。
 * 失败抛异常 → 引擎把节点标 failed、实例挂起，平台「重试动作」。
 */
class ActionRunner
{
    public function run(object $inst, object $run, array $node, Engine $e): void
    {
        $results = [];
        foreach ((array) ($node['config']['actions'] ?? []) as $i => $a) {
            $type = (string) ($a['type'] ?? '');
            $base = $e->basePayload($inst) + ['node_id' => $node['id'], 'params' => (array) ($a['params'] ?? [])];
            $uid = 'flow:'.$inst->instance_no.':action:'.$run->id.':'.$i;
            switch ($type) {
                case 'notify':
                    $to = $this->recipients($inst, (array) ($a['to'] ?? ['applicant']));
                    $vars = ['title' => (string) ($a['title'] ?? $node['name']), 'content' => (string) ($a['content'] ?? ''), 'instance_no' => $inst->instance_no, 'link' => 'partner-join?no='.$inst->instance_no];
                    $e->core->notify((string) ($a['event'] ?? 'flow.action_notify'), $to, $vars, (array) ($a['channels'] ?? ['inbox']));
                    break;
                case 'todo':
                    $e->core->todo((string) ($a['kind'] ?? 'flow_action'), (int) $inst->company_id, null, (string) ($a['title'] ?? $node['name']), (string) ($a['link'] ?? 'partner-center_overview'), null, $uid);
                    break;
                case 'emit_event':
                    $e->core->emit((string) $a['event_type'], $base + (array) ($a['payload'] ?? []), $uid);
                    break;
                case 'set_flag':
                    if (empty($inst->membership_id)) {
                        throw new \RuntimeException('还没有身份，不能设置限制标记');
                    }
                    $e->core->setFlag((int) $inst->membership_id, (string) $a['flag'], (bool) ($a['on'] ?? true), '流程 '.$inst->instance_no.' 自动动作');
                    break;
                case 'activate_role':
                    $e->core->activate((int) ($inst->membership_id ?? 0), app(EndEffects::class)->context($inst, $e));
                    break;
                case 'set_plan':
                    if (empty($inst->membership_id)) {
                        throw new \RuntimeException('还没有身份，不能设档位');
                    }
                    $e->core->applyPlanChange((int) $inst->membership_id, (string) ($a['plan_code'] ?? $inst->to_plan_code), (string) ($a['when'] ?? 'NOW'));
                    break;
                default:
                    // grant_gift / directory_on / directory_off / homepage_draft / tag：交给对应包
                    $e->core->emit('flow.action.'.$type, $base, $uid);
            }
            $results[] = ['type' => $type, 'ok' => true];
        }
        DB::table('pf_node_runs')->where('id', $run->id)->update(['data' => json_encode(['results' => $results], JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * 接收方：applicant 申请人 / super_admin 企业超管 / partner_admin / post:<code> 平台岗位成员 / user:<id> 指定平台人员。
     *
     * @return list<array<string, mixed>>
     */
    public function recipients(object $inst, array $to): array
    {
        $out = [];
        foreach ($to as $t) {
            $t = (string) $t;
            if ($t === 'applicant' && $inst->applicant_user_id) {
                $out[] = ['company_id' => (int) $inst->company_id, 'user_id' => (int) $inst->applicant_user_id];
            } elseif ($t === 'applicant' || $t === 'super_admin') {
                $out[] = ['company_id' => (int) $inst->company_id, 'role' => 'SUPER_ADMIN'];
            } elseif ($t === 'partner_admin') {
                $out[] = ['company_id' => (int) $inst->company_id, 'role' => 'PARTNER_ADMIN'];
            } elseif (str_starts_with($t, 'post:')) {
                $post = DB::table('pf_review_posts')->where('code', substr($t, 5))->first();
                foreach ($post === null ? [] : DB::table('pf_review_post_members')->where('post_id', $post->id)->pluck('user_id') as $uid) {
                    $out[] = ['company_id' => Engine::platformCompanyId(), 'user_id' => (int) $uid];
                }
            } elseif (str_starts_with($t, 'user:')) {
                $out[] = ['company_id' => Engine::platformCompanyId(), 'user_id' => (int) substr($t, 5)];
            }
        }

        return $out;
    }
}
