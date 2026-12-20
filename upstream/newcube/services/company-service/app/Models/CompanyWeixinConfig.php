<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Enterprise WeChat Official Account config (control DB: company_weixin_config, 1:1 with companies).
 */
class CompanyWeixinConfig extends Model
{
    protected $table = 'company_weixin_config';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'appid',
        'appsecret',
        'token',
        'msg_template_id',
        'enable_visitor',
        'enable_cube',
        'address',
        'lng',
        'lat',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'enable_visitor' => 'boolean',
        'enable_cube' => 'boolean',
        'lng' => 'float',
        'lat' => 'float',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
