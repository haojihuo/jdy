<?php

namespace App\Support\Jdy2;

use App\Models\Company;

/**
 * 企业名最多 128 个字（按字数算，汉字、字母都算 1 个）：企业库里根部门名的字段就是 128，再长开通会失败。
 * 建企业、改名时检查；老企业名字已经超长、这次没改名字的，不拦，照样能改别的资料。
 */
class CompanyNameLimit
{
    public const MAX = 128;

    public const MESSAGES = ['name.max' => '企业名称最多 128 个字，请改短一点', 'company_name.max' => '企业名称最多 128 个字，请改短一点'];

    /** @param mixed $new 这次提交的名字 */
    public static function rule(mixed $new = null, ?Company $current = null): string
    {
        $unchanged = $current !== null && is_string($new) && trim($new) === trim((string) $current->name);

        return 'max:'.($unchanged ? 255 : self::MAX);
    }
}
