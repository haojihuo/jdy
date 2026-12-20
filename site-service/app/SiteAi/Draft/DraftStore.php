<?php

namespace App\SiteAi\Draft;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * 起稿任务的状态与结果放缓存（不建表）：draft_id 随机 32 位，按「企业 + id」存，别家拿 id 也查不到。
 * 过期时间 site_ai.draft_ttl（默认 2 小时）：选定方案、换一批都在这段时间里。
 */
class DraftStore
{
    private function key(int $companyId, string $id): string
    {
        return 'site_ai:draft:'.$companyId.':'.$id;
    }

    /** @return array<string, mixed> */
    public function create(int $companyId, int $userId, bool $withReference): array
    {
        $steps = [];
        if ($withReference) {
            $steps[] = ['key' => 'reference', 'label' => '分析参考网站的栏目结构', 'state' => 'wait'];
        }
        $steps[] = ['key' => 'generate', 'label' => '生成导航、页面区块与文案', 'state' => 'wait'];
        $steps[] = ['key' => 'validate', 'label' => '校验 3 套方案', 'state' => 'wait'];
        $state = [
            'id' => Str::random(32),
            'company_id' => $companyId,
            'user_id' => $userId,
            'status' => 'running',
            'steps' => $steps,
            'created_at' => now()->toIso8601String(),
        ];
        $this->put($state);

        return $state;
    }

    /** @return array<string, mixed>|null */
    public function get(int $companyId, string $id): ?array
    {
        if (! preg_match('/^[A-Za-z0-9]{32}$/', $id)) {
            return null;
        }
        $v = Cache::get($this->key($companyId, $id));

        return is_array($v) && (int) ($v['company_id'] ?? 0) === $companyId ? $v : null;
    }

    /** @param array<string, mixed> $state */
    public function put(array $state): void
    {
        $ttl = (int) config('site_ai.draft_ttl', 7200);
        Cache::put($this->key((int) $state['company_id'], (string) $state['id']), $state, $ttl);
        // 本企业最近一次起稿（E09 P2-1：起稿中刷新 / 离开后能回到上次结果，已扣的点不白花）
        Cache::put('site_ai:draft-latest:'.(int) $state['company_id'], (string) $state['id'], $ttl);
    }

    /** 本企业最近一次、还没过期的起稿 @return array<string, mixed>|null */
    public function latest(int $companyId): ?array
    {
        $id = Cache::get('site_ai:draft-latest:'.$companyId);

        return is_string($id) ? $this->get($companyId, $id) : null;
    }

    /**
     * 改一步的状态（wait / run / done / skip / fail），没有这一步就加到校验前面。
     *
     * @param  array<string, mixed>  $state
     */
    public function step(array &$state, string $key, string $st, ?string $label = null, ?string $note = null): void
    {
        $found = false;
        foreach ($state['steps'] as &$s) {
            if ($s['key'] === $key) {
                $s['state'] = $st;
                if ($label !== null) {
                    $s['label'] = $label;
                }
                if ($note !== null) {
                    $s['note'] = $note;
                }
                $found = true;
            }
        }
        unset($s);
        if (! $found) {
            $row = ['key' => $key, 'label' => $label ?? $key, 'state' => $st] + ($note !== null ? ['note' => $note] : []);
            $state['steps'][] = $row;
        }
        $this->put($state);
    }

    /** 给前端的样子（不回企业号、用户号） @param array<string, mixed> $state @return array<string, mixed> */
    public static function present(array $state): array
    {
        unset($state['company_id'], $state['user_id']);

        return $state;
    }
}
