<?php

namespace App\Domain\Generation\Precheck;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 一类导入前校验规则。
 *
 * 规则按五类拆开（目录/字段/关联/审批/打印），因为前端的问题清单就是这么分组的，
 * 而且每类规则的定位坐标不一样 —— 字段问题要跳到字段，打印问题要跳到那张模板。
 */
interface PrecheckRule
{
    public function category(): string;

    public function check(Blueprint $blueprint, PrecheckReport $report): void;
}
