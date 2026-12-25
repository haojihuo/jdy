<?php

namespace App\Rbac;

/**
 * 内置角色（种子；07 §2.2 精简）。super_admin 永远 = 全部权限点（含以后新增的），不能改、不能删。
 * 其余内置角色只在首次种子时按下面的规则展开成权限点；之后的修改一律走「角色变更双审」。
 * 规则：'+前缀' 加入、'-前缀' 去掉（按顺序执行，前缀匹配 key 开头；'*' = 全部）。
 */
final class BuiltinRoles
{
    public const SUPER = 'super_admin';

    public const PLATFORM_ADMIN = 'platform_admin';

    /** @return array<string, array{name: string, description: string, rules: list<string>}> */
    public static function all(): array
    {
        return [
            self::SUPER => [
                'name' => '超级管理员',
                'description' => '平台负责人（≤3 人）：全部权限点，唯一能管理员工与角色；自己的角色变更也要另一位超管复核。',
                'rules' => ['+*'],
            ],
            self::PLATFORM_ADMIN => [
                'name' => '平台管理员（过渡）',
                'description' => '与 RBAC 上线前「平台企业管理员」能做的事一致（除员工与角色管理、上游 users 接口、代建 / 注销企业、填写收款与邮箱资料）；切 on 前给现有平台管理员兜底，之后逐步换成细分角色。',
                'rules' => ['+*', '-ops:system:staff:', '-ops:system:role:', '-ops:system:user:', '-ops:customer:lifecycle:', '-ops:system:launch:edit', '-ops:content:website-domain:edit'],
            ],
            'ops_manager' => [
                'name' => '运营经理',
                'description' => '客户、套餐（写需复核）、应用市场、推广、内容、AI 提示词。不含财务写、系统运维写。',
                'rules' => ['+ops:customer:', '-ops:customer:lifecycle:', '-ops:customer:support:', '+ops:billing:', '-ops:billing:grant:', '+ops:finance:audit:view', '+ops:finance:report:view',
                    '+ops:market:', '+ops:promo:', '-ops:promo:commission:approve', '+ops:content:', '-ops:content:website-domain:edit', '+ops:ai:prompt:view', '+ops:ai:pattern:view', '+ops:ai:expert:view',
                    '+ops:partner:', '+ops:audit:operation:view', '+ops:audit:event:view', '+ops:audit:log:view'],
            ],
            'auditor' => [
                'name' => '审核员',
                'description' => '认证 / 商品 / 伙伴 / 资料审核队列与只读详情。',
                'rules' => ['+ops:customer:center:view', '+ops:customer:cert:', '+ops:partner:review:', '+ops:partner:coop:view', '+ops:partner:coop:approve', '+ops:partner:directory:view',
                    '+ops:market:review:', '+ops:market:listing:view', '+ops:market:product:view', '+ops:market:feedback:'],
            ],
            'customer_service' => [
                'name' => '客服',
                'description' => '客户中心只读、客户跟进、运维单查看与发起暂停 / 延期类动作（仍需他人复核 + 2FA）。不能导出、不能改套餐。',
                'rules' => ['+ops:customer:center:view', '+ops:customer:manage:view', '+ops:customer:followup:edit', '+ops:customer:ops-request:view', '+ops:customer:status:edit',
                    '+ops:customer:extend:edit', '+ops:customer:support:view', '+ops:customer:support:sensitive', '+ops:market:aftersale:view', '+ops:market:order:view'],
            ],
            'finance' => [
                'name' => '财务',
                'description' => '财务中心全部的查看与发起；调账 / 退款等的审批由财务主管做。',
                'rules' => ['+ops:finance:', '-ops:finance:adjust:approve', '-ops:finance:refund:approve', '-ops:finance:credit:approve', '-ops:finance:settlement:approve',
                    '+ops:billing:company:view', '+ops:billing:plan:view', '+ops:customer:center:view', '+ops:customer:contract:', '+ops:promo:commission:view', '+ops:market:order:view', '+ops:audit:billing:view'],
            ],
            'finance_lead' => [
                'name' => '财务主管',
                'description' => '财务全部 + 调账 / 退款 / 授信 / 结算的终审。',
                'rules' => ['+ops:finance:', '+ops:billing:company:view', '+ops:billing:plan:view', '+ops:customer:center:view', '+ops:customer:contract:', '+ops:promo:commission:', '+ops:market:order:view', '+ops:audit:billing:view'],
            ],
            'partner_manager' => [
                'name' => '伙伴经理',
                'description' => '合作伙伴模块与推广（佣金规则只能提交，不能终审）。',
                'rules' => ['+ops:partner:', '+ops:promo:', '-ops:promo:commission:approve', '-ops:promo:referral:approve', '+ops:customer:center:view'],
            ],
            'ai_ops' => [
                'name' => 'AI 运营',
                'description' => 'AI 配置全部、AI 调用日志。',
                'rules' => ['+ops:ai:', '+ops:audit:ai:view'],
            ],
            'sre' => [
                'name' => '运维工程师',
                'description' => '系统设置（只读页、探测、配置变更单发起）、日志中心（系统 / 最近日志）、安装任务。不含客户 / 财务数据。',
                'rules' => ['+ops:system:', '-ops:system:staff:', '-ops:system:role:', '-ops:system:user:', '-ops:system:change:approve', '-ops:system:launch:edit', '+ops:audit:system:view', '+ops:audit:tail:view',
                    '+ops:audit:security:view', '+ops:market:install:'],
            ],
            'security' => [
                'name' => '安全合规',
                'description' => '日志与审计全量（含导出与哈希链）、系统只读、配置变更复核。',
                'rules' => ['+ops:audit:', '+ops:system:config:view', '+ops:system:guard:view', '+ops:system:change:view', '+ops:system:change:approve', '+ops:system:staff:view', '+ops:system:role:view'],
            ],
            'readonly' => [
                'name' => '只读审计',
                'description' => '全部只读（view），不含任何写、导出。',
                'rules' => ['+*'],
            ],
        ];
    }

    /** @return list<string> 角色展开后的权限点（readonly 特殊：只取 view） */
    public static function expand(string $code): array
    {
        $def = self::all()[$code] ?? null;
        if ($def === null) {
            return [];
        }
        $set = [];
        $keys = Catalog::keys();
        foreach ($def['rules'] as $rule) {
            $op = $rule[0];
            $prefix = substr($rule, 1);
            foreach ($keys as $k) {
                if ($prefix === '*' || str_starts_with($k, $prefix)) {
                    if ($op === '+') {
                        $set[$k] = true;
                    } else {
                        unset($set[$k]);
                    }
                }
            }
        }
        if ($code === 'readonly') {
            $set = array_filter($set, fn ($v, $k) => str_ends_with($k, ':view'), ARRAY_FILTER_USE_BOTH);
        }
        $out = array_keys($set);
        sort($out);

        return $out;
    }
}
