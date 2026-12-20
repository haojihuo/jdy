<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $file_id
 * @property int $version
 * @property string $path
 * @property int $size
 * @property ?string $sha1
 * @property int $modifier_id
 * @property bool $is_manual
 * @property Carbon $created_at
 */
class WebOfficeVersion extends Model
{
    protected $table = 'weboffice_versions';

    protected $fillable = ['file_id', 'version', 'path', 'size', 'sha1', 'modifier_id', 'is_manual'];

    protected $casts = [
        'version' => 'integer',
        'size' => 'integer',
        'modifier_id' => 'integer',
        'is_manual' => 'boolean',
    ];

    public function toWpsInfo(WebOfficeFile $file): array
    {
        return [
            'id' => $file->file_id,
            'name' => $file->name,
            'version' => (int) $this->version,
            'size' => (int) $this->size,
            'create_time' => (int) $file->created_at->getTimestamp(),
            'modify_time' => (int) $this->created_at->getTimestamp(),
            'creator_id' => (string) $file->creator_id,
            'modifier_id' => (string) $this->modifier_id,
        ];
    }
}
