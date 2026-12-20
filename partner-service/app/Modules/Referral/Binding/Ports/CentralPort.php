<?php

namespace App\Modules\Referral\Binding\Ports;

/**
 * 中心库只读（central_ro，账号 jdy2_partner_ro，只有 SELECT）：判定「新用户的第一家公司」要的用户、企业、成员关系。
 * 查不了（没配只读库 / 连不上 / 没权限）时抛 CentralUnavailable：绑定返回 skipped（reason=ro_unavailable），票据不消费，对账任务稍后重试。
 * 测试里 app()->instance(CentralPort::class, $fake)。
 */
interface CentralPort
{
    /** @return array{id:int, mobile:?string, name:?string, created_at:?string, status:?int}|null */
    public function user(int $userId): ?array;

    /** @param list<int> $userIds @return array<int, array{id:int, mobile:?string, name:?string, created_at:?string}> */
    public function users(array $userIds): array;

    /** @return array{id:int, name:string, creator_user_id:?int, created_at:?string, status:?string}|null */
    public function company(int $companyId): ?array;

    /** @param list<int> $companyIds @return array<int, array{id:int, name:string, creator_user_id:?int, created_at:?string, status:?string}> */
    public function companies(array $companyIds): array;

    /** 该用户作为创建人建的企业，按 id 升序 @return list<array{id:int, created_at:?string}> */
    public function companiesCreatedBy(int $userId): array;

    /** 该用户所在的企业（user_companies，任何成员状态，包括别人拉他进去的）@return list<int> */
    public function memberCompanyIds(int $userId): array;

    /** 某企业的全部成员用户 id（user_companies）@return list<int> */
    public function companyMemberUserIds(int $companyId): array;
}
