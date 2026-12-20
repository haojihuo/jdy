<?php

namespace App\Billing\Cost;

use Illuminate\Support\Facades\DB;

/** 成本核算的设置（cost_settings 一行一个键，值是 JSON）。没存过的键回 CostDefaults::settings() 里的默认值 */
final class CostSettings
{
    public function get(string $key, mixed $default = null): mixed
    {
        $row = DB::table('cost_settings')->where('key', $key)->value('value');
        if ($row !== null) {
            return json_decode((string) $row, true);
        }

        return CostDefaults::settings()[$key] ?? $default;
    }

    public function put(string $key, mixed $value, int $userId = 0): void
    {
        $now = now();
        $json = json_encode($value, JSON_UNESCAPED_UNICODE);
        $n = DB::table('cost_settings')->where('key', $key)->update(['value' => $json, 'updated_by' => $userId, 'updated_at' => $now]);
        if ($n === 0 && ! DB::table('cost_settings')->where('key', $key)->exists()) {
            DB::table('cost_settings')->insert(['key' => $key, 'value' => $json, 'updated_by' => $userId, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /** 页面用的设置（不含游标之类的内部键） @return array<string, mixed> */
    public function all(): array
    {
        $out = [];
        foreach (array_keys(CostDefaults::settings()) as $k) {
            $out[$k] = $this->get($k);
        }

        return $out;
    }

    public function pointMicros(): int
    {
        return Money::micros((float) $this->get('point_yuan', 0.07));
    }

    public function targetMultiple(): float
    {
        return max(1.0, (float) $this->get('target_multiple', 3));
    }
}
