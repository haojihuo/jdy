<?php

namespace App\Tasks;

/**
 * 处理器声明「这条任务会写哪家企业」（W1：同一企业同时只跑 1 个写任务）。返回 0 = 只读，不加企业锁。
 * 没实现本接口的处理器按 payload.origin_company_id 加锁。
 */
interface WritesCompany
{
    public function writeCompanyId(array $payload): int;
}
