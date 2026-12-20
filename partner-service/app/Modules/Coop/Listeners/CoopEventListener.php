<?php

namespace App\Modules\Coop\Listeners;

use App\Modules\Coop\Services\DirectoryService;
use App\Modules\Coop\Services\HomepageDraftService;
use App\Modules\Coop\Services\LinkageService;

/**
 * 订阅 A 的进程内事件（PartnerEvent）。只关心会影响名录与合作的：
 *  - membership.*（状态、套餐、能力、限制标记变化）→ 重算名录；平台冻结 → 冻结合作、解冻 → 恢复；已退出 / 清退 → 结束合作
 *  - membership.exit_requested → 处理并回报合作类义务（P1 §6）
 *  - 评分 / 标签 / 处罚（E 的 score.* partner.score.* penalty.*）→ 重算名录
 *  - flow.action.homepage_draft（入驻流程的「生成主页草稿」）→ 用申请资料预填主页草稿并提醒补全
 * 事件对象字段名以 A 为准；这里同时兼容 type/name/event 与 payload/data 两种写法。
 */
final class CoopEventListener
{
    public function handle(object $event): void
    {
        $type = (string) ($event->type ?? $event->name ?? $event->event ?? '');
        $p = (array) ($event->payload ?? $event->data ?? []);
        if ($type === '' || str_starts_with($type, 'coop.') || str_starts_with($type, 'chat.') || str_starts_with($type, 'lead.')) {
            return; // 自己发的事件不处理
        }
        $sid = (int) ($p['subject_id'] ?? $p['partner_id'] ?? 0);
        try {
            if ($type === 'flow.action.homepage_draft') {
                if ($sid) {
                    app(HomepageDraftService::class)->generate($sid, (string) ($p['instance_no'] ?? ''), (int) ($p['applicant_user_id'] ?? 0));
                }

                return;
            }
            if ($type === 'membership.exit_requested') {
                app(LinkageService::class)->exitRequested((int) ($p['membership_id'] ?? 0), $sid ?: null);

                return;
            }
            if (str_starts_with($type, 'membership.')) {
                if (! $sid) {
                    return;
                }
                $flags = (array) ($p['flags'] ?? []);
                $flag = (string) ($p['flag'] ?? '');
                $on = (bool) ($p['on'] ?? $p['value'] ?? false);
                $to = strtoupper((string) ($p['to'] ?? $p['status'] ?? ''));
                $link = app(LinkageService::class);
                $expelled = in_array('EXPELLED', $flags, true) || ($flag === 'EXPELLED' && $on);
                $mid = (int) ($p['membership_id'] ?? 0);
                // 退出 / 清退只在主体没有别的可接合作身份时才结束合作
                if (($to === 'EXITED' || $expelled) && ! $link->hasOtherCollabMembership($sid, $mid ?: null)) {
                    $link->endSubject($sid, $expelled ? 'partner_expelled' : 'partner_exited');

                    return;
                }
                if (($flag === 'PLATFORM_FROZEN' && $on) || in_array('PLATFORM_FROZEN', $flags, true)) {
                    $link->freezeSubject($sid, '伙伴被平台冻结');

                    return;
                }
                if ($flag === 'PLATFORM_FROZEN' && ! $on) {
                    $link->unfreezeSubject($sid);

                    return;
                }
                app(DirectoryService::class)->recompute($sid);

                return;
            }
            if ($sid && (str_starts_with($type, 'score.') || str_starts_with($type, 'partner.score') || str_starts_with($type, 'partner.band')
                || str_starts_with($type, 'partner.tag') || str_starts_with($type, 'penalty.') || str_starts_with($type, 'partner.plan'))) {
                app(DirectoryService::class)->recompute($sid);
            }
        } catch (\Throwable $e) {
            // 监听失败不影响发事件的一方；每天 02:00 全量重算兜底
            report($e);
        }
    }
}
