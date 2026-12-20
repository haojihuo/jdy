<?php

namespace App\SitePartnerKit\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 提交过的版本（冻结）。zip 在 KitPaths::versionZip($id)。
 *
 * @property int $id
 * @property int $package_id
 * @property int $partner_id
 * @property int $company_id
 * @property string $kind
 * @property string $key
 * @property int $seq
 * @property string $version
 * @property string $installed_key
 * @property string $sha256
 * @property int $bytes
 * @property array $manifest
 * @property array $meta
 * @property string $status
 */
class KitVersion extends Model
{
    protected $table = 'site_kit_versions';

    protected $guarded = ['id'];

    protected $casts = [
        'manifest' => 'array',
        'meta' => 'array',
        'market' => 'array',
        'package_id' => 'integer',
        'partner_id' => 'integer',
        'company_id' => 'integer',
        'seq' => 'integer',
        'bytes' => 'integer',
        'market_product_id' => 'integer',
        'market_version_id' => 'integer',
        'reviewed_at' => 'datetime',
        'installed_at' => 'datetime',
    ];

    public function summary(): array
    {
        return [
            'id' => $this->id,
            'package_id' => $this->package_id,
            'partner_id' => $this->partner_id,
            'kind' => $this->kind,
            'key' => $this->key,
            'seq' => $this->seq,
            'version' => $this->version,
            'installed_key' => $this->installed_key,
            'sha256' => $this->sha256,
            'bytes' => $this->bytes,
            'status' => $this->status,
            'reason' => $this->reason,
            'note' => $this->note,
            'market_product_id' => $this->market_product_id,
            'market_version_id' => $this->market_version_id,
            'market' => $this->market,
            'manifest' => $this->manifest,
            'meta' => $this->meta,
            'created_at' => $this->created_at?->toIso8601String(),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'installed_at' => $this->installed_at?->toIso8601String(),
        ];
    }
}
