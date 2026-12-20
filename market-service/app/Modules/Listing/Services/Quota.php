<?php

namespace App\Modules\Listing\Services;

use App\Modules\Core\Services\PartnerClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 上架配额（M2 §1.1 ③，partner P3）：组合占 p_market_bundles，其余占 p_market_listings。
 * 提审时占（同一商品只占一次，幂等键 mkl:<product_id>:<n>）；驳回且从未上架、下架满 30 天、归档时还。还完再上架会重新占。
 * 超限由 partner 返回 402 LISTING_QUOTA_EXCEEDED，原样透传给前端。
 */
final class Quota
{
    public function __construct(private readonly PartnerClient $partner) {}

    public static function keyFor(string $productType): string
    {
        return $productType === 'BUNDLE' ? 'p_market_bundles' : 'p_market_listings';
    }

    public function holding(int $productId): bool
    {
        return DB::table('mkl_quota_holds')->where('product_id', $productId)->where('status', 'HELD')->exists();
    }

    public function acquire(int $productId, int $subjectId, string $productType): void
    {
        if ($subjectId <= 0 || $this->holding($productId)) {
            return;
        }
        $prev = DB::table('mkl_quota_holds')->where('product_id', $productId)->value('idem_key');
        $n = $prev ? (int) substr((string) strrchr((string) $prev, ':'), 1) + 1 : 1; // 还过再占：换新幂等键
        $key = self::keyFor($productType);
        $idem = 'mkl:'.$productId.':'.$n;
        $this->partner->post('/market/listing-quota/acquire', ['subject_id' => $subjectId, 'key' => $key, 'idempotency_key' => $idem]);
        DB::table('mkl_quota_holds')->updateOrInsert(['product_id' => $productId], ['subject_id' => $subjectId, 'quota_key' => $key, 'idem_key' => $idem, 'status' => 'HELD',
            'held_at' => now(), 'released_at' => null, 'updated_at' => now(), 'created_at' => now()]);
    }

    /** 还配额：partner 不可用时只记日志，下次 sweep 再还（HELD 状态不变） */
    public function release(int $productId, string $why): bool
    {
        $h = DB::table('mkl_quota_holds')->where('product_id', $productId)->where('status', 'HELD')->first();
        if ($h === null) {
            return false;
        }
        try {
            $this->partner->post('/market/listing-quota/release', ['subject_id' => (int) $h->subject_id, 'key' => $h->quota_key, 'idempotency_key' => $h->idem_key]);
        } catch (Throwable $e) {
            Log::warning('listing.quota_release_failed', ['product_id' => $productId, 'why' => $why, 'error' => $e->getMessage()]);

            return false;
        }
        DB::table('mkl_quota_holds')->where('product_id', $productId)->update(['status' => 'RELEASED', 'released_at' => now(), 'updated_at' => now()]);

        return true;
    }
}
