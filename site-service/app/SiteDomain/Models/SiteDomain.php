<?php

namespace App\SiteDomain\Models;

use App\Site\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteDomain extends Model
{
    protected $table = 'site_domains';

    protected $guarded = ['id'];

    protected $hidden = ['claim_key', 'live_key'];

    protected $casts = [
        'company_id' => 'integer', 'site_id' => 'integer', 'is_primary' => 'boolean', 'error_retryable' => 'boolean',
        'attempts' => 'integer', 'dns_fail_days' => 'integer', 'cert_requests' => 'integer', 'cert_notice' => 'integer', 'dns_seen' => 'array',
        'txt_verified_at' => 'datetime', 'icp_declared_at' => 'datetime', 'icp_reviewed_at' => 'datetime', 'cname_since' => 'datetime',
        'cert_requested_at' => 'datetime', 'cert_expires_at' => 'datetime', 'cert_renewed_at' => 'datetime', 'remove_requested_at' => 'datetime',
        'whitelist_submitted_at' => 'datetime', 'checked_at' => 'datetime', 'activated_at' => 'datetime', 'next_run_at' => 'datetime',
    ];

    /** 官网机应该认的状态（开始建 CDN 以后、解绑 / 停用以前） */
    public const SERVED = ['cdn_creating', 'pending_cname', 'cert_issuing', 'active'];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function scopeKept(Builder $q): Builder
    {
        return $q->where('status', '<>', 'removed');
    }

    public function simulated(): bool
    {
        return $this->driver === 'fake';
    }

    public function txtHost(): string
    {
        return '_jdy-site.'.$this->domain;
    }

    public function txtValue(): string
    {
        return 'jdy-site-verify='.$this->txt_token;
    }

    public function isApex(): bool
    {
        return $this->domain === $this->zone;
    }

    /** 去掉主域名后的主机记录 */
    public function hostRecord(string $full): string
    {
        return $full === $this->zone ? '@' : substr($full, 0, -strlen('.'.$this->zone));
    }

    /** 过白状态是 CDN 给的英文词，只看清楚认识的；不认识的既不算等待也不算没通过，不挡流程 */
    public static function whitelistWaiting(?string $s): bool
    {
        return preg_match('/^(awaiting|pending|submitt|processing|reviewing|queued|checking|waiting)/', (string) $s) === 1;
    }

    public static function whitelistRejected(?string $s): bool
    {
        return preg_match('/(reject|fail|den(y|ied)|error|invalid|cancel|expired)/', (string) $s) === 1;
    }
}
