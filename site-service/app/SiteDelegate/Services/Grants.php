<?php

namespace App\SiteDelegate\Services;

use App\Site\Support\SiteActor;
use App\Site\Support\SiteException;
use App\SiteDelegate\Models\DelegateGrant;
use App\SiteDelegate\Models\DelegatePublishRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 代建授权的生命周期（J5）：客户在「授权管理」里对「官网建设」服务单的服务商授予 / 续期 / 撤销 / 改「允许直接发布」；
 * 服务商在伙伴中心看自己的代建项目、指派员工、主动结束。
 *
 * 规则：
 *   - 只能授权给本企业**有官网建设服务单**的服务商（market 内部口查），服务商必须是正常伙伴（partner-service 查）；
 *   - 期限 1–30 天，续期 = 从现在起再给 1–30 天（不叠加，永远 ≤ 30 天）；撤销立即生效（每个代建请求都查库，不缓存）；
 *   - 同一服务商同时只有一张生效授权；同一企业同时最多 max_active_per_company 张；
 *   - 撤销 / 服务商退出时，未处理的发布申请一并作废。
 */
class Grants
{
    public function __construct(
        private readonly PartnerCheck $partners,
        private readonly MarketSiteBuild $market,
        private readonly SiteCore $core,
    ) {}

    public static function find(string $grantNo): ?DelegateGrant
    {
        if (preg_match('/^SD[0-9A-Z]{8,30}$/', $grantNo) !== 1) {
            return null;
        }

        return DelegateGrant::query()->where('grant_no', $grantNo)->first();
    }

    public static function newNo(string $prefix): string
    {
        return $prefix.CarbonImmutable::now()->format('ymd').strtoupper(Str::random(10));
    }

    // ───────────────────────── 企业端 ─────────────────────────

    /** @return list<array<string, mixed>> */
    public function listForCompany(int $companyId): array
    {
        $rows = DelegateGrant::query()->where('company_id', $companyId)->orderByDesc('id')->limit(100)->get();
        $pending = DelegatePublishRequest::query()->where('company_id', $companyId)->where('status', 'pending')
            ->selectRaw('grant_id, count(*) as n')->groupBy('grant_id')->pluck('n', 'grant_id');

        return $rows->map(fn (DelegateGrant $g) => self::shape($g) + ['pending_publish' => (int) ($pending[$g->id] ?? 0)])->values()->all();
    }

    /**
     * 可以授权的服务商：本企业的「官网建设」服务单（退款关闭 / 终止的除外），标出已有的生效授权。
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(int $companyId): array
    {
        $active = DelegateGrant::query()->where('company_id', $companyId)->where('grantee_type', DelegateGrant::GRANTEE_PARTNER)->where('status', 'active')
            ->where('expires_at', '>', now())->get()->keyBy('partner_subject_id');
        $out = [];
        foreach ($this->market->workOrders($companyId) as $w) {
            if (in_array($w['status'], ['CLOSED_REFUNDED', 'TERMINATED'], true)) {
                continue;
            }
            $g = $active[$w['owner_partner_id']] ?? null;
            $out[] = $w + ['active_grant_no' => $g?->grant_no];
        }

        return $out;
    }

    /** @param  array{work_order_no: string, days?: int, allow_direct_publish?: bool, note?: ?string}  $in */
    public function create(int $companyId, int $userId, SiteActor $actor, array $in): DelegateGrant
    {
        $wo = null;
        foreach ($this->market->workOrders($companyId) as $w) {
            if ($w['wo_no'] === (string) $in['work_order_no']) {
                $wo = $w;
                break;
            }
        }
        if ($wo === null || in_array($wo['status'], ['CLOSED_REFUNDED', 'TERMINATED'], true)) {
            throw new SiteException(422, 'SITE_DELEGATE_NO_ORDER', '没有找到这张「官网建设」服务单（或已关闭），请先在应用市场购买官网建设服务');
        }
        if ($wo['owner_company_id'] <= 0 || $wo['owner_company_id'] === $companyId) {
            throw new SiteException(422, 'SITE_DELEGATE_NO_ORDER', '这张服务单是平台自营服务，不需要授权服务商');
        }
        $p = $this->partners->forCompany($wo['owner_company_id']);
        if (! $p['ok']) {
            throw new SiteException(422, 'SITE_DELEGATE_PARTNER_INVALID', '该服务商当前不是正常状态的合作伙伴，不能授权');
        }
        if ($p['subject_id'] > 0 && $p['subject_id'] !== $wo['owner_partner_id']) {
            throw new SiteException(422, 'SITE_DELEGATE_PARTNER_INVALID', '服务单的服务商与伙伴身份对不上，请联系平台');
        }
        $days = $this->days($in['days'] ?? null);

        $grant = DB::transaction(function () use ($companyId, $userId, $wo, $p, $days, $in) {
            $live = DelegateGrant::query()->where('company_id', $companyId)->where('grantee_type', DelegateGrant::GRANTEE_PARTNER)
                ->where('status', 'active')->where('expires_at', '>', now())->lockForUpdate()->get();
            if ($live->firstWhere('partner_subject_id', $wo['owner_partner_id']) !== null) {
                throw new SiteException(409, 'SITE_DELEGATE_EXISTS', '已经给这家服务商授权过，可以直接续期');
            }
            if ($live->count() >= (int) config('site_delegate.max_active_per_company', 3)) {
                throw new SiteException(409, 'SITE_DELEGATE_TOO_MANY', '同时生效的代建授权已达上限，请先撤销不用的');
            }
            $now = CarbonImmutable::now();

            return DelegateGrant::query()->create([
                'grant_no' => self::newNo('SD'),
                'grantee_type' => DelegateGrant::GRANTEE_PARTNER,
                'company_id' => $companyId,
                'company_name' => $this->core->displayName($this->core->siteOf($companyId)),
                'partner_subject_id' => $wo['owner_partner_id'],
                'partner_company_id' => $wo['owner_company_id'],
                'partner_name' => $p['name'] !== '' ? $p['name'] : null,
                'work_order_no' => $wo['wo_no'],
                'work_order_title' => $wo['title'] !== '' ? $wo['title'] : null,
                'scope' => 'website:*',
                'status' => 'active',
                'allow_direct_publish' => (bool) ($in['allow_direct_publish'] ?? false),
                'note' => isset($in['note']) && $in['note'] !== null ? mb_substr(self::clean((string) $in['note']), 0, 200) : null,
                'starts_at' => $now,
                'expires_at' => $now->addDays($days),
                'granted_by' => $userId,
            ]);
        });
        DelegateAudit::record($actor, 'grant', $this->core->siteOf($companyId), $grant, ['days' => $days, 'allow_direct_publish' => $grant->allow_direct_publish, 'work_order_no' => $grant->work_order_no]);

        return $grant;
    }

    public function renew(int $companyId, string $grantNo, mixed $days, SiteActor $actor): DelegateGrant
    {
        $grant = $this->ownedByCompany($companyId, $grantNo);
        if ($grant->status !== 'active') {
            throw new SiteException(409, 'SITE_DELEGATE_REVOKED', '授权已撤销，不能续期；需要的话请重新授权');
        }
        if ($grant->isPartner()) {
            $p = $this->partners->forCompany((int) $grant->partner_company_id);
            if (! $p['ok']) {
                throw new SiteException(422, 'SITE_DELEGATE_PARTNER_INVALID', '该服务商当前不是正常状态的合作伙伴，不能续期');
            }
        }
        $d = $this->days($days);
        $grant->forceFill(['expires_at' => CarbonImmutable::now()->addDays($d), 'renew_count' => (int) $grant->renew_count + 1])->save();
        DelegateAudit::record($actor, 'renew', $this->core->siteOf($companyId), $grant, ['days' => $d]);

        return $grant->refresh();
    }

    public function setDirectPublish(int $companyId, string $grantNo, bool $allow, SiteActor $actor): DelegateGrant
    {
        $grant = $this->ownedByCompany($companyId, $grantNo);
        if (! $grant->isEffective()) {
            throw new SiteException(409, 'SITE_DELEGATE_INACTIVE', '授权已失效');
        }
        if ($grant->isPlatformStaff()) {
            throw new SiteException(422, 'SITE_INVALID', '平台协助只改草稿、不发布，没有「允许直接发布」这一项');
        }
        $grant->forceFill(['allow_direct_publish' => $allow])->save();
        DelegateAudit::record($actor, 'direct_publish', $this->core->siteOf($companyId), $grant, ['allow' => $allow]);

        return $grant->refresh();
    }

    public function revoke(int $companyId, string $grantNo, string $reason, SiteActor $actor): DelegateGrant
    {
        $grant = $this->ownedByCompany($companyId, $grantNo);

        return $this->end($grant, 'tenant', $actor->userId, $reason, $actor);
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function accessLogs(int $companyId, string $grantNo, int $page, int $size): array
    {
        $grant = $this->ownedByCompany($companyId, $grantNo);
        $q = DB::table('site_delegate_access_logs')->where('grant_id', $grant->id)->where('company_id', $companyId);
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('id')->forPage(max(1, $page), min(100, max(1, $size)))->get();

        return ['total' => $total, 'items' => $rows->map(fn ($r) => [
            'id' => (int) $r->id, 'user_id' => (int) $r->user_id, 'method' => (string) $r->method, 'path' => (string) $r->path,
            'status' => (int) $r->status, 'result' => $r->result, 'ip' => $r->ip, 'created_at' => self::iso($r->created_at),
        ])->all()];
    }

    // ───────────────────────── 平台员工代客调整（FD7，Q3.md §5.3；S5 走这条链路）─────────────────────────

    /**
     * 企业超管授权平台员工协助调整官网（≤ 30 天、可续期、随时撤销）。同一企业同时只有一张生效的平台授权；
     * 不需要服务单、不占服务商授权的名额；平台员工只能从平台端入口（平台身份 + ops 权限点 + 2FA）用它改**草稿**，不发布。
     *
     * @param  array{days?: int|null, note?: ?string}  $in
     */
    public function createForPlatform(int $companyId, int $userId, SiteActor $actor, array $in): DelegateGrant
    {
        $days = $this->days($in['days'] ?? null);
        $grant = DB::transaction(function () use ($companyId, $userId, $days, $in) {
            $live = DelegateGrant::query()->where('company_id', $companyId)->where('grantee_type', DelegateGrant::GRANTEE_PLATFORM)
                ->where('status', 'active')->where('expires_at', '>', now())->lockForUpdate()->first();
            if ($live !== null) {
                throw new SiteException(409, 'SITE_DELEGATE_EXISTS', '已经授权过平台协助，可以直接续期');
            }
            $now = CarbonImmutable::now();

            return DelegateGrant::query()->create([
                'grant_no' => self::newNo('SD'),
                'grantee_type' => DelegateGrant::GRANTEE_PLATFORM,
                'company_id' => $companyId,
                'company_name' => $this->core->displayName($this->core->siteOf($companyId)),
                'partner_subject_id' => 0,
                'partner_company_id' => 0,
                'partner_name' => '平台客服（官网协助）',
                'scope' => 'website:*',
                'status' => 'active',
                'allow_direct_publish' => false,
                'note' => isset($in['note']) && $in['note'] !== null ? mb_substr(self::clean((string) $in['note']), 0, 200) : null,
                'starts_at' => $now,
                'expires_at' => $now->addDays($days),
                'granted_by' => $userId,
            ]);
        });
        DelegateAudit::record($actor, 'grant', $this->core->siteOf($companyId), $grant, ['days' => $days, 'grantee_type' => DelegateGrant::GRANTEE_PLATFORM]);

        return $grant;
    }

    /** 该企业当前生效的平台协助授权（每次查库：撤销 / 过期立即失效） */
    public static function activePlatformGrant(int $companyId): ?DelegateGrant
    {
        if ($companyId <= 0) {
            return null;
        }

        return DelegateGrant::query()->where('company_id', $companyId)->where('grantee_type', DelegateGrant::GRANTEE_PLATFORM)
            ->where('status', 'active')->where('expires_at', '>', now())->orderByDesc('id')->first();
    }

    /** @return list<DelegateGrant> 该企业最近的平台协助授权（含已失效，给平台端看） */
    public static function platformGrants(int $companyId, int $limit = 10): array
    {
        return DelegateGrant::query()->where('company_id', $companyId)->where('grantee_type', DelegateGrant::GRANTEE_PLATFORM)
            ->orderByDesc('id')->limit($limit)->get()->all();
    }

    /** 访问记录（客户在「授权管理」里看）：代建通道（DelegateIdentity）与平台端代客调整（S5）共用 */
    public static function logAccess(DelegateGrant $grant, int $userId, string $method, string $path, int $status, ?string $result, ?string $ip, ?string $requestId): void
    {
        try {
            DB::table('site_delegate_access_logs')->insert([
                'grant_id' => (int) $grant->id,
                'company_id' => (int) $grant->company_id,
                'partner_subject_id' => (int) $grant->partner_subject_id,
                'user_id' => $userId,
                'method' => substr(strtoupper($method), 0, 8),
                'path' => mb_substr('/'.ltrim($path, '/'), 0, 200),
                'status' => max(0, min(999, $status)),
                'result' => $result !== null ? mb_substr($result, 0, 32) : null,
                'ip' => $ip !== null && $ip !== '' ? mb_substr($ip, 0, 64) : null,
                'request_id' => $requestId !== null && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $requestId) === 1 ? $requestId : null,
                'created_at' => now(),
            ]);
            DB::table('site_delegate_grants')->where('id', $grant->id)->update(['last_used_at' => now()]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('site_delegate.access_log_failed', ['error' => class_basename($e)]);
        }
    }

    // ───────────────────────── 服务商端 ─────────────────────────

    /**
     * 服务商的代建项目：本服务商企业收到的授权（生效的在前，失效的只给最近 90 天）。管理员看全部，员工只看指派给自己的。
     *
     * @return list<array<string, mixed>>
     */
    public function listForPartner(int $partnerCompanyId, int $userId, string $role): array
    {
        $rows = DelegateGrant::query()->where('partner_company_id', $partnerCompanyId)->where('grantee_type', DelegateGrant::GRANTEE_PARTNER)
            ->where(fn ($q) => $q->where('status', 'active')->orWhere('updated_at', '>', now()->subDays(90)))
            ->orderByDesc('id')->limit(200)->get();
        $out = [];
        foreach ($rows as $g) {
            if (! $g->allowsPartnerUser($userId, $role)) {
                continue;
            }
            $site = $this->core->siteOf((int) $g->company_id);
            $row = self::shape($g, true);
            $row['company_name'] = $this->core->displayName($site) ?? $g->company_name ?? ('企业 #'.$g->company_id);
            $row['site'] = $site !== null ? ['id' => (int) $site->id, 'slug' => (string) $site->slug, 'status' => (string) $site->status] : null;
            $row['publish_requests'] = DelegatePublishRequest::query()->where('grant_id', $g->id)->orderByDesc('id')->limit(5)->get()
                ->map(fn (DelegatePublishRequest $r) => PublishRequests::shape($r))->all();
            $out[] = $row;
        }
        usort($out, static fn ($a, $b) => [$a['effective_status'] !== 'active', -$a['id']] <=> [$b['effective_status'] !== 'active', -$b['id']]);

        return $out;
    }

    /** 服务商侧拿授权：必须是发给本服务商企业的，且当前用户可用（管理员 / 被指派） */
    public function forPartner(int $partnerCompanyId, int $userId, string $role, string $grantNo): DelegateGrant
    {
        $grant = self::find($grantNo);
        if ($grant === null || $grant->isPlatformStaff() || (int) $grant->partner_company_id !== $partnerCompanyId || ! $grant->allowsPartnerUser($userId, $role)) {
            throw new SiteException(404, 'SITE_DELEGATE_NOT_FOUND', '代建项目不存在或没有分配给你');
        }

        return $grant;
    }

    /** @param  list<mixed>  $userIds */
    public function setAssignees(int $partnerCompanyId, string $role, string $grantNo, array $userIds, SiteActor $actor): DelegateGrant
    {
        if (! in_array($role, ['super_admin', 'admin'], true)) {
            throw SiteException::forbidden('SITE_DELEGATE_PARTNER_ADMIN_ONLY', '只有服务商企业的管理员能指派员工');
        }
        $grant = $this->forPartner($partnerCompanyId, $actor->userId, $role, $grantNo);
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $i): bool => $i > 0)));
        if (count($ids) > 20) {
            throw new SiteException(422, 'SITE_INVALID', '最多指派 20 人');
        }
        $grant->forceFill(['assignee_user_ids' => $ids])->save();
        DelegateAudit::record($actor, 'assignees', $this->core->siteOf((int) $grant->company_id), $grant, ['count' => count($ids)]);

        return $grant->refresh();
    }

    public function partnerLeave(int $partnerCompanyId, string $role, string $grantNo, string $reason, SiteActor $actor): DelegateGrant
    {
        if (! in_array($role, ['super_admin', 'admin'], true)) {
            throw SiteException::forbidden('SITE_DELEGATE_PARTNER_ADMIN_ONLY', '只有服务商企业的管理员能结束代建授权');
        }
        $grant = $this->forPartner($partnerCompanyId, $actor->userId, $role, $grantNo);

        return $this->end($grant, 'partner', $actor->userId, $reason, $actor);
    }

    // ───────────────────────── 内部 ─────────────────────────

    private function end(DelegateGrant $grant, string $side, int $userId, string $reason, SiteActor $actor): DelegateGrant
    {
        if ($grant->status !== 'active') {
            return $grant;
        }
        DB::transaction(function () use ($grant, $side, $userId, $reason): void {
            $grant->forceFill(['status' => 'revoked', 'revoked_at' => now(), 'revoked_by' => $userId, 'revoked_side' => $side,
                'revoke_reason' => mb_substr(self::clean($reason), 0, 200) ?: null])->save();
            DelegatePublishRequest::query()->where('grant_id', $grant->id)->where('status', 'pending')
                ->update(['status' => 'cancelled', 'reason' => '授权已结束', 'decided_at' => now(), 'updated_at' => now()]);
        });
        DelegateAudit::record($actor, $side === 'partner' ? 'leave' : 'revoke', $this->core->siteOf((int) $grant->company_id), $grant, ['reason' => mb_substr($reason, 0, 100)]);

        return $grant->refresh();
    }

    private function ownedByCompany(int $companyId, string $grantNo): DelegateGrant
    {
        $grant = self::find($grantNo);
        if ($grant === null || (int) $grant->company_id !== $companyId) {
            throw new SiteException(404, 'SITE_DELEGATE_NOT_FOUND', '授权不存在');
        }

        return $grant;
    }

    private function days(mixed $days): int
    {
        $max = (int) config('site_delegate.max_days', 30);
        if ($days === null || $days === '') {
            return min($max, (int) config('site_delegate.default_days', 14));
        }
        if (! is_numeric($days) || (int) $days != $days || (int) $days < 1 || (int) $days > $max) {
            throw new SiteException(422, 'SITE_INVALID', '授权天数只能是 1–'.$max.' 天', ['errors' => [['path' => 'days', 'code' => 'range', 'message' => '1–'.$max.' 天']]]);
        }

        return (int) $days;
    }

    private static function clean(string $s): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $s));
    }

    public static function iso(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : (string) $v)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    public static function shape(DelegateGrant $g, bool $forPartner = false): array
    {
        $eff = $g->effectiveStatus();
        $out = [
            'id' => (int) $g->id,
            'grant_no' => (string) $g->grant_no,
            'grantee_type' => $g->isPlatformStaff() ? DelegateGrant::GRANTEE_PLATFORM : DelegateGrant::GRANTEE_PARTNER,
            'company_id' => (int) $g->company_id,
            'partner_subject_id' => (int) $g->partner_subject_id,
            'partner_name' => $g->partner_name,
            'work_order_no' => $g->work_order_no,
            'work_order_title' => $g->work_order_title,
            'scope' => (string) $g->scope,
            'status' => (string) $g->status,
            'effective_status' => $eff,
            'allow_direct_publish' => (bool) $g->allow_direct_publish,
            'note' => $g->note,
            'starts_at' => self::iso($g->starts_at),
            'expires_at' => self::iso($g->expires_at),
            'remaining_seconds' => $eff === 'active' ? max(0, $g->expires_at->getTimestamp() - time()) : 0,
            'renew_count' => (int) $g->renew_count,
            'revoked_at' => self::iso($g->revoked_at),
            'revoked_side' => $g->revoked_side,
            'revoke_reason' => $g->revoke_reason,
            'last_used_at' => self::iso($g->last_used_at),
            'created_at' => self::iso($g->created_at),
        ];
        if ($forPartner) {
            $out['assignee_user_ids'] = $g->assignees();
        } else {
            $out['partner_company_id'] = (int) $g->partner_company_id;
            $out['granted_by'] = (int) $g->granted_by;
        }

        return $out;
    }
}
