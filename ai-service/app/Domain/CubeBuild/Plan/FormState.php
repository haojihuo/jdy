<?php

namespace App\Domain\CubeBuild\Plan;

/** 一张表单在这个系统里到哪一步了 */
final class FormState
{
    public Canvas $canvas;

    /** 以前或这次已经存进系统 */
    public bool $saved = false;

    /** 这次搭建里最近一批的状态；null = 这次还没排 */
    public ?string $status = null;

    /** 最近一批的 ref，给后面的批写依赖 */
    public ?string $ref = null;

    /** 这次排了几批 */
    public int $count = 0;

    public ?int $columnId = null;

    /** 人建的：只引用，绝不改 */
    public bool $human = false;

    /** 人删掉或撤回过的：不再建 */
    public bool $gone = false;

    public string $name;

    public bool $flowPlanned = false;

    public function __construct(string $name)
    {
        $this->name = $name;
        $this->canvas = new Canvas;
    }

    /** 已经有了，或者排在前面：别的表单可以选它的数据 */
    public function available(): bool
    {
        return ! $this->gone && ($this->human || $this->saved || $this->status !== null);
    }

    public function busy(): bool
    {
        return in_array($this->status, ['pending', 'claimed'], true);
    }
}
