<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 平台对页面服务的在线配置（平台后台 X5，表 pg_settings）。平台级，不分企业。
 * 一行一项（key），value 是 JSON；version 做乐观锁（两个人同时改，后提交的回 409）。
 *
 * @property int $id
 * @property string $key
 * @property array $value
 * @property int $version
 * @property string|null $reason
 * @property int $updated_by
 */
class PageSetting extends Model
{
    protected $table = 'pg_settings';

    protected $guarded = ['id'];

    protected $casts = [
        'value' => 'array',
        'version' => 'integer',
        'updated_by' => 'integer',
    ];
}
