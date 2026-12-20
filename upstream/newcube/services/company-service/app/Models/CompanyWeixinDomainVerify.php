<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WeChat domain-verify file (control DB: company_weixin_domain_verify).
 *
 * WeChat looks the file up by name only, so filename is unique across companies.
 */
class CompanyWeixinDomainVerify extends Model
{
    public const BIZ_GENERAL = 'general';

    public const BIZ_JS_SAFE = 'js_safe';

    public const BIZ_OAUTH = 'oauth';

    /** Filename issued by WeChat, e.g. MP_verify_Ab12Cd34.txt */
    public const FILENAME_PATTERN = '/^MP_verify_[A-Za-z0-9]{1,64}\.txt$/';

    protected $table = 'company_weixin_domain_verify';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'filename',
        'content',
        'biz_type',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
    ];

    /**
     * @return list<string>
     */
    public static function bizTypes(): array
    {
        return [self::BIZ_GENERAL, self::BIZ_JS_SAFE, self::BIZ_OAUTH];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
