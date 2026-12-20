<?php

namespace App\Jdy2Formula;

/** 表单里的一个字段（按层级挂好下级） */
final class FieldNode
{
    /** @var list<FieldNode> */
    public array $children = [];

    public ?FieldNode $parent = null;

    /** 所在的子表；主表字段为 null */
    public ?FieldNode $subform = null;

    /** 存取数据用的键：code 在前，其次 id、name @var list<string> */
    public array $keys = [];

    /** 默认值公式（{标签} 已换成 [标签]）；没有为空 */
    public string $defaultFormula = '';

    /** 实时公式 */
    public string $liveFormula = '';

    /** 默认值按哪种来：none / custom / linkage / formula */
    public string $mode = 'none';

    /** @var array{0: string, 1: string}|null 关联显示：来源单选字段 id、选中哪个值时显示 */
    public ?array $relation = null;

    public function __construct(
        public readonly string $id,
        public readonly string $code,
        public readonly string $label,
        public readonly string $type,
        public readonly bool $visible,
        public readonly bool $readonly,
        /** @var array<string, mixed> */
        public readonly array $settings,
    ) {}

    public function isFormula(): bool
    {
        return $this->liveFormula !== '' || $this->defaultFormula !== '' && $this->mode === 'formula';
    }

    public function title(): string
    {
        return $this->label !== '' ? $this->label : ($this->code !== '' ? $this->code : $this->id);
    }

    /** 自己或外层容器只读 */
    public function locked(): bool
    {
        return $this->readonly || ($this->parent !== null && $this->parent->locked());
    }

    /** 自己和外层容器都没有被设成隐藏 */
    public function shown(): bool
    {
        return $this->visible && ($this->parent === null || $this->parent->shown());
    }
}
