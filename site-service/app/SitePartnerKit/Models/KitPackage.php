<?php

namespace App\SitePartnerKit\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 服务商草稿包。files = {path: "文本" | "base64:…"}（PackageReader::toFileMap 的形状）。
 *
 * @property int $id
 * @property int $partner_id
 * @property int $company_id
 * @property string $kind
 * @property string $key
 * @property string $name
 * @property array $files
 * @property int $revision
 * @property string $status
 * @property ?int $latest_version_id
 * @property ?array $last_check
 */
class KitPackage extends Model
{
    use SoftDeletes;

    protected $table = 'site_kit_packages';

    protected $guarded = ['id'];

    protected $casts = [
        'files' => 'array',
        'last_check' => 'array',
        'partner_id' => 'integer',
        'company_id' => 'integer',
        'revision' => 'integer',
        'latest_version_id' => 'integer',
    ];

    public function summary(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'key' => $this->key,
            'name' => $this->name,
            'status' => $this->status,
            'revision' => $this->revision,
            'latest_version_id' => $this->latest_version_id,
            'last_check' => $this->last_check,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
