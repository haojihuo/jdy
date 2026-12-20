<?php

namespace App\Modules\Flow\Ports;

/**
 * B 包对 A 核心服务（契约 §4 固定签名）的依赖面。
 * A 的类是 final，单测没法替身，所以这里定接口：默认实现 CoreAdapter 转调 A，测试绑定假实现。
 */
interface CorePort
{
    /** @return array{id:int, subject_type:string, company_id:?int, user_id:?int, name:string, status_summary:mixed}|null */
    public function subjectByCompany(int $companyId): ?array;

    /** @return list<array<string, mixed>> [{id, role_type_code, plan_code, status, flags[], expires_at, capabilities[], activated_at?}] */
    public function memberships(int $subjectId): array;

    /** @return list<string> */
    public function staffRoles(int $companyId, int $userId): array;

    /** 入驻 / 加身份「通过」：A 把身份置 ACTIVE（membershipId=0 时 A 按 context 新建主体与身份再激活） */
    public function activate(int $membershipId, array $context): void;

    public function applyPlanChange(int $membershipId, string $toPlanCode, string $when): void;

    public function startExitSettlement(int $membershipId, string $reason): void;

    /** 续费 / 恢复：A 若提供专门方法就调，否则以 activate(context.purpose=renew|reactivate) 表达 */
    public function renew(int $membershipId, array $context): void;

    public function reactivate(int $membershipId, array $context): void;

    public function setFlag(int $membershipId, string $flag, bool $on, string $reason, ?int $operatorId = null): void;

    public function emit(string $type, array $payload, ?string $uid = null): void;

    /** @param list<array<string, mixed>> $to @param list<string> $channels */
    public function notify(string $event, array $to, array $vars, array $channels = ['inbox']): void;

    public function todo(string $kind, int $companyId, ?int $userId, string $title, string $link, ?string $dueAt = null, ?string $refKey = null): void;

    public function resolveTodo(string $refKey): void;

    /** 角色类型 / 套餐展示信息（A 的表）；拿不到返回 null。@return array{name:string, ...}|null */
    public function roleType(string $code): ?array;

    /** @return array{code:string, name:string, role_type_code:string, tier_rank:int, annual_fee_cents:?int, deposit_cents:?int, prepay_cents:?int}|null */
    public function plan(string $code): ?array;

    /** 某角色下可申请的套餐 @return list<array<string, mixed>> */
    public function plansOfRole(string $roleTypeCode): array;

    // ---- 与 A 的申请 / 订单模型对接（A 建身份与订单，B 只驱动流程）----

    /** 入驻流程已启动：A 把身份 APPLYING → ONBOARDING */
    public function startOnboarding(int $membershipId, string $instanceNo): void;

    /** 入驻 / 加身份申请失败结束：$outcome = REJECTED（驳回 / 终止 / 超时）| WITHDRAWN（撤回 / 草稿放弃）。A 负责退回已付年费与保证金 */
    public function endApplication(int $membershipId, string $outcome, string $reason, ?int $operatorId): void;

    /** 升级流程失败结束：撤销 A 的变更单 */
    public function cancelChange(int $membershipId, ?int $operatorId): void;

    /**
     * 缴费节点建单（A 的订单）：NEW → feeOrder，RENEW → renewalOrder，UPGRADE → changeOrder。幂等（同一身份 / 变更单同一张单）。
     *
     * @return array{order_no:?string, amount_cents:int, paid:bool, lines:list<array<string, mixed>>}
     */
    public function membershipOrder(string $kind, int $membershipId, ?int $changeId, ?string $toPlanCode, int $userId): array;

    /** A 的订单状态（pt_billing_orders.status：PENDING / PAID / CLOSED / REFUNDED）；查不到返回 null */
    public function orderStatus(string $orderNo): ?string;

    public function closeOrder(string $orderNo, string $reason): void;
}
