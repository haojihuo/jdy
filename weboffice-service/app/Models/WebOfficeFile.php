<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $file_id
 * @property int $company_id
 * @property ?string $dedupe_key
 * @property string $name
 * @property string $office_type
 * @property string $source_type
 * @property ?array $source
 * @property int $version
 * @property int $size
 * @property ?string $sha1
 * @property int $creator_id
 * @property int $modifier_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class WebOfficeFile extends Model
{
    protected $table = 'weboffice_files';

    protected $fillable = [
        'file_id', 'company_id', 'dedupe_key', 'name', 'office_type', 'source_type', 'source',
        'version', 'size', 'sha1', 'creator_id', 'modifier_id',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'source' => 'array',
        'version' => 'integer',
        'size' => 'integer',
        'creator_id' => 'integer',
        'modifier_id' => 'integer',
    ];

    /**
     * 本次保存回给 WPS 的版本号（不落库）。页脚锁恢复了页脚时，库里最新版是 N+1，这里回 N，
     * 让 WPS 下次打开发现版本变了而重新拉文件。见 DocumentRegistry::addVersion()。
     */
    public ?int $reportedVersion = null;

    public function versions(): HasMany
    {
        return $this->hasMany(WebOfficeVersion::class, 'file_id', 'file_id');
    }

    public function currentVersion(): ?WebOfficeVersion
    {
        return $this->versions()->where('version', $this->version)->first();
    }

    /** WPS 回调要的文件信息（字段名与类型按文档，一个都不能偏） */
    public function toWpsInfo(): array
    {
        return [
            'id' => $this->file_id,
            'name' => $this->name,
            'version' => (int) ($this->reportedVersion ?? $this->version),
            'size' => (int) $this->size,
            'create_time' => (int) $this->created_at->getTimestamp(),
            'modify_time' => (int) $this->updated_at->getTimestamp(),
            'creator_id' => (string) $this->creator_id,
            'modifier_id' => (string) $this->modifier_id,
        ];
    }
}
