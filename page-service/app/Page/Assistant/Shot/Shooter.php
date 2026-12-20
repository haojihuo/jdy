<?php

namespace App\Page\Assistant\Shot;

/** 给一版编译好的页面拍一张图，顺带做程序检查。自动测试里换成假的。 */
interface Shooter
{
    public function available(): bool;

    /**
     * @param  array<string, mixed>  $fixtures  喂给页面的东西：{boot: {...}, data: {数据源名: {items, total}}}
     * @return array{png: string, width: int, height: int, findings: list<string>}
     *
     * @throws ShotFailed
     */
    public function shoot(string $bundleKey, string $runtime, array $fixtures): array;
}
