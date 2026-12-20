<?php

namespace App\Billing\Cost;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 单价表：按「生效日期 ≤ 发生时间」取每个 rate_key 最新的一条，算一笔明细的真实成本。
 * 发生时间是北京时间（各账本 created_at 都按 Asia/Shanghai 存），DeepSeek 的高峰时段也按北京时间判断。
 */
final class RateBook
{
    /** @var array<string, list<object>> rate_key => 按生效日期从新到旧 */
    private array $rates = [];

    public function __construct()
    {
        $this->reload();
    }

    public function reload(): void
    {
        $this->rates = [];
        foreach (DB::table('cost_rates')->orderBy('rate_key')->orderByDesc('effective_from')->orderByDesc('id')->get() as $r) {
            $this->rates[$r->rate_key][] = $r;
        }
    }

    public function has(string $key): bool
    {
        return isset($this->rates[$key]);
    }

    public function resolve(string $key, Carbon|string $at): ?object
    {
        $day = ($at instanceof Carbon ? $at : Carbon::parse($at))->format('Y-m-d');
        foreach ($this->rates[$key] ?? [] as $r) {
            if ((string) $r->effective_from <= $day) {
                return $r;
            }
        }

        return null;
    }

    /** 模型的 rate_key；单价表里没有时回兜底键，priced = false */
    public function modelKey(string $model): array
    {
        $key = 'model:'.$model;

        return $this->has($key) ? [$key, true] : ['model:_unknown', false];
    }

    public static function inPeak(?string $windows, Carbon $at): bool
    {
        $windows = trim((string) $windows);
        if ($windows === '') {
            return false;
        }
        // 「1-5 09:00-12:00,14:00-18:00」：星期几（1 = 周一）+ 时段
        if (! preg_match('/^(\d)-(\d)\s+(.+)$/', $windows, $m)) {
            return false;
        }
        $dow = (int) $at->isoWeekday();
        if ($dow < (int) $m[1] || $dow > (int) $m[2]) {
            return false;
        }
        $hm = $at->format('H:i');
        foreach (explode(',', $m[3]) as $span) {
            [$from, $to] = array_pad(array_map('trim', explode('-', $span)), 2, '');
            if ($from !== '' && $to !== '' && $hm >= $from && $hm < $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * 按词元算：输入·没命中 × 单价 + 输入·命中 × 单价 + 输出 × 单价（每百万词元），高峰时段乘倍数。
     * 按次的单价（联网搜索、隐患接口）：调用一次算一次。
     *
     * @return array{cost: int, peak: bool}
     */
    public static function costOf(object $rate, Carbon $at, int $miss, int $hit, int $out, float $qty): array
    {
        if ($rate->pricing === 'unit') {
            return ['cost' => (int) round($qty * (int) $rate->unit_micros), 'peak' => false];
        }
        $peak = (float) $rate->peak_multiplier > 1 && self::inPeak($rate->peak_windows, $at);
        $micros = ($miss * (int) $rate->in_miss_micros + $hit * (int) $rate->in_hit_micros + $out * (int) $rate->out_micros) / 1_000_000;
        if ($peak) {
            $micros *= (float) $rate->peak_multiplier;
        }

        return ['cost' => (int) round($micros), 'peak' => $peak];
    }
}
