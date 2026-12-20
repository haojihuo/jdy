<?php

namespace App\Jdy2Formula;

/** 一次核对的结果 */
final class CheckResult
{
    /** 核对了多少格 */
    public int $checked = 0;

    /** 不一致、但有正当原因没有拦的和补上的：原因 => 几格 @var array<string, int> */
    public array $notes = [];

    /** 对不上的 @var list<array{field: string, row: ?int, title: string, action: string, why: string}> */
    public array $problems = [];

    /** 服务端算不准的：字段 id => 原因 @var array<string, string> */
    public array $unverified = [];

    /**
     * @param  array<string, mixed>|null  $root
     * @param  array<string|int, mixed>|null  $subforms
     */
    public function __construct(public ?array $root, public ?array $subforms) {}

    public function note(string $why): void
    {
        $this->notes[$why] = ($this->notes[$why] ?? 0) + 1;
    }

    /** 第一处要拒绝的；给填写人看的话，不说正确的值是多少（里面可能用到对他隐藏的字段） */
    public function rejection(): ?string
    {
        foreach ($this->problems as $p) {
            if ($p['action'] === 'reject') {
                return $p['title'].'是按公式算出来的，提交的值和服务端算的不一致，没有保存。请刷新页面后重新填写';
            }
        }

        return null;
    }
}
