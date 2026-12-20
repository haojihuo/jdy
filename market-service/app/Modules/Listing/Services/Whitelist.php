<?php

namespace App\Modules\Listing\Services;

use App\Modules\Core\Contracts\SellerWhitelist;
use Illuminate\Support\Facades\DB;

/**
 * K1 邀请制白名单（契约 §4.2 SellerWhitelist 的 MB 实现）。平台后台邀请（INVITE / ADMIN），MS2 自助入驻审核通过后调 add（SELF_APPLY）。
 * 移出白名单不影响已上架商品（已售照常），只挡新建 / 提审 / 上架。
 */
final class Whitelist implements SellerWhitelist
{
    public function contains(int $subjectId): bool
    {
        return $subjectId > 0 && DB::table('mkl_seller_whitelist')->where('subject_id', $subjectId)->where('status', 'ACTIVE')->exists();
    }

    public function add(int $subjectId, string $source, int $operatorId): void
    {
        if ($subjectId <= 0) {
            return;
        }
        // 幂等：重复加入只把状态拉回 ACTIVE，保留首次加入时间（MS2 自助入驻审核通过会调）
        $row = ['source' => mb_substr(strtoupper($source), 0, 16), 'status' => 'ACTIVE', 'operator_id' => $operatorId, 'updated_at' => now()];
        DB::table('mkl_seller_whitelist')->where('subject_id', $subjectId)->exists()
            ? DB::table('mkl_seller_whitelist')->where('subject_id', $subjectId)->update($row)
            : DB::table('mkl_seller_whitelist')->insert($row + ['subject_id' => $subjectId, 'created_at' => now()]);
    }

    public function remove(int $subjectId, int $operatorId, ?string $note = null): void
    {
        DB::table('mkl_seller_whitelist')->where('subject_id', $subjectId)->update(['status' => 'REMOVED', 'operator_id' => $operatorId, 'note' => $note, 'updated_at' => now()]);
    }
}
