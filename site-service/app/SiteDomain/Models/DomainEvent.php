<?php

namespace App\SiteDomain\Models;

use App\Site\Support\SiteActor;
use App\SiteDomain\Support\Redact;
use Illuminate\Database\Eloquent\Model;

/** 操作和状态流水。message 一律脱敏后再存。 */
class DomainEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'site_domain_events';

    protected $guarded = ['id'];

    protected $casts = ['created_at' => 'datetime'];

    public static function log(?SiteDomain $d, string $action, ?string $message = null, ?SiteActor $actor = null, ?string $from = null, ?string $to = null, ?string $errorCode = null): void
    {
        self::query()->create([
            'domain_id' => $d?->id, 'company_id' => $d?->company_id, 'domain' => $d?->domain, 'action' => mb_substr($action, 0, 40),
            'from_status' => $from, 'to_status' => $to, 'actor_type' => $actor?->type ?? 'system', 'actor_user_id' => $actor?->userId ?: null,
            'error_code' => $errorCode, 'message' => $message === null ? null : mb_substr(Redact::text($message), 0, 500),
        ]);
    }
}
