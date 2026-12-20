<?php

namespace App\Modules\Listing\Services;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 商品 / 版本状态变化 → 归 MB 发的评分事件（M2 §6.2，契约 §7.6），经 Outbox PARTNER_EVENT 投 partner /internal/partner/events：
 *   ON_SALE                  market.product.listed {listed_count, first}（first = 这个商品第一次上架；partner 只给 first 加分，其余只更新在售数）
 *   → OFF_SHELF              market.product.delisted {listed_count}（自主 / 定时下架，不扣分）
 *   → FORCE_DELISTED         market.product.force_delisted {level}
 *   版本 RELEASED（第 2 版起）market.version.released {version_seq}
 * 另外：→ ARCHIVED 还配额。payload 都带 partner_subject_id、membership_id（上架角色）、product_id。
 * 监听器必须幂等：事件 uid 用 MarketEvents 的 uid 派生，Outbox 按 uid 去重。
 */
final class ListingEvents
{
    public function __construct(private readonly ReviewPipeline $pipeline, private readonly Quota $quota) {}

    public function productStatus(string $type, array $p, string $uid): void
    {
        $pr = DB::table('mkt_products')->where('id', (int) $p['product_id'])->first();
        if ($pr === null || (int) $pr->owner_partner_id <= 0) {
            return;
        }
        $base = ['partner_subject_id' => (int) $pr->owner_partner_id, 'membership_id' => $pr->listing_role_id !== null ? (int) $pr->listing_role_id : null, 'product_id' => (int) $pr->id];
        $count = fn () => DB::table('mkt_products')->where('owner_partner_id', $pr->owner_partner_id)->where('status', 'ON_SALE')->count();
        $to = (string) $p['to'];
        if ($to === 'ON_SALE') {
            $first = DB::table('mkt_product_status_log')->where('product_id', $pr->id)->whereNull('version_id')->where('to', 'ON_SALE')->count() <= 1;
            $this->pipeline->partnerEvent('market.product.listed', $uid, $base + ['listed_count' => $count(), 'first' => $first]);
        } elseif ($to === 'OFF_SHELF' && $p['from'] === 'ON_SALE' || $to === 'OFF_SHELF' && $p['from'] === 'PAUSED') {
            $this->pipeline->partnerEvent('market.product.delisted', $uid, $base + ['listed_count' => $count()]);
        } elseif ($to === 'FORCE_DELISTED') {
            $ctx = (array) ($p['ctx'] ?? []);
            $this->pipeline->partnerEvent('market.product.force_delisted', $uid, $base + ['listed_count' => $count(), 'level' => strtoupper((string) ($ctx['level'] ?? 'GENERAL')),
                'reason' => mb_substr((string) ($p['reason'] ?? ''), 0, 200)]);
        } elseif ($to === 'ARCHIVED') {
            $this->quota->release((int) $pr->id, 'archived');
        }
    }

    public function versionStatus(string $type, array $p, string $uid): void
    {
        if (($p['to'] ?? '') !== 'RELEASED') {
            return;
        }
        $v = DB::table('mkt_product_versions')->where('id', (int) ($p['version_id'] ?? 0))->first();
        $pr = $v ? DB::table('mkt_products')->where('id', $v->product_id)->first() : null;
        if ($pr === null || (int) $pr->owner_partner_id <= 0) {
            return;
        }
        $seq = DB::table('mkt_product_versions')->where('product_id', $pr->id)->whereNotNull('released_at')->count();
        if ($seq < 2) {
            return; // 首版随 listed 加分，不重复
        }
        $this->pipeline->partnerEvent('market.version.released', $uid, ['partner_subject_id' => (int) $pr->owner_partner_id, 'membership_id' => $pr->listing_role_id !== null ? (int) $pr->listing_role_id : null,
            'product_id' => (int) $pr->id, 'version_id' => (int) $v->id, 'version' => $v->version, 'version_seq' => $seq, 'is_major' => (bool) $v->is_major]);
    }
}
