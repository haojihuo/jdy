<?php

namespace App\Modules\Referral\Codes;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 主体能不能推广 / 被绑定（D2 + 方案 §2.2 判定第 5 条）：
 *   有效 = 主体没被拉黑，且至少有一个 ACTIVE / GRACE 身份，该身份没被 PLATFORM_FROZEN / EXPELLED。
 *   在服务 = 没拉黑，且有 ACTIVE / GRACE / SUSPENDED / DEACTIVATED 身份（退出中 / 已退出 / 未开通的不算）——用来判断「转孤儿」。
 */
final class SubjectGate
{
    public const VALID_STATUSES = ['ACTIVE', 'GRACE'];

    public const SERVING_STATUSES = ['ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED'];

    public const BLOCKING_FLAGS = ['PLATFORM_FROZEN', 'EXPELLED'];

    /** 有效时返回用来记归属的身份 id（ACTIVE 优先），否则 null */
    public static function validMembership(int $subjectId): ?int
    {
        $s = DB::table('pt_subjects')->where('id', $subjectId)->first(['id', 'status']);
        if ($s === null || $s->status === 'BLACKLISTED') {
            return null;
        }
        $rows = DB::table('pt_memberships')->where('subject_id', $subjectId)->whereIn('status', self::VALID_STATUSES)
            ->orderByRaw("CASE WHEN status = 'ACTIVE' THEN 0 ELSE 1 END")->orderBy('id')->get(['id', 'hold_flags']);
        foreach ($rows as $m) {
            if (array_intersect(self::BLOCKING_FLAGS, array_map('strval', Clock::decode($m->hold_flags))) === []) {
                return (int) $m->id;
            }
        }

        return null;
    }

    public static function valid(int $subjectId): bool
    {
        return self::validMembership($subjectId) !== null;
    }

    public static function blacklisted(int $subjectId): bool
    {
        return DB::table('pt_subjects')->where('id', $subjectId)->value('status') === 'BLACKLISTED';
    }

    public static function serving(int $subjectId): bool
    {
        if (self::blacklisted($subjectId)) {
            return false;
        }
        foreach (DB::table('pt_memberships')->where('subject_id', $subjectId)->whereIn('status', self::SERVING_STATUSES)->get(['hold_flags']) as $m) {
            if (! in_array('EXPELLED', array_map('strval', Clock::decode($m->hold_flags)), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 对外展示用的资料：只取「已审核通过」的主页版本（品牌名、Logo、slogan，D6），没有就退回名录名 / 主体名。
     *
     * @return array{subject_id:int, display_name:string, brand_name:?string, logo_file_id:?string, slogan:?string, company_id:?int, user_id:?int}
     */
    public static function profile(int $subjectId): array
    {
        $s = DB::table('pt_subjects')->where('id', $subjectId)->first(['id', 'display_name', 'company_id', 'user_id']);
        $v = null;
        $live = DB::table('pd_profiles')->where('subject_id', $subjectId)->value('live_version_id');
        if ($live) {
            $v = DB::table('pd_profile_versions')->where('id', $live)->where('status', 'approved')->first(['brand_name', 'logo_file_id', 'slogan']);
        }
        $v ??= DB::table('pd_profile_versions')->where('subject_id', $subjectId)->where('status', 'approved')->orderByDesc('reviewed_at')->orderByDesc('id')
            ->first(['brand_name', 'logo_file_id', 'slogan']);
        $listing = DB::table('pd_listings')->where('subject_id', $subjectId)->value('name');
        $brand = $v && trim((string) $v->brand_name) !== '' ? trim((string) $v->brand_name) : null;

        return [
            'subject_id' => $subjectId,
            'display_name' => $brand ?? (trim((string) $listing) !== '' ? (string) $listing : ((string) ($s->display_name ?? '') !== '' ? (string) $s->display_name : '服务商 #'.$subjectId)),
            'brand_name' => $brand,
            'logo_file_id' => $v && $v->logo_file_id ? (string) $v->logo_file_id : null,
            'slogan' => $v && trim((string) $v->slogan) !== '' ? (string) $v->slogan : null,
            'company_id' => $s && $s->company_id !== null ? (int) $s->company_id : null,
            'user_id' => $s && $s->user_id !== null ? (int) $s->user_id : null,
        ];
    }

    public static function displayName(int $subjectId): string
    {
        return self::profile($subjectId)['display_name'];
    }
}
