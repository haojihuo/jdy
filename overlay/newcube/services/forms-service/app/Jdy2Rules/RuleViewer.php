<?php

namespace App\Jdy2Rules;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay（S05-01）：校验规则是替谁跑的。
 *
 * 「不能重复」要和全表比，「关联前置」要读另一张表，两条都可能碰到这个人看不到的记录。
 * 有了它，规则引擎才分得清哪些能照实说、哪些只能笼统说：
 *   - 和看得到的记录重复：照旧说是哪个字段；
 *   - 和看不到的记录重复：仍然挡住，但只说「和已有的数据重复」，不说哪条、哪个字段；并且限次数；
 *   - 预览、试算（preview = true）：看不到的重复一律不提。预览不落库、不留痕，提了就能无限次地试。
 *
 * 没有 viewer（内部调用：AI、生成单据等，请求不带权限头）时引擎按原来的办法工作。
 */
final class RuleViewer
{
    /** 本次校验拿「看不到的范围」比过值了（比过又没存成，也要算一次试探） */
    public bool $probed = false;

    /** @param list<int>|null $createdBy 能看到谁建的记录；null = 全部 */
    public function __construct(
        public readonly int $companyId,
        public readonly int $userId,
        public readonly ?array $createdBy,
        public readonly bool $preview = false,
    ) {}

    /** @param array<string, mixed>|null $access 网关权限头解析出来的数组；null = 内部调用 */
    public static function fromAccess(int $companyId, int $userId, ?array $access, bool $preview = false): ?self
    {
        if ($access === null) {
            return null;
        }
        $ids = $access['created_by_user_ids'] ?? null;
        if (! ($access['can_read'] ?? false)) {
            $ids = [];
        }

        return new self($companyId, $userId, is_array($ids) ? array_values(array_map('intval', $ids)) : null, $preview);
    }

    public function restricted(): bool
    {
        return $this->createdBy !== null;
    }

    public function sees(int $createdBy): bool
    {
        return $this->createdBy === null || in_array($createdBy, $this->createdBy, true);
    }

    private function key(int $systemId, int $columnId): string
    {
        return 'jdy2:unseen-dup:'.$this->companyId.':'.$this->userId.':'.$systemId.':'.$columnId;
    }

    /** 试的次数用完了吗。缓存不可用时放行：宁可少一层限制，也不能让人提交不了单子 */
    public function exhausted(int $systemId, int $columnId): bool
    {
        $limit = (int) config('jdy2_form_rules.unseen_duplicate_limit', 30);
        try {
            return $limit > 0 && (int) Cache::get($this->key($systemId, $columnId), 0) >= $limit;
        } catch (\Throwable $e) {
            Log::warning('jdy2.form_rules.unseen_limit_unavailable', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /** 记一次 */
    public function hit(int $systemId, int $columnId): void
    {
        $key = $this->key($systemId, $columnId);
        $this->probed = false;
        try {
            Cache::add($key, 0, max(60, (int) config('jdy2_form_rules.unseen_duplicate_window_seconds', 3600)));
            Cache::increment($key);
        } catch (\Throwable $e) {
            Log::warning('jdy2.form_rules.unseen_limit_unavailable', ['error' => $e->getMessage()]);
        }
    }
}
