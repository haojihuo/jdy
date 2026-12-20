<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $upload_id
 * @property string $file_id
 * @property int $user_id
 * @property ?string $path
 * @property int $size
 * @property ?string $sha1
 * @property string $status
 * @property Carbon $expires_at
 */
class WebOfficeUpload extends Model
{
    protected $table = 'weboffice_uploads';

    public const PENDING = 'pending';

    public const RECEIVED = 'received';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    protected $fillable = ['upload_id', 'file_id', 'user_id', 'path', 'size', 'sha1', 'status', 'expires_at'];

    protected $casts = [
        'user_id' => 'integer',
        'size' => 'integer',
        'expires_at' => 'datetime',
    ];
}
