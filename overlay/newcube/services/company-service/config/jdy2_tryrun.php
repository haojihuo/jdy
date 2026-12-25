<?php

/*
 * jdy2 overlay 新增文件（AI 换角色试用，契约 product/88 §10.2）。
 * 放测试员工、开通成员、读组织缺口这三个口用。开关默认关；口令为空也等于关。
 */
return [
    'enabled' => filter_var(env('JDY2_TRYRUN_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'token' => trim((string) env('JDY2_TRYRUN_TOKEN', '')),
];
