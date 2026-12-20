<?php

namespace App\Modules\Discovery\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 增量索引：商品状态 / 版本状态变化 → 重建该商品索引；进入在售（含暂停恢复）→ 匹配到货通知。
 * 监听器出错只记日志，不影响 MA 的状态机事务（索引每晚 market:reindex 全量校对兜底）。
 */
final class DiscoveryEvents
{
    public function __construct(private readonly SearchIndex $index, private readonly NotifyMe $notify) {}

    public function productStatus(string $type, array $p, string $uid): void
    {
        $pid = (int) ($p['product_id'] ?? 0);
        if ($pid <= 0) {
            return;
        }
        try {
            $live = $this->index->reindex($pid);
            if ($live && ($p['to'] ?? null) === 'ON_SALE' && ($p['from'] ?? null) !== 'ON_SALE') {
                $this->notify->onListed($pid);
            }
        } catch (Throwable $e) {
            Log::warning('mks index on product status failed', ['product_id' => $pid, 'error' => $e->getMessage()]);
        }
    }

    public function versionStatus(string $type, array $p, string $uid): void
    {
        if (($p['to'] ?? null) !== 'RELEASED') {
            return;
        }
        $pid = (int) ($p['product_id'] ?? DB::table('mkt_product_versions')->where('id', (int) ($p['version_id'] ?? 0))->value('product_id'));
        try {
            $pid > 0 && $this->index->reindex($pid);
        } catch (Throwable $e) {
            Log::warning('mks index on version release failed', ['product_id' => $pid, 'error' => $e->getMessage()]);
        }
    }
}
