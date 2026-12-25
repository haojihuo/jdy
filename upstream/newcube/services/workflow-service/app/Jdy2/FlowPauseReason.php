<?php

namespace App\Jdy2;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * jdy2 overlay 新增文件（2026-12-25）：审批找不到人停住时，把「因为谁没设、去哪里设、设好后怎么办」说清楚。
 *
 * 只读组织表推原因，不改审批引擎、不改单子；推不出来就只说「找不到审批人」。
 * 找部门的办法和引擎的 DeptLeaderResolver 一致：从发起人的主部门往上数，层数不够就停在最顶层。
 */
final class FlowPauseReason
{
    /**
     * @param  array<string, mixed>|null  $node
     * @param  string  $where  「走不动的单子」在哪儿，写进给管理员的话里
     * @return array{why: string, admin: string, me: string, cause: string} why 接在「找不到审批人」后面，可能是空串；
     *   cause：同一个应用里 cause 一样的就是同一件事没设好，通知只发一次（FlowNotifier::once）
     */
    public static function of(FlowNotifyContext $ctx, object $inst, ?array $node, string $where): array
    {
        $approver = is_array($node['approver'] ?? null) ? $node['approver'] : [];
        $mode = (string) ($approver['mode'] ?? '');
        $back = "再到{$where}把它退回给发起人。发起人打开单子重新提交一次就会从头审，不用重填。";
        $me = '管理员处理好后会退回给你，你打开单子再提交一次就行，填过的内容都在。';
        $step = 'step:'.(int) $inst->column_id.':'.(string) ($node['id'] ?? '');
        try {
            if ($mode === 'deptLeader') {
                $who = $ctx->userName((int) $inst->initiator_id);
                $dept = self::dept($ctx->conn, (int) $inst->initiator_id, max(1, (int) ($approver['deptLeaderLevel'] ?? 1)));

                return $dept === null
                    ? ['cause' => 'user:'.(int) $inst->initiator_id, 'why' => "因为{$who}还没有分到部门", 'admin' => "请先到「组织权限 / 内部组织」把{$who}放进部门，并给部门设好「部门负责人」；{$back}", 'me' => $me]
                    : ['cause' => 'dept:'.$dept[0], 'why' => "因为「{$dept[1]}」没有设部门负责人", 'admin' => "请先到「组织权限 / 内部组织」给「{$dept[1]}」设好「部门负责人」；{$back}", 'me' => $me];
            }
            if ($mode === 'memberField') {
                $label = trim((string) ($approver['memberFieldLabel'] ?? ''));
                $label = $label === '' ? '审批人' : $label;

                return ['cause' => $step, 'why' => "因为单子上的「{$label}」没有选人，或者选的人已经离职",
                    'admin' => "请到{$where}把它退回给发起人，让对方选好「{$label}」再重新提交。",
                    'me' => "管理员退回给你以后，请选好「{$label}」再重新提交。"];
            }
        } catch (Throwable) {
        }

        // 单子按提交那一刻的审批设置走：改了设置以后退回重交，用的还是原来那位审批人，得撤回再交才会用新的
        return ['cause' => $step, 'why' => '', 'admin' => '请到「流转设置」把这一步的审批人改好，再让发起人撤回这张单子重新提交（退回重交的话，用的还是原来的审批人）。',
            'me' => '管理员改好审批人后，请撤回这张单子再重新提交。'];
    }

    /** 引擎去找负责人的那个部门；发起人没有部门时为 null @return array{0: int, 1: string}|null */
    private static function dept(string $conn, int $userId, int $level): ?array
    {
        $db = DB::connection($conn);
        $me = $db->table('iam_user')->where('user_id', $userId)->whereNull('deleted_at')->first(['id', 'primary_dept_id']);
        $id = (int) ($me->primary_dept_id ?? 0);
        if ($me !== null && $id <= 0) {
            $id = (int) $db->table('org_user_dept')->where('iam_user_id', $me->id)->orderByDesc('is_primary')->orderBy('id')->value('dept_id');
        }
        if ($id <= 0) {
            return null;
        }
        $path = array_values(array_filter(array_map('intval', explode('/', (string) $db->table('org_dept')->where('id', $id)->value('path')))));
        $chain = array_reverse($path);
        if ($chain === []) {
            for ($at = $id; $at > 0 && ! in_array($at, $chain, true) && count($chain) < 32;) {
                $chain[] = $at;
                $at = (int) $db->table('org_dept')->where('id', $at)->value('parent_id');
            }
        }
        $at = $chain[min($level, count($chain)) - 1];
        $name = trim((string) $db->table('org_dept')->where('id', $at)->value('name'));

        return [$at, $name !== '' ? $name : '发起人的部门'];
    }
}
