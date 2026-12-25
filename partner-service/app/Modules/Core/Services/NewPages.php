<?php

namespace App\Modules\Core\Services;

use App\Support\AuditLogger;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 「应用市场管理」新页面有没有上线（契约 61 §15），存 ps_settings，没有这一行 = 关。
 * 关着：冻结、清退标记、停用、冻结建议的确认、处罚规则和评分设置都和原来一样，一个人就生效——旧页面看不懂「等批准」，会显示成已完成。
 * 打开后这些才要两个人。只能用 partner:govern-switch 改，留审计。
 */
final class NewPages
{
    public const KEY = 'govern_new_pages';

    public static function live(): bool
    {
        return DB::table('ps_settings')->where('key', self::KEY)->value('value') === 'true';
    }

    public static function set(bool $on, string $by, string $reason): void
    {
        if (trim($by) === '' || trim($reason) === '') {
            throw PartnerException::validation(['by' => ['要写明 --by 和 --reason']]);
        }
        $old = self::live();
        DB::table('ps_settings')->updateOrInsert(['key' => self::KEY], ['value' => $on ? 'true' : 'false', 'updated_at' => now()]);
        app(AuditLogger::class)->log(null, 'govern.switch', 'score_settings', self::KEY, ['on' => $old], ['on' => $on, 'by' => mb_substr($by, 0, 64)], reason: $reason);
    }
}
