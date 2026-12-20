<?php

namespace App\Modules\Coop\Ports;

/** 中心库只读（.env PARTNER_RO_DB_*）：新客线索扫描、搜索企业、企业名 */
interface CompanyPort
{
    /** @return list<array{id:int, name:string, contact:?string, contact_name:?string, contact_mobile:?string, address:?string, registered_at:?string, status:string}> */
    public function newCompaniesAfter(int $afterId, string $since, int $limit = 200): array;

    /** @param list<int> $ids  @return array<int, array{id:int, name:string, address:?string, registered_at:?string, status:string}> */
    public function companies(array $ids): array;

    /** 按名称关键词搜（只匹配企业名），返回 id 列表 @return list<int> */
    public function searchIds(string $keyword, int $limit = 500): array;

    /** 只返回有效企业（active）的 id，按注册时间倒序 @return list<int> */
    public function recentActiveIds(int $limit = 500): array;
}
