<?php

namespace App\Modules\Coop\Ports;

/**
 * D 包对 A 核心服务的依赖面（只列用到的方法）。
 *
 * 为什么不直接注入 A 的 PartnerDirectory 等类：它们是 final 类，单测里没法替身；
 * 这里定一个接口，默认实现 CorePartnerPort 转调 A，测试绑定假实现。
 */
interface PartnerPort
{
    /** @return array{id:int, subject_type:string, company_id:?int, user_id:?int, name:string, status_summary:mixed}|null */
    public function subjectByCompany(int $companyId): ?array;

    /** 按主体 id 取（A 的接口里没有，默认实现会退而读 A 的主体表） */
    public function subject(int $subjectId): ?array;

    /** @return list<array{id:int, role_type_code:string, plan_code:?string, status:string, flags:list<string>, expires_at:?string, capabilities:list<string>, activated_at?:?string}> */
    public function memberships(int $subjectId): array;

    public function can(int $membershipId, string $capability): bool;

    public function pickMembership(int $subjectId, string $capability): ?int;

    /** @return list<string> SUPER_ADMIN / PARTNER_ADMIN / COOP_MANAGER / DELEGATE_STAFF / FINANCE */
    public function staffRoles(int $companyId, int $userId): array;

    /** p_* 权益（多身份已合并）；没有配置返回 null */
    public function entitlement(int $subjectId, string $key): int|bool|string|null;

    public function setFlag(int $membershipId, string $flag, bool $on, string $reason, ?int $operatorId = null): void;

    /** 全量重算用：所有主体 id */
    public function allSubjectIds(): array;
}
