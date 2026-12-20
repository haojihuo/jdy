<?php

namespace App\Scoring;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 规则版本（cs_score_rules）。同一时刻只有一个 active；表还没建 / 读不了时回退 RuleSet::defaults()（版本号取 config custops.score.version）。
 * 新版本只经 RuleChangeService::approve 写入（双人复核），这里不提供直接改规则的入口。
 */
final class RuleRepository
{
    /**
     * 每次都读库（不做进程内缓存：控制器实例会被路由缓存复用，缓存会读到旧版本；调用方一次任务只取一次）。
     *
     * @return array{version: int, config: array<string, mixed>}
     */
    public function active(): array
    {
        try {
            $r = DB::table('cs_score_rules')->where('status', 'active')->orderByDesc('version')->first();
            if ($r !== null) {
                $cfg = json_decode((string) $r->config, true);

                return ['version' => (int) $r->version, 'config' => RuleSet::normalize(is_array($cfg) ? $cfg : [])];
            }
        } catch (Throwable $e) {
            Log::warning('custops.score_rules_unavailable', ['error' => class_basename($e)]);
        }

        return ['version' => (int) config('custops.score.version', 1), 'config' => RuleSet::defaults()];
    }

    /** @return array<string, mixed>|null */
    public function find(int $version): ?array
    {
        $r = DB::table('cs_score_rules')->where('version', $version)->first();

        return $r === null ? null : $this->present((array) $r, true);
    }

    /** @return list<array<string, mixed>> 新的在前 */
    public function versions(int $limit = 100): array
    {
        return DB::table('cs_score_rules')->orderByDesc('version')->limit($limit)->get()
            ->map(fn ($r) => $this->present((array) $r, false))->all();
    }

    /** @return array<string, mixed> */
    public function present(array $r, bool $withConfig): array
    {
        $out = [
            'version' => (int) $r['version'],
            'name' => (string) $r['name'],
            'note' => $r['note'],
            'status' => (string) $r['status'],
            'source' => (string) $r['source'],
            'change_id' => $r['change_id'] === null ? null : (int) $r['change_id'],
            'created_by' => (int) $r['created_by'],
            'approved_by' => (int) $r['approved_by'],
            'activated_at' => \App\Support\Times::iso($r['activated_at']),
            'retired_at' => \App\Support\Times::iso($r['retired_at']),
        ];
        if ($withConfig) {
            $cfg = json_decode((string) $r['config'], true);
            $out['config'] = is_array($cfg) ? $cfg : [];
        }

        return $out;
    }
}
