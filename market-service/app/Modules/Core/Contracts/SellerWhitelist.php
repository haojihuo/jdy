<?php

namespace App\Modules\Core\Contracts;

/** 伙伴上架白名单（K1 邀请制）。MB 实现，MS2 SelfApply 审核通过后调 add。默认 NullSellerWhitelist：谁都不在名单里 */
interface SellerWhitelist
{
    public function contains(int $subjectId): bool;

    public function add(int $subjectId, string $source, int $operatorId): void;
}
