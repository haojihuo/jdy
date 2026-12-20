<?php

namespace App\Modules\Score\Services;

use App\Modules\Score\Support\Defaults;
use App\Modules\Score\Support\S;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 全局可配项（Z9 / D8），存 ps_settings（一键一行，值 JSON）。没存的键用 Defaults::settings() 兜底，
 * 这样以后新增配置项不用补数据。
 */
class Settings
{
    private ?array $cache = null;

    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $out = Defaults::settings();
        foreach (DB::table('ps_settings')->get() as $row) {
            $v = json_decode((string) $row->value, true);
            if (is_array($out[$row->key] ?? null) && is_array($v)) {
                $v = array_replace($out[$row->key], $v);
            }
            $out[$row->key] = $v;
        }

        return $this->cache = $out;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }

    public function use(string $name): bool
    {
        return (bool) ($this->get('uses')[$name] ?? true);
    }

    public function put(array $values, ?int $userId = null): void
    {
        $known = Defaults::settings();
        foreach ($values as $k => $v) {
            if (! array_key_exists($k, $known)) {
                continue;
            }
            DB::table('ps_settings')->updateOrInsert(['key' => $k], ['value' => json_encode($v, JSON_UNESCAPED_UNICODE), 'updated_by' => $userId, 'updated_at' => now()]);
        }
        $this->cache = null;
    }

    public function shadowUntil(): ?CarbonImmutable
    {
        $start = S::parse($this->get('shadow_started_at'));
        $days = (int) $this->get('shadow_days', 90);
        if ($start === null || $days <= 0) {
            return $days <= 0 ? null : S::now()->addDays($days); // 起点未写：按「从现在起」理解，保守视为影子期中
        }

        return $start->addDays($days);
    }

    /** 影子期：分数、标签照算，分数触发的处罚只记录不执行（P4 §10 #4、Z9） */
    public function inShadow(): bool
    {
        $until = $this->shadowUntil();

        return $until !== null && S::now() < $until;
    }

    /** 给前端的形状 */
    public function view(): array
    {
        $a = $this->all();
        $until = $this->shadowUntil();
        $a['shadow_until'] = $until?->toIso8601String();
        $a['shadow_active'] = $this->inShadow();

        return $a;
    }

    public function flush(): void
    {
        $this->cache = null;
    }
}
