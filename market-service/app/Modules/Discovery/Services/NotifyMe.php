<?php

namespace App\Modules\Discovery\Services;

use App\Modules\Core\Services\Notifier;
use App\Modules\Discovery\Support\Text;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 到货通知（M1 §6.5「有了通知我」）：
 *   KEYWORD  订阅搜索词；有商品上架且标题 / 标签 / 字段词命中时站内信通知（一条订阅只通知一次，NOTIFIED 后可重新订阅）
 *   PRODUCT  订阅暂停 / 下架中的商品；恢复在售时通知
 * 每人上限 50 条有效订阅，防刷。只按可信头的企业 / 用户存，不收前端传的 id。
 */
final class NotifyMe
{
    public const MAX_ACTIVE = 50;

    public function __construct(private readonly Notifier $notifier) {}

    public function subscribe(int $companyId, int $userId, ?string $keyword, ?int $productId): array
    {
        $kind = $productId ? 'PRODUCT' : 'KEYWORD';
        $n = $keyword !== null ? Text::norm($keyword) : null;
        if ($kind === 'KEYWORD' && ($n === null || mb_strlen($n) < 2)) {
            throw MarketException::validation(['keyword' => ['关键词至少 2 个字']]);
        }
        if ($kind === 'PRODUCT' && ! DB::table('mkt_products')->where('id', $productId)->whereNotIn('status', ['DRAFT', 'ARCHIVED'])->exists()) {
            throw MarketException::productNotFound();
        }
        if (DB::table('mks_notify_subscriptions')->where('company_id', $companyId)->where('user_id', $userId)->where('status', 'ACTIVE')->count() >= self::MAX_ACTIVE) {
            throw MarketException::validation(['keyword' => ['有效订阅最多 '.self::MAX_ACTIVE.' 条']]);
        }
        $key = $companyId.':'.$userId.':'.$kind.':'.($kind === 'PRODUCT' ? $productId : $n);
        $row = DB::table('mks_notify_subscriptions')->where('dedupe_key', $key)->first();
        if ($row !== null) {
            // 幂等：重复订阅返回同一条；已通知 / 已取消的重新激活
            $row->status !== 'ACTIVE' && DB::table('mks_notify_subscriptions')->where('id', $row->id)->update(['status' => 'ACTIVE', 'notified_at' => null, 'notified_product_id' => null, 'updated_at' => now()]);

            return $this->shape((int) $row->id);
        }
        $id = (int) DB::table('mks_notify_subscriptions')->insertGetId(['company_id' => $companyId, 'user_id' => $userId, 'kind' => $kind, 'keyword' => $keyword !== null ? mb_substr(trim($keyword), 0, 64) : null,
            'norm_term' => $n, 'product_id' => $productId, 'status' => 'ACTIVE', 'dedupe_key' => $key, 'created_at' => now(), 'updated_at' => now()]);

        return $this->shape($id);
    }

    public function cancel(int $id, int $companyId, int $userId): array
    {
        $n = DB::table('mks_notify_subscriptions')->where('id', $id)->where('company_id', $companyId)->where('user_id', $userId)->update(['status' => 'CANCELLED', 'updated_at' => now()]);
        if ($n === 0) {
            throw MarketException::notFound('订阅不存在');
        }

        return $this->shape($id);
    }

    public function mine(int $companyId, int $userId): array
    {
        return DB::table('mks_notify_subscriptions')->where('company_id', $companyId)->where('user_id', $userId)->where('status', '<>', 'CANCELLED')->orderByDesc('id')->limit(100)
            ->pluck('id')->map(fn ($id) => $this->shape((int) $id))->all();
    }

    /** 商品进入在售（含暂停恢复）：匹配订阅并通知。调用方在索引更新后调用 */
    public function onListed(int $productId): int
    {
        $doc = DB::table('mks_search_docs')->where('product_id', $productId)->first();
        if ($doc === null) {
            return 0;
        }
        $hay = Text::norm($doc->title.' '.$doc->subtitle.' '.$doc->tags.' '.$doc->category_path);
        $terms = DB::table('mks_search_terms')->where('product_id', $productId)->whereIn('source', ['form', 'field', 'tool', 'print'])->pluck('norm_term')->flip()->all();
        $n = 0;
        $subs = DB::table('mks_notify_subscriptions')->where('status', 'ACTIVE')->where(fn ($q) => $q->where('kind', 'KEYWORD')->orWhere(fn ($w) => $w->where('kind', 'PRODUCT')->where('product_id', $productId)))
            ->limit(5000)->get();
        foreach ($subs as $s) {
            if ($s->kind === 'KEYWORD' && ! (str_contains($hay, (string) $s->norm_term) || isset($terms[$s->norm_term]))) {
                continue;
            }
            if (DB::table('mks_notify_subscriptions')->where('id', $s->id)->where('status', 'ACTIVE')->update(['status' => 'NOTIFIED', 'notified_product_id' => $productId, 'notified_at' => now(), 'updated_at' => now()]) === 0) {
                continue;
            }
            $this->notifier->notify('market.notify_me', [['company_id' => (int) $s->company_id, 'user_id' => (int) $s->user_id]], [
                'title' => $s->kind === 'KEYWORD' ? '你关注的「'.$s->keyword.'」有新应用上架' : '你关注的应用已恢复在售',
                'content' => '「'.$doc->title.'」现已在应用市场在售', 'link' => '/app-market/detail?code='.rawurlencode((string) DB::table('mkt_products')->where('id', $productId)->value('code')), 'ref' => 'mks:nm:'.$s->id]);
            $n++;
        }

        return $n;
    }

    private function shape(int $id): array
    {
        $s = DB::table('mks_notify_subscriptions')->where('id', $id)->first();

        // product_code：企业端收藏按商品 code 识别（MKI 对齐 MF1）
        return ['id' => (int) $s->id, 'kind' => $s->kind, 'keyword' => $s->keyword, 'product_id' => $s->product_id !== null ? (int) $s->product_id : null,
            'product_code' => $s->product_id !== null ? DB::table('mkt_products')->where('id', $s->product_id)->value('code') : null, 'status' => $s->status,
            'notified_product_id' => $s->notified_product_id !== null ? (int) $s->notified_product_id : null, 'notified_at' => $s->notified_at, 'created_at' => (string) $s->created_at];
    }
}
