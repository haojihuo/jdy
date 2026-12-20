<?php

namespace App\Modules\Sandbox\Support;

use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 沙箱接口的访问判定（企业端 / 伙伴端共用 /api/v1/partner/sandbox/**）：
 *  - 客户企业：超管（F 的 customer_manage_roles，默认只有 super_admin）可看可发布可回滚；委托单指定的审核人可看；
 *  - 伙伴企业：参与这张委托的伙伴员工、或伙伴企业超管 / PARTNER_ADMIN 可看（看 lint 与发布结果），不能发布 / 回滚；
 *  - 委托会话（X-Delegate-Id）里一律拒绝：伙伴员工以委托身份进了客户企业，不能借这个身份审核 / 发布；
 *  - 不相干的企业：404（不暴露委托单是否存在）。
 */
final class Access
{
    public static function delegation(int $id): object
    {
        $d = Schema::hasTable('dlg_delegations') ? DB::table('dlg_delegations')->where('id', $id)->first() : null;
        if ($d === null) {
            throw new PartnerException('NOT_FOUND', '委托单不存在', 404);
        }

        return $d;
    }

    /** @return 'customer'|'partner' */
    public static function view(Request $r, object $d): string
    {
        self::noDelegate($r);
        $cid = (int) $r->attributes->get('company_id', 0);
        $uid = (int) $r->attributes->get('user_id', 0);
        if ($cid > 0 && $cid === (int) $d->customer_company_id) {
            if (self::isManager($r) || in_array($uid, array_map('intval', Clock::decode($d->reviewer_user_ids ?? null)), true) || self::staff($d, $uid, 'customer')) {
                return 'customer';
            }
            throw PartnerException::staffForbidden('只有企业超管或这张委托单的审核人能查看');
        }
        if ($cid > 0 && $cid === (int) ($d->partner_company_id ?? 0)) {
            $roles = (array) $r->attributes->get('partner_staff_roles', []);
            if (self::staff($d, $uid, 'partner') || array_intersect(['SUPER_ADMIN', 'PARTNER_ADMIN'], $roles) !== [] || $r->attributes->get('role') === 'super_admin') {
                return 'partner';
            }
            throw PartnerException::staffForbidden('只有参与这张委托的伙伴员工能查看');
        }

        throw new PartnerException('NOT_FOUND', '委托单不存在', 404);
    }

    /** 发布 / 回滚 / 改发布选项：只有客户企业的管理角色 */
    public static function manage(Request $r, object $d): void
    {
        if (self::view($r, $d) !== 'customer' || ! self::isManager($r)) {
            throw PartnerException::staffForbidden('只有客户企业超管能发布或回滚');
        }
    }

    private static function isManager(Request $r): bool
    {
        $roles = (array) config('delegation.customer_manage_roles', ['super_admin']);

        return in_array((string) $r->attributes->get('role', ''), $roles ?: ['super_admin'], true);
    }

    private static function staff(object $d, int $uid, string $side): bool
    {
        return $uid > 0 && Schema::hasTable('dlg_staff') && DB::table('dlg_staff')->where('delegation_id', $d->id)->where('user_id', $uid)->where('side', $side)->where('status', 'active')->exists();
    }

    private static function noDelegate(Request $r): void
    {
        if ((int) $r->attributes->get('delegate_id', 0) > 0) {
            throw PartnerException::staffForbidden('委托会话里不能查看审核与发布');
        }
    }
}
