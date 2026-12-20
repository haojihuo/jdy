<?php

namespace App\Publish;

/**
 * 一次差异同步的结果。
 *
 * 与 {@see ImportOutcome} 分开是因为两者要回答的问题不同：导入回答的是
 * 「建到第几步了」（进度条），同步回答的是「这一趟改了什么」（变更清单）。
 * 硬塞进同一个结构只会让两边都带着一半用不上的字段。
 *
 * 原子同步（契约 43 · 7.2）多两种结果：rolled_back（出错后在用系统已退回同步前）、
 * incomplete（退回也失败，或删除段停在半路，只能重试），并带上走到了哪一段（phase_reached）。
 * 原子模式下不再出现 partially_succeeded。
 */
class SyncOutcome
{
    /**
     * @param  array<int, string>  $changes
     * @param  array<string, mixed>  $idMap
     * @param  array<int, array<string, mixed>>  $errors
     */
    public function __construct(
        public readonly string $status,
        public readonly array $changes,
        public readonly array $idMap,
        public readonly array $errors = [],
        public readonly ?int $systemAppId = null,
        public readonly ?string $phaseReached = null,
        public readonly ?string $syncMode = null,
    ) {}

    public function succeeded(): bool
    {
        return $this->status === 'succeeded';
    }

    public function rolledBack(): bool
    {
        return $this->status === 'rolled_back';
    }

    public function incomplete(): bool
    {
        return $this->status === 'incomplete';
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        $payload = [
            'status' => $this->status,
            'changes' => $this->changes,
            'id_map' => $this->idMap,
            'errors' => $this->errors,
            'system_app_id' => $this->systemAppId,
        ];

        // 老逻辑的回报保持原样，只有原子同步才带这两项
        if ($this->syncMode !== null) {
            $payload['sync_mode'] = $this->syncMode;
            $payload['phase_reached'] = $this->phaseReached;
        }

        return $payload;
    }
}
