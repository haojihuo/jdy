<?php

namespace App\Domain\CubeBuild\Plan;

/** 清单里要提醒用户的话。同类的合并成一句，顺序固定 */
final class Notes
{
    /** @var array<string, true> */
    private array $lines = [];

    /** @var array<string, int> */
    private array $manual = [];

    public function add(string $line): void
    {
        $this->lines[$line] = true;
    }

    public function manual(string $setting): void
    {
        $this->manual[$setting] = ($this->manual[$setting] ?? 0) + 1;
    }

    public function merge(self $other): void
    {
        $this->lines += $other->lines;
        foreach ($other->manual as $name => $count) {
            $this->manual[$name] = ($this->manual[$name] ?? 0) + $count;
        }
    }

    /** @return list<string> */
    public function all(): array
    {
        $out = array_keys($this->lines);

        if ($this->manual !== []) {
            $parts = [];
            foreach ($this->manual as $name => $count) {
                $parts[] = $name.' '.$count.' 处';
            }
            $out[] = '下面这些设置鼠标还点不了，搭完后请在设计器里补：'.implode('，', $parts).'。';
        }

        return $out;
    }
}
