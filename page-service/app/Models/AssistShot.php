<?php

namespace App\Models;

use App\Page\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 助手拍的一张预览截图。文件在页面服务自己的目录里（assistant.shots.dir），不对外。
 *
 * @property int $id
 * @property int $company_id
 * @property int $page_id
 * @property int $run_id
 * @property int $version_id
 * @property string $file
 * @property int $width
 * @property int $height
 * @property int $bytes
 * @property array|null $findings
 * @property string $data_mode
 */
class AssistShot extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $table = 'pg_assist_shots';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'page_id' => 'integer',
        'run_id' => 'integer',
        'version_id' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'bytes' => 'integer',
        'findings' => 'array',
        'created_at' => 'datetime',
    ];
}
