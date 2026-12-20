<?php

namespace App\Modules\Coop\Support;

use Illuminate\Support\Facades\DB;

/**
 * 平台可配的业务规则（pd_config 表，平台后台「名录 / 线索」页改）。没配就用这里的默认值（P3、12 §8.5、Z7/Z12/Z13）。
 * 同一进程内缓存；平台保存时清缓存。
 */
final class Cfg
{
    public const DEFAULTS = [
        // 合作答复时限（P3 §3.2、12 §8.5）
        'sla_hours_default' => 48,
        'sla_hours_by_role' => [],          // {role_code: hours}，伙伴权益 p_collab_response_hours 再覆盖
        'sla_skip_weekend' => true,         // 周六日不计时（一期不处理法定节假日）
        'overdue_to_expire_hours' => 24,    // 超时后再过多久关闭（超时 −2、到期关闭再 −3，两段事件）
        'need_info_days' => 7,
        'confirm_days' => 7,                // 伙伴发起的合作申请，企业确认时限（过期不扣任何人分）
        'max_partners_per_demand' => 3,
        'max_pending_per_company' => 10,
        'coop_reject_cooldown_days' => 30,
        'disputed_sla_days' => 5,
        'frozen_auto_end_days' => 30,
        // 意向邀约（P3 §3.3、§5）
        'outreach_expire_days' => 7,
        'outreach_decline_cooldown_days' => 90,
        'outreach_protect_days' => 14,
        'outreach_weekly_fallback' => 3,    // billing 不可用时企业每周收邀约上限（按免费版，宁少勿多）
        'outreach_daily_default' => 10,     // 伙伴 p_outreach_daily 未配时
        'search_daily_default' => 50,
        'search_min_score' => 70,           // Z13
        // 名录（P3 §1、12 §3.3/3.14）
        'listing_min_score' => 60,
        'weights' => ['score' => 35, 'match' => 25, 'response' => 15, 'activity' => 10],
        'paid_weight_max' => 15,            // 平台也不能超过 15（代码硬上限 PAID_HARD_CAP）
        'promo_slots_per_page' => 3,
        'promo_positions' => [1, 5, 9],
        'promo_min_pin_weight' => 15,       // 付费加权达到该值的伙伴自动进推广候选（金牌）
        'newcomer_slots' => 2,
        'page_size' => 12,
        // 公海池（P3 §3.3、Z12）
        'pool_claim_max_per_lead' => 3,
        'pool_followup_hours' => 72,
        'pool_protect_days' => 14,
        'public_demand_days' => 30,
        'profile_lead_days' => 90,
        'tier_monthly_claim_caps' => ['S' => 80, 'A' => 40, 'B' => 20, 'C' => 8, 'D' => 0],
        // 对话（P3 §4.1、§5、Q15）
        'chat_unreplied_max' => 5,
        'chat_per_minute' => 20,
        'chat_files_daily' => 50,
        'chat_leak_threshold' => 3,
        'chat_readonly_days' => 30,
        'chat_archive_keep_days' => 180,
        'report_evidence_years' => 3,
        'offline_notify_minutes' => 10,
        'offline_merge_minutes' => 60,
        'report_auto_threshold' => 3,       // 一周内被 N 家不同企业举报或拉黑 → 暂停主动联系
        // 新客线索（12 §7.1、Z8）
        'nc_enabled' => true,
        'nc_mode' => 'platform_then_partner', // platform | partner | platform_then_partner
        'nc_platform_strategy' => 'round_robin', // round_robin | region
        'nc_platform_days' => 7,
        'nc_first_contact_hours' => 24,
        'nc_protect_days' => 14,
        'nc_partner_min_score' => 70,
        'nc_backfill_days' => 3,
        'nc_max_reassign' => 5,
        'nc_capability' => 'CAP_OUTREACH_POOL',
    ];

    public const PAID_HARD_CAP = 15;

    private static ?array $cache = null;

    public static function get(string $key): mixed
    {
        $all = self::all();

        return $all[$key] ?? (self::DEFAULTS[$key] ?? null);
    }

    public static function int(string $key): int
    {
        return (int) self::get($key);
    }

    public static function all(): array
    {
        if (self::$cache === null) {
            $stored = [];
            foreach (DB::table('pd_config')->get(['key', 'value_json']) as $r) {
                $stored[$r->key] = json_decode((string) $r->value_json, true);
            }
            self::$cache = array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
        }

        return self::$cache;
    }

    /** @param array<string, mixed> $values */
    public static function set(array $values, ?int $by = null): void
    {
        foreach ($values as $k => $v) {
            if (! array_key_exists($k, self::DEFAULTS)) {
                continue;
            }
            if ($k === 'paid_weight_max') {
                $v = max(0, min(self::PAID_HARD_CAP, (int) $v));
            }
            DB::table('pd_config')->updateOrInsert(['key' => $k], ['value_json' => json_encode($v, JSON_UNESCAPED_UNICODE), 'updated_by' => $by, 'updated_at' => now()]);
        }
        self::flush();
    }

    public static function flush(): void
    {
        self::$cache = null;
    }
}
