<?php

namespace App\SiteDelegate\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * 代建授权（site_delegate_grants）。生效 = status=active 且 expires_at 在未来；过期不靠定时任务，每次按时间算（过期后立即失效）。
 *
 * @property int $id
 * @property string $grant_no
 * @property string $grantee_type partner / platform_staff（FD7）
 * @property int $company_id
 * @property int $partner_subject_id
 * @property int $partner_company_id
 * @property string $status
 * @property bool $allow_direct_publish
 * @property ?array $assignee_user_ids
 * @property \Illuminate\Support\Carbon $expires_at
 */
class DelegateGrant extends Model
{
    protected $table = 'site_delegate_grants';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'partner_subject_id' => 'integer',
        'partner_company_id' => 'integer',
        'allow_direct_publish' => 'boolean',
        'assignee_user_ids' => 'array',
        'renew_count' => 'integer',
        'granted_by' => 'integer',
        'revoked_by' => 'integer',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    public const GRANTEE_PARTNER = 'partner';

    public const GRANTEE_PLATFORM = 'platform_staff';

    /** 平台员工代客调整的授权（S5 走这条链路；服务商通道一律不认） */
    public function isPlatformStaff(): bool
    {
        return (string) ($this->grantee_type ?? self::GRANTEE_PARTNER) === self::GRANTEE_PLATFORM;
    }

    public function isPartner(): bool
    {
        return ! $this->isPlatformStaff();
    }

    public function effectiveStatus(?CarbonImmutable $now = null): string
    {
        if ($this->status !== 'active') {
            return $this->status;
        }
        $now ??= CarbonImmutable::now();

        return $this->expires_at !== null && $this->expires_at->getTimestamp() > $now->getTimestamp() ? 'active' : 'expired';
    }

    public function isEffective(): bool
    {
        return $this->effectiveStatus() === 'active';
    }

    /** @return list<int> */
    public function assignees(): array
    {
        return array_values(array_unique(array_filter(array_map('intval', (array) ($this->assignee_user_ids ?? [])), static fn (int $i): bool => $i > 0)));
    }

    /** 服务商企业里谁能用：超管 / 管理员，或被指派的员工 */
    public function allowsPartnerUser(int $userId, string $role): bool
    {
        if ($userId <= 0 || $this->isPlatformStaff()) {
            return false;
        }

        return in_array($role, ['super_admin', 'admin'], true) || in_array($userId, $this->assignees(), true);
    }
}
