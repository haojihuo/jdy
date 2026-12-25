<?php

namespace App\Modules\SiteItems\Services;

use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 审核 / 上下架结果回写 Q2（Q2-包格式 §7.2 POST versions/{id}/status）。只管经 Q2 提交（mks_site_packages.kit_version_id 有值）的包。
 *   版本 RELEASED            → listed（Q2 装进渲染器目录）
 *   版本 REJECTED / WITHDRAWN → rejected（撤回也报 rejected，Q2 才能再提交下一版）
 *   版本 YANKED（召回）       → offline
 *   商品 OFF_SHELF / FORCE_DELISTED / ARCHIVED / LOCKED → 已 listed 的版本 offline（已发布静态页不受影响，J4）
 *   商品回到 ON_SALE         → offline 的过审版本重新 listed
 * 监听 catalog.version.status / catalog.product.status 事件（provider 注册，不改状态机）。
 * 先落库（kit_status、kit_extra），再尽力发送；失败记 kit_error，market:site-items-kit-sync 每 5 分钟重试（≤ 20 次）。
 * Q2 读状态只靠这个回写；另提供 GET /internal/market/site-items/kit-status 兜底查询。
 */
final class KitSync
{
    public const OFFLINE_ON = ['OFF_SHELF', 'FORCE_DELISTED', 'ARCHIVED', 'LOCKED'];

    public function __construct(private readonly KitClient $kit) {}

    public function onVersionStatus(string $type, array $e): void
    {
        $to = (string) ($e['to'] ?? '');
        if (! in_array($to, ['RELEASED', 'REJECTED', 'WITHDRAWN', 'YANKED'], true)) {
            return;
        }
        $row = DB::table('mks_site_packages')->where('version_id', (int) ($e['version_id'] ?? 0))->whereNotNull('kit_version_id')->first();
        if ($row === null) {
            return;
        }
        if ($to === 'RELEASED') {
            $this->queue($row, 'listed');
        } elseif ($to === 'YANKED') {
            $this->queue($row, 'offline', ['reason' => '版本已召回']);
        } else {
            $this->queue($row, 'rejected', ['reason' => mb_substr($to === 'WITHDRAWN' ? '服务商撤回' : (string) ($e['reason'] ?? '审核未通过'), 0, 500)]);
        }
    }

    public function onProductStatus(string $type, array $e): void
    {
        $to = (string) ($e['to'] ?? '');
        $pid = (int) ($e['product_id'] ?? 0);
        if (in_array($to, self::OFFLINE_ON, true)) {
            foreach (DB::table('mks_site_packages')->where('product_id', $pid)->whereNotNull('kit_version_id')->where('kit_status', 'listed')->get() as $row) {
                $this->queue($row, 'offline', ['reason' => '商品'.$to]);
            }
        } elseif ($to === 'ON_SALE') {
            $rows = DB::table('mks_site_packages as s')->join('mkt_product_versions as v', 'v.id', '=', 's.version_id')->where('s.product_id', $pid)
                ->whereNotNull('s.kit_version_id')->where('s.kit_status', 'offline')->whereIn('v.review_status', ['RELEASED', 'SUPERSEDED'])->get(['s.*']);
            foreach ($rows as $row) {
                $this->queue($row, 'listed');
            }
        }
    }

    public function queue(object $row, string $status, array $extra = []): void
    {
        $extra += ['market_product_id' => (int) $row->product_id, 'market_version_id' => (int) $row->version_id];
        if ($status === 'listed') {
            $extra['price_mode'] = $this->priceMode((int) $row->product_id);
        }
        DB::table('mks_site_packages')->where('id', $row->id)->update(['kit_status' => $status, 'kit_extra' => Clock::json($extra), 'kit_tries' => 0,
            'kit_error' => null, 'kit_synced_at' => null, 'updated_at' => now()]);
        DB::afterCommit(fn () => $this->send((int) $row->id)); // 在事务里（召回）时等提交后再发，回滚就不发
    }

    /** 发一次；成功记 kit_synced_at，失败记错误（不抛） */
    public function send(int $id): bool
    {
        $row = DB::table('mks_site_packages')->where('id', $id)->first();
        if ($row === null || ! $row->kit_version_id || ! $row->kit_status || $row->kit_synced_at !== null) {
            return false;
        }
        if ((config('market_site_items.site.mode') ?? 'auto') === 'stub') {
            DB::table('mks_site_packages')->where('id', $id)->update(['kit_error' => 'stub mode: not sent', 'updated_at' => now()]);

            return false;
        }
        try {
            $this->kit->status((int) $row->kit_version_id, ['status' => $row->kit_status] + Clock::decode($row->kit_extra));
            DB::table('mks_site_packages')->where('id', $id)->update(['kit_synced_at' => now(), 'kit_error' => null, 'updated_at' => now()]);

            return true;
        } catch (Throwable $e) {
            $msg = $e instanceof MarketException ? $e->errorCode.' '.$e->getMessage() : class_basename($e);
            DB::table('mks_site_packages')->where('id', $id)->update(['kit_tries' => DB::raw('kit_tries + 1'), 'kit_error' => mb_substr($msg, 0, 300), 'updated_at' => now()]);
            Log::warning('market.site_kit_status_failed', ['package_id' => $id, 'kit_version_id' => (int) $row->kit_version_id, 'status' => $row->kit_status, 'error' => mb_substr($msg, 0, 200)]);

            return false;
        }
    }

    /** 重试未回写成功的（market:site-items-kit-sync） */
    public function retry(int $limit = 100): array
    {
        $ok = 0;
        $fail = 0;
        $ids = DB::table('mks_site_packages')->whereNotNull('kit_version_id')->whereNotNull('kit_status')->whereNull('kit_synced_at')
            ->where('kit_tries', '<', 20)->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $this->send((int) $id) ? $ok++ : $fail++;
        }

        return ['sent' => $ok, 'failed' => $fail];
    }

    /** 兜底查询：Q2 版本 id → 市场侧状态 */
    public function statusFor(array $kitVersionIds): array
    {
        $out = [];
        $rows = DB::table('mks_site_packages as s')->join('mkt_product_versions as v', 'v.id', '=', 's.version_id')->join('mkt_products as p', 'p.id', '=', 's.product_id')
            ->whereIn('s.kit_version_id', $kitVersionIds)->get(['s.kit_version_id', 's.product_id', 's.version_id', 's.site_key', 's.kit_status', 's.kit_synced_at', 's.kit_error',
                'v.review_status', 'p.status as product_status', 'p.code']);
        foreach ($rows as $r) {
            $review = DB::table('mkl_reviews')->where('version_id', $r->version_id)->orderByDesc('id')->first(['id', 'status', 'reason_code', 'reason']);
            $out[(string) $r->kit_version_id] = ['product_id' => (int) $r->product_id, 'product_code' => $r->code, 'version_id' => (int) $r->version_id,
                'installed_key' => $r->site_key, 'review_status' => $r->review_status, 'product_status' => $r->product_status,
                'status' => $r->kit_status ?? self::derive((string) $r->review_status), 'synced' => $r->kit_synced_at !== null,
                'review_id' => $review ? (int) $review->id : null, 'reason' => $review?->reason];
        }

        return $out;
    }

    private static function derive(string $reviewStatus): string
    {
        return match ($reviewStatus) {
            'RELEASED', 'SUPERSEDED' => 'listed',
            'REJECTED', 'WITHDRAWN' => 'rejected',
            'YANKED' => 'offline',
            default => 'review',
        };
    }

    private function priceMode(int $productId): string
    {
        $paid = DB::table('mkt_skus')->where('product_id', $productId)->where('status', 'ACTIVE')->where('list_price_cents', '>', 0)->whereNull('private_company_id')->exists();

        return $paid ? 'paid' : 'free';
    }
}
