<?php

namespace App\Publish;

/**
 * 一次导入（或回滚）跑完之后的结果，原样回报给 ai-service。
 */
class ImportOutcome
{
    /**
     * @param  array<string, mixed>  $progress
     * @param  array<string, mixed>  $idMap
     * @param  array<int, array<string, mixed>>  $errors
     */
    public function __construct(
        public readonly string $status,
        public readonly array $progress,
        public readonly array $idMap,
        public readonly array $errors = [],
        public readonly ?int $systemAppId = null,
    ) {}

    public function succeeded(): bool
    {
        return $this->status === 'succeeded';
    }

    /**
     * 这套系统能不能交给用户用（以及交给 AI 托管）。
     *
     * 全绿当然可以。只被套餐额度挡住也可以：应用、栏目、表单、审批流、打印模板
     * 一个不少，差的只是几张报表。这种系统判成发布失败，用户既进不去也改不了，
     * 而他能做的其实只有升级套餐 —— 把它拦在门外没有任何好处。
     */
    public function usable(): bool
    {
        return $this->succeeded() || $this->blockedOnlySoftly();
    }

    /** 记下来的失败是不是全都出自套餐额度 */
    public function blockedOnlyByQuota(): bool
    {
        return $this->blockedOnlyBy([ImportFailure::QUOTA_EXCEEDED]);
    }

    /**
     * 记下来的失败是不是全都是「软」的：额度不够、或报表的数据源还是空表。
     * 两种都不影响系统主体，也都能在条件满足后按同一条运行记录续传补齐。
     */
    public function blockedOnlySoftly(): bool
    {
        return $this->blockedOnlyBy(ImportFailure::SOFT_CODES);
    }

    /** @param  array<int, string>  $codes */
    private function blockedOnlyBy(array $codes): bool
    {
        if ($this->errors === [] || $this->status !== 'partially_succeeded') {
            return false;
        }

        foreach ($this->errors as $error) {
            if (! in_array($error['remote_code'] ?? null, $codes, true)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        return [
            'status' => $this->status,
            'progress' => $this->progress,
            'id_map' => $this->idMap,
            'errors' => $this->errors,
            'system_app_id' => $this->systemAppId,
        ];
    }
}
