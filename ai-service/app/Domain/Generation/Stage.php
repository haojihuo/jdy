<?php

namespace App\Domain\Generation;

/**
 * 生成流水线阶段。顺序即依赖顺序：
 * 目录树没定下来就生成字段是白烧 token，字段没定下来就绑打印/审批必然对不上。
 */
enum Stage: string
{
    case Intent = 'intent';
    case Clarify = 'clarify';
    case Outline = 'outline';
    case Fields = 'fields';
    case Relations = 'relations';
    case Artifacts = 'artifacts';
    case Precheck = 'precheck';
    case Import = 'import';
    case Done = 'done';

    /** @return array<int, self> */
    public static function ordered(): array
    {
        return [
            self::Intent,
            self::Clarify,
            self::Outline,
            self::Fields,
            self::Relations,
            self::Artifacts,
            self::Precheck,
            self::Import,
            self::Done,
        ];
    }

    public function index(): int
    {
        return array_search($this, self::ordered(), true);
    }

    public function next(): ?self
    {
        return self::ordered()[$this->index() + 1] ?? null;
    }

    public function isBefore(self $other): bool
    {
        return $this->index() < $other->index();
    }

    public function isAtOrAfter(self $other): bool
    {
        return $this->index() >= $other->index();
    }

    public function label(): string
    {
        return match ($this) {
            self::Intent => '意图',
            self::Clarify => '需求确认',
            self::Outline => '目录树',
            self::Fields => '表单字段',
            self::Relations => '跨表单关联',
            self::Artifacts => '打印模板与审批流',
            self::Precheck => '导入前校验',
            self::Import => '导入',
            self::Done => '完成',
        };
    }

    /** 该阶段是否需要人工确认后才能推进 */
    public function requiresConfirmation(): bool
    {
        return match ($this) {
            self::Intent, self::Import, self::Done => false,
            default => true,
        };
    }
}
