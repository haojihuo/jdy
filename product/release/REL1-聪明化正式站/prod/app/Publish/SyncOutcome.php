<?php

namespace App\Publish;

/**
 * 一次差异同步的结果。
 *
 * 与 {@see ImportOutcome} 分开是因为两者要回答的问题不同：导入回答的是
 * 「建到第几步了」（进度条），同步回答的是「这一趟改了什么」（变更清单）。
 * 硬塞进同一个结构只会让两边都带着一半用不上的字段。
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
    ) {}

    public function succeeded(): bool
    {
        return $this->status === 'succeeded';
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        return [
            'status' => $this->status,
            'changes' => $this->changes,
            'id_map' => $this->idMap,
            'errors' => $this->errors,
            'system_app_id' => $this->systemAppId,
        ];
    }
}
