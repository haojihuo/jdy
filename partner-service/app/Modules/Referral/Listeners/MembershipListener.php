<?php

namespace App\Modules\Referral\Listeners;

use App\Modules\Core\Events\PartnerEvent;
use App\Modules\Referral\Binding\SubjectLinkage;

/**
 * 订阅 membership.*（A 的进程内事件；失败由 A 重派，本监听器幂等）：
 *   任何身份变化 → 重新判断主体是否有效（无效则停码）；
 *   已退出（to=EXITED）/ 清退（EXPELLED 标记）/ 主体被拉黑 → 没有别的在服务身份时，名下归属转孤儿、企业回新客线索池。
 */
final class MembershipListener
{
    public function handle(PartnerEvent $e): void
    {
        $p = $e->payload;
        $sid = (int) ($p['subject_id'] ?? $p['partner_id'] ?? 0);
        if ($sid <= 0) {
            return;
        }
        $to = strtoupper((string) ($p['to'] ?? ''));
        $flag = (string) ($p['flag'] ?? '');
        $on = (bool) ($p['on'] ?? false);
        $exit = $e->type === 'membership.exited' || $to === 'EXITED' || ($flag === 'EXPELLED' && $on);
        app(SubjectLinkage::class)->sync($sid, $exit);
    }
}
