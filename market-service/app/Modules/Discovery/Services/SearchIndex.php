<?php

namespace App\Modules\Discovery\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Core\Services\PartnerClient;
use App\Modules\Discovery\Support\Text;
use App\Support\Clock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 搜索索引（M3 §7）：mks_search_docs 一商品一行 + mks_search_terms 字段词表（由当前过审版本的 inventory 生成）。
 * 只索引「在售」（ON_SALE）商品：其他状态一律删索引，保证下架 / 强制下架的商品立刻搜不到。
 * 增量：订阅 catalog.product.status / catalog.version.status / catalog.product.updated（资料、规格、价格）；每晚 market:reindex 全量校对兜底。
 * 价格口径见 Catalog::publicPrices。没有标价时 min_price_cents 只能存 0（列不能为空），是不是真免费看 pricing_modes（Search::hasPrice）。
 */
final class SearchIndex
{
    /** 单商品词条上限：防一个超大包把词表撑爆 */
    private const MAX_TERMS = 3000;

    public function __construct(private readonly PartnerClient $partner) {}

    /** @return bool 是否在索引里（在售） */
    public function reindex(int $productId): bool
    {
        // 伙伴名可能要跨服务去取（最多几秒），放在锁外面
        $owner = DB::table('mkt_products')->where('id', $productId)->where('status', 'ON_SALE')->value('owner_partner_id');
        $partner = $owner === null ? null : $this->partnerName((int) $owner);

        // 同一商品的重建排队做：先锁商品行再读规格，连着改几次价时，最后写进去的一定是最新的
        return DB::transaction(fn () => $this->rebuild($productId, $partner), 3);
    }

    private function rebuild(int $productId, ?string $partner): bool
    {
        $p = DB::table('mkt_products')->where('id', $productId)->lockForUpdate()->first();
        if ($p === null || $p->status !== 'ON_SALE') {
            $this->drop($productId);

            return false;
        }
        $v = $p->current_version_id ? DB::table('mkt_product_versions')->where('id', $p->current_version_id)->first() : null;
        $inv = $v ? Clock::decode($v->inventory_json ?? null) : [];
        $cats = DB::table('mkt_product_categories as pc')->join('mkt_categories as c', 'c.id', '=', 'pc.category_id')->where('pc.product_id', $productId)
            ->where('c.kind', 'FRONT')->get(['c.id', 'c.name', 'c.parent_id']);
        $tags = DB::table('mkt_product_tags as pt')->join('mkt_tags as t', 't.id', '=', 'pt.tag_id')->where('pt.product_id', $productId)->get(['t.kind', 't.name']);
        $price = Catalog::publicPrices([$productId])[$productId];
        [$terms, $bodyParts, $formCount, $fieldCount] = $this->terms($inv);
        $industries = $tags->where('kind', 'INDUSTRY')->pluck('name')->all();
        $body = trim(mb_substr(strip_tags((string) $p->description), 0, 2000).' '.implode(' ', $bodyParts));
        $doc = [
            'version_id' => $p->current_version_id, 'product_type' => $p->product_type, 'bundle_kind' => $p->bundle_kind, 'title' => $p->title, 'subtitle' => $p->subtitle,
            'tags' => implode(' ', $tags->pluck('name')->all()), 'category_path' => mb_substr(implode(' ', $cats->pluck('name')->all()), 0, 512),
            'category_ids' => $cats->isEmpty() ? null : ','.implode(',', $cats->pluck('id')->all()).',', 'industry_tags' => $industries === [] ? null : mb_substr(','.implode(',', $industries).',', 0, 255),
            'partner_name' => $partner, 'owner_partner_id' => (int) $p->owner_partner_id, 'body' => mb_substr($body, 0, 60000),
            'min_price_cents' => $price['price_cents'] ?? 0,
            'pricing_modes' => $price['modes'] === [] ? null : ','.implode(',', $price['modes']).',', 'install_mode' => $p->install_mode, 'depends' => $p->depends,
            'form_count' => $formCount, 'field_count' => $fieldCount, 'listed_at' => $p->first_listed_at ?? $p->created_at, 'updated_at' => now(),
        ];
        $exists = DB::table('mks_search_docs')->where('product_id', $productId)->exists();
        $exists ? DB::table('mks_search_docs')->where('product_id', $productId)->update($doc)
            : DB::table('mks_search_docs')->insert($doc + ['product_id' => $productId, 'created_at' => now()]);
        DB::table('mks_search_terms')->where('product_id', $productId)->delete();
        foreach (array_chunk(array_map(static fn ($t) => $t + ['product_id' => $productId], $terms), 500) as $chunk) {
            DB::table('mks_search_terms')->insert($chunk);
        }

        return true;
    }

    public function drop(int $productId): void
    {
        DB::table('mks_search_docs')->where('product_id', $productId)->delete();
        DB::table('mks_search_terms')->where('product_id', $productId)->delete();
    }

    /** 全量校对：在售的重建，不在售的删掉。@return array{indexed:int, dropped:int} */
    public function reindexAll(): array
    {
        $indexed = 0;
        DB::table('mkt_products')->where('status', 'ON_SALE')->orderBy('id')->select('id')->chunk(200, function ($rows) use (&$indexed) {
            foreach ($rows as $r) {
                try {
                    $this->reindex((int) $r->id) && $indexed++;
                } catch (Throwable $e) {
                    Log::warning('mks reindex failed', ['product_id' => $r->id, 'error' => $e->getMessage()]);
                }
            }
        });
        $stale = DB::table('mks_search_docs as d')->leftJoin('mkt_products as p', 'p.id', '=', 'd.product_id')
            ->where(fn ($q) => $q->whereNull('p.id')->orWhere('p.status', '<>', 'ON_SALE'))->pluck('d.product_id');
        foreach ($stale as $pid) {
            $this->drop((int) $pid);
        }

        return ['indexed' => $indexed, 'dropped' => $stale->count()];
    }

    /**
     * inventory → 字段词表 + body 片段。词条来源：表单名、字段名、选项、流程节点、打印模板、看板 / 页面、AI 小工具。
     *
     * @return array{0: list<array>, 1: list<string>, 2: int, 3: int}
     */
    public function terms(array $inv): array
    {
        $out = [];
        $body = [];
        $add = function (string $term, string $source, ?string $loc, int $weight) use (&$out) {
            $n = Text::norm($term);
            if ($n === '' || mb_strlen($n) > 64 || count($out) >= self::MAX_TERMS) {
                return;
            }
            $out[$n.'|'.$source.'|'.$loc] = ['term' => mb_substr(trim($term), 0, 128), 'norm_term' => $n, 'source' => $source, 'location' => $loc !== null ? mb_substr($loc, 0, 128) : null, 'weight' => $weight];
        };
        $fields = 0;
        $forms = (array) ($inv['forms'] ?? []);
        foreach ($forms as $f) {
            $fname = (string) ($f['name'] ?? '');
            $add($fname, 'form', null, 3);
            $body[] = $fname;
            foreach ((array) ($f['fields'] ?? []) as $x) {
                $fields++;
                $add((string) ($x['label'] ?? ''), 'field', $fname, 2);
                foreach (array_slice((array) ($x['option_labels'] ?? []), 0, 30) as $o) {
                    is_scalar($o) && $add((string) $o, 'option', $fname, 1);
                }
            }
            foreach ((array) ($f['flow']['nodes'] ?? []) as $n) {
                $add((string) ($n['name'] ?? ''), 'flow_node', $fname, 1);
            }
            foreach ((array) ($f['prints'] ?? []) as $pr) {
                $add((string) ($pr['name'] ?? ''), 'print', $fname, 2);
                $body[] = (string) ($pr['name'] ?? '');
            }
        }
        foreach ((array) ($inv['pages'] ?? []) as $pg) {
            $add((string) ($pg['name'] ?? ''), 'page', null, 1);
            $body[] = (string) ($pg['name'] ?? '');
        }
        foreach ((array) ($inv['ai_tools'] ?? []) as $t) {
            $add((string) ($t['name'] ?? ''), 'tool', null, 3);
            $body[] = trim((string) ($t['name'] ?? '').' '.(string) ($t['description'] ?? ''));
        }

        return [array_values($out), array_values(array_filter($body, static fn ($s) => $s !== '')), count($forms), $fields];
    }

    /** 伙伴名（展示 + 搜索）：自营「平台官方」；伙伴名取 partner 的 pricing-context（缓存 1 小时，取不到时保留旧值） */
    private function partnerName(int $subjectId): ?string
    {
        if ($subjectId <= 0) {
            return '平台官方';
        }
        $name = Cache::get('mks:pname:'.$subjectId);
        if (is_string($name)) {
            return $name;
        }
        try {
            $name = (string) ($this->partner->get('/market/pricing-context?subject_id='.$subjectId)['name'] ?? '');
        } catch (Throwable) {
            $name = '';
        }
        if ($name === '') {
            return DB::table('mks_search_docs')->where('owner_partner_id', $subjectId)->whereNotNull('partner_name')->value('partner_name');
        }
        Cache::put('mks:pname:'.$subjectId, $name, 3600);

        return mb_substr($name, 0, 128);
    }
}
