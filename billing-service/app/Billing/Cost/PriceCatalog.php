<?php

namespace App\Billing\Cost;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 「这个动作扣几点」从哪来：
 *  - 统一点数的价目表 point_prices（同事做的，交接单 PT-统一点数.md）有数据时以它为准（每个动作取生效中的最新一行）；
 *  - 否则用本模块的参考价目表 cost_actions（方案 44 §2.3 的数）。
 * 怎么归成「一次」（basis）、白话名字、单位，始终用 cost_actions 的（统一点数价目表里没有这些概念的动作也照样能算）。
 */
final class PriceCatalog
{
    /** @var array<string, object>|null */
    private ?array $items = null;

    private string $source = 'cost_actions';

    public function source(): string
    {
        $this->all();

        return $this->source;
    }

    public static function pointPricesReady(): bool
    {
        try {
            return Schema::hasTable('point_prices') && DB::table('point_prices')->where('status', 1)->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, object> action_key => {name, basis, points, min_points, extra_per, extra_points, extra_max, unit_label, note, category, sort, price_source} */
    public function all(): array
    {
        if ($this->items !== null) {
            return $this->items;
        }
        $out = [];
        foreach (DB::table('cost_actions')->orderBy('sort')->get() as $a) {
            $extra = (float) $a->extra_per_10k;
            $out[$a->action_key] = (object) [
                'action_key' => $a->action_key, 'name' => $a->name, 'category' => $a->category, 'basis' => $a->basis,
                'points' => (float) $a->points, 'min_points' => (float) $a->min_points,
                'extra_per' => $extra > 0 ? 10000 : 0, 'extra_points' => $extra, 'extra_max' => $extra > 0 ? 20 : 0,
                'unit_label' => $a->unit_label, 'note' => $a->note, 'sort' => (int) $a->sort, 'price_source' => 'cost_actions',
            ];
        }
        if (self::pointPricesReady()) {
            $this->source = 'point_prices';
            $now = now();
            $rows = DB::table('point_prices')->where('status', 1)->where('effective_at', '<=', $now)->orderBy('action')->orderByDesc('effective_at')->orderByDesc('id')->get();
            $seen = [];
            foreach ($rows as $p) {
                if (isset($seen[$p->action])) {
                    continue;
                }
                $seen[$p->action] = true;
                $base = $out[$p->action] ?? (object) ['action_key' => $p->action, 'name' => $p->name, 'category' => $p->category, 'basis' => 'run',
                    'unit_label' => $p->unit, 'note' => $p->note, 'sort' => (int) $p->sort + 1000];
                $base->points = (float) $p->points;
                $base->min_points = (float) $p->min_points;
                $base->extra_per = (int) $p->extra_per_chars;
                $base->extra_points = (float) $p->extra_points;
                $base->extra_max = (float) $p->extra_max;
                if (! $p->billable) {
                    $base->basis = 'free';
                }
                $base->price_source = 'point_prices';
                $out[$p->action] = $base;
            }
        }
        uasort($out, fn ($a, $b) => $a->sort <=> $b->sort);

        return $this->items = $out;
    }

    public function get(string $key): ?object
    {
        return $this->all()[$key] ?? null;
    }
}
