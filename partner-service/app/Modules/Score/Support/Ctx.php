<?php

namespace App\Modules\Score\Support;

use App\Http\Middleware\PartnerContext;
use App\Support\PartnerException;
use Illuminate\Http\Request;

/** 请求上下文（A 的 gateway.token + partner.context 放进 attributes 的值） */
final class Ctx
{
    public static function company(Request $r): int
    {
        return (int) $r->attributes->get('company_id', 0);
    }

    public static function user(Request $r): int
    {
        return (int) $r->attributes->get('user_id', 0);
    }

    public static function role(Request $r): string
    {
        return (string) $r->attributes->get('role', 'member');
    }

    /**
     * 伙伴端：当前企业的伙伴主体（企业主体要求团队角色；自然人主体就是本人）。
     * @param list<string> $staff 允许的团队角色（SUPER_ADMIN 恒允许）
     */
    public static function partner(Request $r, array $staff = ['PARTNER_ADMIN', 'COOP_MANAGER']): array
    {
        $s = $r->attributes->get('partner_subject');
        if (is_array($s)) {
            PartnerContext::requireStaff($r, ...$staff);

            return $s;
        }
        $p = $r->attributes->get('partner_person');
        if (is_array($p)) {
            return $p;
        }
        throw PartnerException::notFound();
    }

    /** 伙伴端 membership_id 校验：必须属于当前主体；不传取第一个在世身份 */
    public static function membership(Request $r, array $subject): object
    {
        $mid = (int) $r->input('membership_id', 0);
        $q = \Illuminate\Support\Facades\DB::table('pt_memberships')->where('subject_id', $subject['id']);
        $m = $mid > 0 ? (clone $q)->where('id', $mid)->first()
            : (clone $q)->whereIn('status', \App\Modules\Score\Services\ScoreEngine::LIVE)->whereNotNull('activated_at')->orderBy('id')->first();
        if ($m === null) {
            throw PartnerException::notFound('身份不存在或还没有生效');
        }

        return $m;
    }

    public static function page(Request $r): array
    {
        return [max(1, (int) $r->input('page', 1)), min(100, max(1, (int) $r->input('per_page', 20)))];
    }

    /** @param \Illuminate\Database\Query\Builder $q */
    public static function paged($q, Request $r, callable $map): array
    {
        [$page, $per] = self::page($r);
        $total = (clone $q)->count();
        $items = $q->forPage($page, $per)->get()->map($map)->all();

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $per];
    }
}
