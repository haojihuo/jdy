<?php

namespace App\Domain\Memory;

use App\Models\AiGenSession;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * 记忆库的读写（契约 30 · 2.6）。权限由调用方判（控制器 / 待确认操作的执行器），这里只管数据。
 */
class MemoryService
{
    public const MAX_LENGTH = 500;

    /** 企业级最多多少条、每个会话最多多少条 */
    public const MAX_PER_SCOPE = 100;

    /** @return Collection<int, Memory> 企业级的在前，会话自己的在后 */
    public function list(int $companyId, ?AiGenSession $session): Collection
    {
        return Memory::query()
            ->where('company_id', $companyId)
            ->where(function ($q) use ($session): void {
                $q->where('scope', Memory::SCOPE_COMPANY);
                if ($session !== null) {
                    $q->orWhere(fn ($s) => $s->where('scope', Memory::SCOPE_SESSION)->where('session_id', $session->id));
                }
            })
            ->orderBy('scope')->orderBy('id')
            ->get();
    }

    /** @throws InvalidArgumentException */
    public function create(int $companyId, string $scope, ?AiGenSession $session, string $content, int $userId, string $source = Memory::SOURCE_MANUAL): Memory
    {
        $content = self::clean($content);
        if (! in_array($scope, [Memory::SCOPE_COMPANY, Memory::SCOPE_SESSION], true)) {
            throw new InvalidArgumentException('请选择这条记忆用在整个企业，还是只用在这套系统。');
        }
        if ($scope === Memory::SCOPE_SESSION && ($session === null || (int) $session->company_id !== $companyId)) {
            throw new InvalidArgumentException('没有找到要记在哪套系统上，请打开那套系统再试。');
        }
        $sessionId = $scope === Memory::SCOPE_SESSION ? (int) $session->id : null;

        $same = $this->scoped($companyId, $scope, $sessionId);
        // 同样的话已经记过：不再加一条；停用了的重新启用
        $existing = (clone $same)->where('content', $content)->first();
        if ($existing !== null) {
            if (! $existing->enabled) {
                $existing->update(['enabled' => true, 'updated_by' => $userId]);
            }

            return $existing;
        }
        if ($same->count() >= self::MAX_PER_SCOPE) {
            throw new InvalidArgumentException('记忆已经有 '.self::MAX_PER_SCOPE.' 条了，先删掉一些不用的再加。');
        }

        return Memory::query()->create([
            'company_id' => $companyId, 'scope' => $scope, 'session_id' => $sessionId, 'content' => $content,
            'enabled' => true, 'source' => $source, 'created_by' => $userId, 'updated_by' => $userId,
        ]);
    }

    /** @param  array{content?: string, enabled?: bool}  $input */
    public function update(Memory $memory, array $input, int $userId): Memory
    {
        $attrs = ['updated_by' => $userId];
        if (array_key_exists('content', $input)) {
            $attrs['content'] = self::clean((string) $input['content']);
        }
        if (array_key_exists('enabled', $input)) {
            $attrs['enabled'] = (bool) $input['enabled'];
        }
        $memory->update($attrs);

        return $memory;
    }

    public function delete(Memory $memory): void
    {
        $memory->delete();
    }

    /** 去掉不可见字符、把换行压成空格：一条记忆就是一句话，不能在提示词里另起一段 */
    public static function clean(string $content): string
    {
        $content = preg_replace('/[\p{C}\p{Zl}\p{Zp}\s]+/u', ' ', $content) ?? '';
        $content = trim($content);
        if ($content === '') {
            throw new InvalidArgumentException('请写下要记住的内容。');
        }
        if (mb_strlen($content) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('一条记忆最多 '.self::MAX_LENGTH.' 个字，请写短一些，或分成几条。');
        }

        return $content;
    }

    private function scoped(int $companyId, string $scope, ?int $sessionId): \Illuminate\Database\Eloquent\Builder
    {
        return Memory::query()->where('company_id', $companyId)->where('scope', $scope)
            ->when($sessionId !== null, fn ($q) => $q->where('session_id', $sessionId));
    }
}
