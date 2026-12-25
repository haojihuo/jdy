<?php

namespace App\Modules\Refund\Services;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/** 「装成功过一次」的凭据（契约 69 §2）：一份授权只记第一次，只新增，卸载 / 重装 / 修复 / 升级都不动它 */
final class FirstInstalls
{
    public static function record(int $licenseId, string $source, ?string $installationId = null, ?string $taskId = null, ?string $at = null): void
    {
        $lic = $licenseId > 0 ? DB::table('lic_licenses')->where('id', $licenseId)->first(['id', 'company_id']) : null;
        if ($lic === null) {
            return;
        }
        $line = DB::table('mkt_order_lines')->where('license_id', $licenseId)->where('fulfill_type', 'INSTALL')->orderByDesc('id')->first(['order_no', 'line_no']);
        DB::table('lic_first_installs')->insertOrIgnore(['license_id' => $licenseId, 'company_id' => (int) $lic->company_id, 'order_no' => $line->order_no ?? null, 'line_no' => $line->line_no ?? null,
            'installation_id' => $installationId !== '' ? $installationId : null, 'task_id' => $taskId !== '' ? $taskId : null, 'source' => $source, 'installed_at' => $at ?? Clock::ts(), 'created_at' => now()]);
    }

    public static function at(?int $licenseId): ?object
    {
        return $licenseId ? DB::table('lic_first_installs')->where('license_id', $licenseId)->first() : null;
    }
}
