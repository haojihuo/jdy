<?php

namespace App\Modules\Govern\Services;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 平台限制（契约 61 §1.3）。「平台处理过，伙伴不能自己重新上架」靠它，关口在 ProductStateMachine::transition(→ ON_SALE)。
 * 写操作都要求调用方已经锁住商品行。
 */
final class ProductHolds
{
    public const APPEAL_DAYS = 7;

    public const KIND_TEXT = ['OFF' => '平台下架', 'PAUSE' => '平台暂停销售', 'EMERGENCY' => '紧急暂停销售', 'DELETE' => '等待删除'];

    /** 停止安装：DELETE 限制执行完（DONE）仍然算数，解除（LIFTED）才放开。InstallGate 用 */
    public static function installStopped(int $productId): bool
    {
        return DB::table('mkt_product_holds')->where('product_id', $productId)->where('install_stop', true)->where('status', '<>', 'LIFTED')->exists();
    }

    /** @return list<string> 生效中的限制种类 */
    public static function kinds(int $productId): array
    {
        return DB::table('mkt_product_holds')->where('product_id', $productId)->where('status', 'ACTIVE')->orderBy('kind')->pluck('kind')->all();
    }

    /** @return array<string, object> kind => 行 */
    public function active(int $productId): array
    {
        return DB::table('mkt_product_holds')->where('product_id', $productId)->where('status', 'ACTIVE')->orderBy('id')->get()->keyBy('kind')->all();
    }

    /** 同一种限制已经生效时更新原因和期限，不重复建 */
    public function put(int $productId, string $kind, array $f): int
    {
        $cur = DB::table('mkt_product_holds')->where('product_id', $productId)->where('kind', $kind)->where('open_key', 1)->lockForUpdate()->first();
        $row = array_intersect_key($f, array_flip(['review_id', 'install_stop', 'reason_code', 'reason', 'level', 'until_at', 'appeal_due_at', 'delete_due_at', 'prev_status', 'created_by'])) + ['updated_at' => now()];
        if ($cur !== null) {
            DB::table('mkt_product_holds')->where('id', $cur->id)->update($row);

            return (int) $cur->id;
        }

        return (int) DB::table('mkt_product_holds')->insertGetId($row + ['product_id' => $productId, 'kind' => $kind, 'status' => 'ACTIVE', 'open_key' => 1, 'created_at' => now()]);
    }

    /** @param list<string> $kinds */
    public function lift(int $productId, array $kinds, string $why, ?int $by, bool $withDone = false): int
    {
        return DB::table('mkt_product_holds')->where('product_id', $productId)->whereIn('kind', $kinds)->whereIn('status', $withDone ? ['ACTIVE', 'DONE'] : ['ACTIVE'])
            ->update(['status' => 'LIFTED', 'open_key' => null, 'install_stop' => false, 'lifted_at' => Clock::ts(), 'lifted_by' => $by, 'lift_reason' => mb_substr($why, 0, 500), 'updated_at' => now()]);
    }

    public static function appealDue(): string
    {
        return Clock::ts(Clock::now()->addDays(self::APPEAL_DAYS));
    }

    /** 平台端看的形状 */
    public static function shape(object $h): array
    {
        return ['id' => (int) $h->id, 'product_id' => (int) $h->product_id, 'kind' => $h->kind, 'kind_text' => self::KIND_TEXT[$h->kind] ?? $h->kind, 'status' => $h->status,
            'review_id' => $h->review_id !== null ? (int) $h->review_id : null, 'install_stop' => (bool) $h->install_stop, 'reason_code' => $h->reason_code,
            'reason_text' => Actions::REASONS[$h->reason_code] ?? null, 'reason' => $h->reason, 'level' => $h->level, 'until_at' => $h->until_at, 'appeal_due_at' => $h->appeal_due_at,
            'delete_due_at' => $h->delete_due_at, 'created_by' => (int) $h->created_by, 'created_at' => (string) $h->created_at, 'lifted_at' => $h->lifted_at, 'lift_reason' => $h->lift_reason];
    }

    /** 一个商品可能同时有几条限制，列表只显示最要紧的一条 */
    public static function primary(iterable $holds): ?object
    {
        $rank = ['DELETE' => 0, 'EMERGENCY' => 1, 'OFF' => 2, 'PAUSE' => 3];
        $best = null;
        foreach ($holds as $h) {
            if ($best === null || $rank[$h->kind] < $rank[$best->kind]) {
                $best = $h;
            }
        }

        return $best;
    }
}
