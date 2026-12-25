<?php

namespace App\Domain\Jdy2MobileHome;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 手机端产品首页的开关（契约 product/79 第 1 节）。
 *
 * （0，0）总开关 →（企业，系统）→（企业，0）；都没写算关。总开关关着时全部关。
 * 表还没建、查不到：按关处理，手机端回到老页面。
 */
class HomeSwitch
{
    public const TABLE = 'jdy2_mobile_home_switch';

    /** @return array{enabled: bool, all: bool, systems: array<int, bool>} */
    public static function state(int $companyId): array
    {
        $off = ['enabled' => false, 'all' => false, 'systems' => []];
        if ($companyId <= 0) {
            return $off;
        }
        try {
            $rows = DB::table(self::TABLE)->whereIn('company_id', [0, $companyId])->get(['company_id', 'system_app_id', 'enabled']);
        } catch (Throwable $e) {
            Log::warning('jdy2.mobile_home.switch_unavailable', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return $off;
        }
        $master = false;
        $all = false;
        $systems = [];
        foreach ($rows as $row) {
            $on = (bool) $row->enabled;
            $system = (int) $row->system_app_id;
            if ((int) $row->company_id === 0) {
                $master = $master || ($system === 0 && $on);
            } elseif ($system === 0) {
                $all = $on;
            } else {
                $systems[$system] = $on;
            }
        }

        return $master ? ['enabled' => $all || in_array(true, $systems, true), 'all' => $all, 'systems' => $systems] : $off;
    }

    public static function on(int $companyId, int $systemAppId): bool
    {
        $s = self::state($companyId);

        return $s['enabled'] && ($s['systems'][$systemAppId] ?? $s['all']);
    }

    public static function set(int $companyId, int $systemAppId, bool $on): void
    {
        DB::table(self::TABLE)->updateOrInsert(
            ['company_id' => $companyId, 'system_app_id' => $systemAppId],
            ['enabled' => $on, 'updated_at' => now()],
        );
    }

    /**
     * 彻底清除一个系统时，把它自己的开关一起删掉；返回删了几行（登记在 jdy2-data.json）。
     * 企业号和系统号必须都是正整数，少一个、是 0、看不懂都一行不删：0 是总开关或整家企业的开关，不属于哪个系统。
     * 系统号各家会重复，所以一定两个条件一起认。
     */
    public static function forgetSystem(mixed $companyId, mixed $systemAppId): int
    {
        foreach ([$companyId, $systemAppId] as $id) {
            if (! is_int($id) && ! is_string($id) || preg_match('/^[1-9]\d{0,17}$/D', (string) $id) !== 1) {
                return 0;
            }
        }

        return DB::table(self::TABLE)->where('company_id', (int) $companyId)->where('system_app_id', (int) $systemAppId)->delete();
    }
}
