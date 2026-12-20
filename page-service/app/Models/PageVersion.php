<?php

namespace App\Models;

use App\Page\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 页面的一版：数据清单 + 源码 + 编译结果。存了不改内容（只有构建结果那几列会在重新编译时改）。
 *
 * @property int $id
 * @property int $company_id
 * @property int $page_id
 * @property int $version_no
 * @property array $manifest
 * @property array $resolved
 * @property string $source
 * @property string $build_status
 * @property array|null $build_errors
 * @property string|null $bundle_key
 */
class PageVersion extends Model
{
    use BelongsToCompany;

    public const PENDING = 'pending';

    public const OK = 'ok';

    public const FAILED = 'failed';

    protected $table = 'pg_versions';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'page_id' => 'integer',
        'version_no' => 'integer',
        'manifest' => 'array',
        'resolved' => 'array',
        'build_errors' => 'array',
        'bundle_bytes' => 'integer',
        'created_by' => 'integer',
    ];
}
