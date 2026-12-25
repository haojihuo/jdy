<?php

namespace App\SiteDomain\Models;

use Illuminate\Database\Eloquent\Model;

/** 本系统在 CDN 建过的东西。先登记（creating）再提交；只操作登记过的。 */
class CdnResource extends Model
{
    protected $table = 'site_cdn_resources';

    protected $guarded = ['id'];

    protected $hidden = ['secret_enc', 'secret_prev_enc'];

    protected $casts = ['meta' => 'array', 'submitted_at' => 'datetime', 'secret_enc' => 'encrypted', 'secret_prev_enc' => 'encrypted'];

    public function meta(string $k, mixed $default = null): mixed
    {
        return ($this->meta ?? [])[$k] ?? $default;
    }

    public function putMeta(array $kv): void
    {
        $this->update(['meta' => array_merge($this->meta ?? [], $kv)]);
    }
}
