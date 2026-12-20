<?php

namespace App\Billing\Points;

use App\Billing\Support\BillingException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 价目表（point_prices）。每改一次加一行（带生效时间），行 id 就是价目版本号。
 * 某个动作现在的价 = 生效时间 ≤ 现在、没撤销的最新一行。冻结时把这一行锁进预留（价格锁定：中途调价不影响这一单）。
 *
 * 调价规矩（product/44 §3.3）：涨价至少提前 30 天（points.raise_notice_days）；降价、不变可以立刻生效；
 * 还没生效的调价可以撤销；同一个动作同时只能有一条待生效的调价。
 */
class PointPrices
{
    /** @var array<string, object|null> */
    private array $cache = [];

    public function current(string $action, ?Carbon $at = null): ?object
    {
        $key = $action.'|'.($at?->getTimestamp() ?? 'now');
        if (! array_key_exists($key, $this->cache)) {
            $this->cache[$key] = DB::table('point_prices')->where('action', $action)->where('status', 1)
                ->where('effective_at', '<=', $at ?? now())->orderByDesc('effective_at')->orderByDesc('id')->first();
        }

        return $this->cache[$key];
    }

    public function currentOrFail(string $action): object
    {
        $p = $this->current($action);
        if ($p === null) {
            throw BillingException::invalid('UNKNOWN_ACTION', '价目表里没有这个动作：'.$action, ['action' => $action]);
        }

        return $p;
    }

    public function flush(): void
    {
        $this->cache = [];
    }

    /**
     * 一个动作这次要多少点（整数，向上取整）。$units = 动作单位数（张表单、分钟、张……），$chars = 这次读写的字数（超长加点用）。
     *
     * @return array{points:int, base:int, extra:int}
     */
    public static function cost(object $price, float $units, int $chars = 0): array
    {
        if (! $price->billable) {
            return ['points' => 0, 'base' => 0, 'extra' => 0];
        }
        $base = (int) ceil(max(0.0, $units) * (int) $price->points - 1e-9);
        $base = max($base, (int) $price->min_points);
        $extra = 0;
        if ((int) $price->extra_per_chars > 0 && $chars > (int) $price->extra_per_chars) {
            $extra = (int) ceil(($chars - (int) $price->extra_per_chars) / (int) $price->extra_per_chars) * (int) $price->extra_points;
            $extra = min($extra, (int) $price->extra_max);
        }

        return ['points' => $base + $extra, 'base' => $base, 'extra' => $extra];
    }

    /**
     * 客户看的价目表：每个动作现在的价，加上待生效的调价。
     *
     * @return list<array<string, mixed>>
     */
    public function table(): array
    {
        $now = now();
        $rows = DB::table('point_prices')->where('status', 1)->orderBy('sort')->orderBy('id')->get();
        $out = [];
        foreach ($rows->groupBy('action') as $action => $list) {
            $cur = $list->filter(fn ($r) => Carbon::parse($r->effective_at)->lte($now))->sortBy([['effective_at', 'desc'], ['id', 'desc']])->first();
            $next = $list->filter(fn ($r) => Carbon::parse($r->effective_at)->gt($now))->sortBy('effective_at')->first();
            if ($cur === null && $next === null) {
                continue;
            }
            $base = $cur ?? $next;
            $out[] = self::present($base) + [
                'active' => $cur !== null,
                'scheduled' => $next === null ? null : self::present($next),
            ];
        }
        usort($out, fn ($a, $b) => $a['sort'] <=> $b['sort']);

        return $out;
    }

    /** @return array<string, mixed> */
    public static function present(object $r): array
    {
        $billable = (bool) $r->billable;

        return [
            'id' => (int) $r->id,
            'action' => $r->action,
            'name' => $r->name,
            'category' => $r->category,
            'unit' => $r->unit,
            'points' => (int) $r->points,
            'min_points' => (int) $r->min_points,
            'extra_per_chars' => (int) $r->extra_per_chars,
            'extra_points' => (int) $r->extra_points,
            'extra_max' => (int) $r->extra_max,
            'billable' => $billable,
            'note' => $r->note,
            'sort' => (int) $r->sort,
            'effective_at' => Carbon::parse($r->effective_at)->toIso8601String(),
            'label' => ! $billable ? '不扣点' : ((int) $r->min_points > 0
                ? '每'.$r->unit.' '.(int) $r->points.' 点，起步 '.(int) $r->min_points.' 点'
                : (int) $r->points.' 点/'.$r->unit),
        ];
    }

    /**
     * 平台调价：加一行新价。涨价的生效时间必须在 N 天以后；降价 / 不变可以立刻。新建动作（还没有价）可以立刻。
     *
     * @param  array<string, mixed>  $in  action, name?, category?, unit?, points, min_points?, extra_*?, billable?, note?, sort?, effective_at?
     */
    public function schedule(array $in, int $operator): object
    {
        $action = (string) $in['action'];
        if (! preg_match('/^[a-z][a-z0-9_]{1,47}$/', $action)) {
            throw BillingException::invalid('INVALID_ACTION', '动作编码只能是小写字母、数字、下划线');
        }
        $cur = $this->current($action);
        $pending = DB::table('point_prices')->where('action', $action)->where('status', 1)->where('effective_at', '>', now())->first();
        if ($pending !== null) {
            throw BillingException::conflict('PRICE_CHANGE_PENDING', '这个动作已经有一条还没生效的调价，先撤销它再改', ['pending_id' => (int) $pending->id]);
        }
        $at = ! empty($in['effective_at']) ? Carbon::parse((string) $in['effective_at']) : now();
        if ($at->lt(now()->subMinute())) {
            throw BillingException::invalid('EFFECTIVE_IN_PAST', '生效时间不能早于现在');
        }
        $merged = [
            'name' => (string) ($in['name'] ?? $cur->name ?? ''),
            'category' => (string) ($in['category'] ?? $cur->category ?? ''),
            'unit' => (string) ($in['unit'] ?? $cur->unit ?? '次'),
            'points' => (int) ($in['points'] ?? $cur->points ?? 0),
            'min_points' => (int) ($in['min_points'] ?? $cur->min_points ?? 0),
            'extra_per_chars' => (int) ($in['extra_per_chars'] ?? $cur->extra_per_chars ?? 0),
            'extra_points' => (int) ($in['extra_points'] ?? $cur->extra_points ?? 0),
            'extra_max' => (int) ($in['extra_max'] ?? $cur->extra_max ?? 0),
            'billable' => (bool) ($in['billable'] ?? $cur->billable ?? true),
            'note' => array_key_exists('note', $in) ? $in['note'] : ($cur->note ?? null),
            'sort' => (int) ($in['sort'] ?? $cur->sort ?? 1000),
        ];
        if ($merged['name'] === '') {
            throw BillingException::invalid('NAME_REQUIRED', '新动作要写名称');
        }
        if ($cur !== null && self::isRaise($cur, $merged)) {
            $days = (int) config('points.raise_notice_days', 30);
            if ($at->lt(now()->addDays($days)->subMinute())) {
                throw BillingException::invalid('RAISE_NEEDS_NOTICE', '涨价至少要提前 '.$days.' 天生效，最早 '.now()->addDays($days)->timezone('Asia/Shanghai')->format('Y-m-d H:i'), [
                    'earliest' => now()->addDays($days)->toIso8601String(),
                ]);
            }
        }
        $id = DB::table('point_prices')->insertGetId(['action' => $action] + $merged + [
            'effective_at' => $at, 'status' => 1, 'created_by' => $operator, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->flush();

        return DB::table('point_prices')->where('id', $id)->first();
    }

    /** 新价比旧价贵：每单位点数、起步点数、超长加点任一项变多，或者从不扣点变成扣点 */
    public static function isRaise(object $cur, array $next): bool
    {
        if (! $cur->billable) {
            return (bool) $next['billable'] && ((int) $next['points'] > 0 || (int) $next['min_points'] > 0);
        }
        if (! $next['billable']) {
            return false;
        }
        // 改「单位」（次→秒、条→字……）无法和原价比高低，一律视同调价，走 30 天提前告知（复测 M6）
        if (isset($next['unit']) && trim((string) $next['unit']) !== trim((string) $cur->unit)) {
            return true;
        }

        return (int) $next['points'] > (int) $cur->points || (int) $next['min_points'] > (int) $cur->min_points
            || (int) $next['extra_points'] > (int) $cur->extra_points || (int) $next['extra_max'] > (int) $cur->extra_max
            || ((int) $cur->extra_per_chars > 0 && (int) $next['extra_per_chars'] > 0 && (int) $next['extra_per_chars'] < (int) $cur->extra_per_chars)
            || ((int) $cur->extra_per_chars === 0 && (int) $next['extra_per_chars'] > 0 && (int) $next['extra_points'] > 0);
    }

    /** 撤销还没生效的调价 */
    public function cancel(int $id): void
    {
        $row = DB::table('point_prices')->where('id', $id)->first();
        if ($row === null) {
            throw BillingException::notFound('这条调价不存在');
        }
        if ((int) $row->status !== 1 || Carbon::parse($row->effective_at)->lte(now())) {
            throw BillingException::conflict('PRICE_ALREADY_EFFECTIVE', '已经生效或已经撤销的价不能撤销，要改请再调一次价');
        }
        DB::table('point_prices')->where('id', $id)->update(['status' => 0, 'updated_at' => now()]);
        $this->flush();
    }
}
