<?php

namespace App\Rbac;

/**
 * 平台权限点字典（代码种子维护；契约 product/24 F2，发布稿 product/admin-handoff/Y1-权限点.md §2，两边逐条一致，测试 CatalogTest 守护）。
 *
 * 格式 ops:<模块>:<资源>:<动作>，动作只能是 view / create / edit / delete / export / approve / sensitive。
 * level：1 普通、2 二次确认（原因）、3 双人 / 需 2FA、4 双人 + 冷静期（本波没有 L4 点）。
 * menu：持有该点即可看到的平台菜单 routeKey（只给 view 类登记；写点不单独决定菜单）。
 * group：菜单分组（= config/jdy2_platform_menu.php 的 g-*），权限点树按它分组。
 * 新增点：在对应分组追加一行 → ops:sync-permissions（部署脚本每次跑）入库；删点要先确认没有角色在用。
 */
final class Catalog
{
    public const ACTIONS = ['view', 'create', 'edit', 'delete', 'export', 'approve', 'sensitive'];

    public const KEY_PATTERN = '/^ops:[a-z][a-z0-9-]{0,31}:[a-z][a-z0-9-]{0,31}:(view|create|edit|delete|export|approve|sensitive)$/';

    /** 分组：key => 标题（顺序 = 权限点树顺序） */
    public const GROUPS = [
        'g-customer' => '企业客户',
        'g-billing' => '套餐与计费',
        'g-finance' => '财务与结算',
        'g-partner' => '合作伙伴',
        'g-promo' => '推广与佣金',
        'g-market' => '应用市场',
        'g-ai' => 'AI 配置',
        'g-content' => '消息与内容',
        'g-audit' => '日志与审计',
        'g-system' => '系统设置',
    ];

    private const M = 'platform-manage_';

    /**
     * @return list<array{key: string, name: string, level: int, menu: ?string, group: string}>
     */
    public static function all(): array
    {
        static $rows = null;
        if ($rows !== null) {
            return $rows;
        }
        $rows = [];
        foreach (self::raw() as $group => $items) {
            foreach ($items as [$key, $name, $level, $menu]) {
                $rows[] = ['key' => $key, 'name' => $name, 'level' => $level, 'menu' => $menu === null ? null : self::M.$menu, 'group' => $group];
            }
        }

        return $rows;
    }

    /** @return array<string, array{key: string, name: string, level: int, menu: ?string, group: string}> */
    public static function byKey(): array
    {
        $out = [];
        foreach (self::all() as $r) {
            $out[$r['key']] = $r;
        }

        return $out;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_column(self::all(), 'key');
    }

    public static function exists(string $key): bool
    {
        return isset(self::byKey()[$key]);
    }

    /** 级别 ≥3 的点（网关按它判断写请求要不要 2FA 凭证） @return list<string> */
    public static function stepUpKeys(): array
    {
        return array_values(array_map(fn ($r) => $r['key'], array_filter(self::all(), fn ($r) => $r['level'] >= 3)));
    }

    /**
     * [key, 名称, 级别, 菜单 routeKey 去掉 platform-manage_ 前缀（null = 不单独决定菜单）]
     *
     * @return array<string, list<array{0: string, 1: string, 2: int, 3: ?string}>>
     */
    private static function raw(): array
    {
        return [
            'g-customer' => [
                ['ops:customer:center:view', '客户中心：查看列表与 360 详情', 1, 'customer-center'],
                ['ops:customer:center:edit', '客户中心：标签、刷新快照', 1, null],
                ['ops:customer:score:edit', '健康评分规则：提交修改', 2, null],
                ['ops:customer:score:approve', '健康评分规则：复核', 2, null],
                ['ops:customer:manage:view', '客户管理（上游）：查看', 1, 'customer-manage'],
                ['ops:customer:followup:edit', '客户跟进记录：编辑', 1, null],
                ['ops:customer:contract:view', '合同列表：查看', 1, 'contract-list'],
                ['ops:customer:contract:edit', '客户合同：新增 / 修改 / 删除', 2, null],
                ['ops:customer:cert:view', '企业认证审核：查看', 1, 'enterprise-audit'],
                ['ops:customer:cert:approve', '企业认证审核：通过 / 驳回', 2, null],
                ['ops:customer:lifecycle:create', '代建企业（POST /companies）', 3, null],
                ['ops:customer:lifecycle:edit', '修改 / 注销其他企业（companies/{id} 写）', 3, null],
                // Y2 客户运维动作（custops cs_ops_requests）
                ['ops:customer:ops-request:view', '客户运维单：查看', 1, null],
                ['ops:customer:ops-request:approve', '客户运维单：复核并执行', 3, null],
                ['ops:customer:status:edit', '运维动作：暂停 / 恢复企业', 3, null],
                ['ops:customer:freeze:edit', '运维动作：冻结 / 解冻', 3, null],
                ['ops:customer:extend:edit', '运维动作：延期订阅', 3, null],
                ['ops:customer:gift:create', '运维动作：赠送点数 / 资源包 / 天数', 3, null],
                ['ops:customer:subscription:edit', '改套餐版本（上游 change-plan / extend-period、运维动作改版本）', 3, null],
                ['ops:customer:partner-grant:delete', '运维动作：撤销服务商授权', 3, null],
                ['ops:customer:admin-reset:sensitive', '运维动作：重置企业超管（发重置链接）', 3, null],
                ['ops:customer:system-trash:view', '已删除系统留底：查看', 1, 'system-trash'],
                ['ops:customer:system-trash:edit', '已删除系统留底：找回 / 延长 / 改保留期', 3, null],
                // Y3 只读代查看
                ['ops:customer:support:view', '代查看：查看授权与会话记录', 1, null],
                ['ops:customer:support:sensitive', '代查看：发起只读代查看', 3, null],
                ['ops:customer:support:approve', '代查看：复核他人发起的代查看', 3, null],
                // 到期与数据释放（product/67）
                ['ops:customer:data-release:view', '到期与数据释放：查看', 1, 'data-release'],
                ['ops:customer:data-release:edit', '到期与数据释放：改规则、提交批次、暂停、单家延长或恢复', 3, null],
                ['ops:customer:data-release:approve', '到期与数据释放：批准规则、批次、恢复运行', 3, null],
            ],
            'g-billing' => [
                ['ops:billing:plan:view', '套餐与价格 / 钱包类型：查看', 1, 'billing-plans'],
                ['ops:billing:plan:edit', '套餐与价格 / 钱包类型：修改（改套餐）', 3, null],
                ['ops:billing:meter:view', '计量项：查看', 1, 'billing-meters'],
                ['ops:billing:meter:edit', '计量项：修改', 2, null],
                ['ops:billing:company:view', '企业费用：查看', 1, 'billing-companies'],
                ['ops:billing:company:edit', '企业费用：其他写操作', 2, null],
                ['ops:billing:subscription:edit', '企业费用：设置企业套餐', 3, null],
                ['ops:billing:grant:create', '企业费用：赠送额度', 3, null],
                ['ops:billing:package:view', '套餐配置（上游 /plans）：查看', 1, 'package-config'],
                ['ops:billing:package:edit', '套餐配置（上游 /plans）：修改', 3, null],
            ],
            'g-finance' => [
                ['ops:finance:audit:view', '财务审核：查看', 1, 'billing-finance'],
                ['ops:finance:adjust:create', '钱包调账：发起', 3, null],
                ['ops:finance:adjust:approve', '钱包调账：审批', 3, null],
                ['ops:finance:credit:create', '授信 / 充值单：发起', 3, null],
                ['ops:finance:credit:approve', '授信 / 充值单：审批', 3, null],
                ['ops:finance:transfer:approve', '对公转账：审核', 3, null],
                ['ops:finance:refund:create', '退款：发起', 3, null],
                ['ops:finance:refund:approve', '退款（含市场退款）：审批', 3, null],
                ['ops:finance:settlement:view', '伙伴结算：查看', 1, 'billing-settlements'],
                ['ops:finance:settlement:edit', '伙伴结算：生成 / 复核 / 关闭 / 付款申请 / 扣保证金', 3, null],
                ['ops:finance:settlement:approve', '伙伴结算：操作单审批', 3, null],
                ['ops:finance:report:view', '报表与对账：查看', 1, 'billing-reports'],
            ],
            'g-partner' => [
                ['ops:partner:review:view', '伙伴申请审核：查看', 1, 'partner-reviews'],
                ['ops:partner:review:approve', '伙伴申请审核：通过 / 驳回', 2, null],
                ['ops:partner:flow:view', '入驻流程 / 门槛条件：查看', 1, 'partner-flows'],
                ['ops:partner:condition:view', '门槛条件：查看', 1, 'partner-conditions'],
                ['ops:partner:flow:edit', '入驻流程 / 门槛条件：修改、发布、处理任务', 2, null],
                ['ops:partner:flow:approve', '入驻流程：人工干预复核', 2, null],
                ['ops:partner:role:view', '伙伴角色与资质：查看', 1, 'partner-roles'],
                ['ops:partner:role:edit', '伙伴角色与资质：修改、发布', 2, null],
                ['ops:partner:tier:view', '合作等级 / 手工指定等级：查看', 1, 'partner-tiers'],
                ['ops:partner:tier-assign:view', '手工指定等级：查看', 1, 'partner-tier-assign'],
                ['ops:partner:tier:edit', '合作等级：修改、手工指定、重评', 2, null],
                ['ops:partner:member:view', '伙伴列表：查看', 1, 'partner-list'],
                ['ops:partner:member:edit', '伙伴列表：冻结 / 标记等', 2, null],
                ['ops:partner:directory:view', '名录与推广位：查看', 1, 'partner-directory'],
                ['ops:partner:lead:view', '公海与新客线索：查看', 1, 'partner-leads'],
                ['ops:partner:lead:edit', '公海与新客线索：分配 / 转化', 2, null],
                ['ops:partner:coop:view', '合作与对话监管：查看', 1, 'partner-coop'],
                ['ops:partner:coop:edit', '合作 / 名录：处理、冻结、配置', 2, null],
                ['ops:partner:coop:approve', '伙伴资料审核：通过 / 驳回', 2, null],
                ['ops:partner:delegation:view', '委托监管：查看', 1, 'partner-delegations'],
                ['ops:partner:delegation:edit', '委托监管：强制终止 / 强制解锁', 2, null],
                ['ops:partner:sandbox:view', '沙箱残留：查看', 1, 'partner-sandbox-residuals'],
                ['ops:partner:sandbox:edit', '沙箱残留：清理', 2, null],
                ['ops:partner:score:view', '评分与处罚规则：查看', 1, 'partner-score'],
                ['ops:partner:score:edit', '评分与处罚规则：修改', 2, null],
                ['ops:partner:score:approve', '评分模型 / 评分事件：复核', 2, null],
                ['ops:partner:complaint:view', '投诉申诉与违约：查看', 1, 'partner-complaints'],
                ['ops:partner:complaint:edit', '投诉申诉与违约：处理', 2, null],
                ['ops:partner:report:view', '伙伴报表：查看', 1, 'partner-reports'],
                ['ops:partner:misc:view', '伙伴后台其他只读接口（兜底）', 1, null],
                ['ops:partner:misc:edit', '伙伴后台其他写接口（兜底，含双审单复核）', 2, null],
            ],
            'g-promo' => [
                ['ops:promo:template:view', '推广模板：查看', 1, 'partner-promo-templates'],
                ['ops:promo:template:edit', '推广模板：修改、上下架', 1, null],
                ['ops:promo:referral:view', '推荐归属：查看', 1, 'partner-referral'],
                ['ops:promo:referral:edit', '推荐归属：发起改绑 / 解绑', 2, null],
                ['ops:promo:referral:approve', '推荐归属：改绑复核', 3, null],
                ['ops:promo:commission:view', '推广佣金：查看', 1, 'partner-commission'],
                ['ops:promo:commission:edit', '推广佣金：提交规则、生成账单、重试', 2, null],
                ['ops:promo:commission:approve', '推广佣金：规则复核、账单审批', 3, null],
                // FD7：官网上架与分销 Q5 商品分销报表（只读；market/admin/distribution/{report,lines}）
                ['ops:promo:distribution:view', '商品分销报表：查看', 1, 'distribution-report'],
            ],
            'g-market' => [
                ['ops:market:product:view', '市场商品：查看', 1, 'market-products'],
                ['ops:market:product:edit', '市场商品：修改、强制下架、召回', 2, null],
                // product/61 应用市场管理：这四个点网关一律拦（不看全局开关）
                ['ops:market:product:delete', '平台自己的商品：删除、找回', 2, null],
                ['ops:market:dispose:create', '伙伴商品：发起下架、暂停、删除、召回，撤回自己的单，通知伙伴', 2, null],
                ['ops:market:dispose:approve', '伙伴商品处理单：批准、驳回', 3, null],
                ['ops:market:appeal:edit', '伙伴申诉：处理', 2, null],
                ['ops:market:review:view', '上架审核：查看', 1, 'market-reviews'],
                ['ops:market:review:approve', '上架审核：通过 / 驳回 / 重跑', 2, null],
                ['ops:market:listing:view', '上架申请与白名单：查看', 1, 'market-applications'],
                ['ops:market:listing:edit', '上架申请与白名单：修改', 2, null],
                ['ops:market:dual:approve', '市场双审单：复核', 3, null],
                ['ops:market:category:view', '市场类目：查看', 1, 'market-categories'],
                ['ops:market:category:edit', '市场类目：修改', 1, null],
                ['ops:market:slot:view', '坑位与专题：查看', 1, 'market-slots'],
                ['ops:market:slot:edit', '坑位与专题：修改', 1, null],
                ['ops:market:bundle:view', '组合与补贴：查看', 1, 'market-bundles'],
                ['ops:market:bundle:edit', '组合与补贴：修改 / 终止', 2, null],
                ['ops:market:price:view', '定价规则：查看', 1, 'market-price-rules'],
                ['ops:market:price:edit', '定价规则：修改 / 提交 / 回滚', 3, null],
                ['ops:market:promo:view', '市场活动：查看', 1, 'market-promo'],
                ['ops:market:promo:edit', '市场活动：修改', 2, null],
                ['ops:market:promo:approve', '市场活动：审批', 2, null],
                ['ops:market:search:view', '搜索运营：查看', 1, 'market-search'],
                ['ops:market:search:edit', '搜索运营：修改 / 重建索引', 1, null],
                ['ops:market:order:view', '市场订单与授权：查看', 1, 'market-orders'],
                ['ops:market:order:edit', '市场订单：关单、授权发放 / 回收', 3, null],
                ['ops:market:aftersale:view', '售后与赔付：查看', 1, 'market-after-sales'],
                ['ops:market:aftersale:edit', '售后与赔付：处理、仲裁、赔付', 3, null],
                ['ops:market:quote:view', '询价报价监管：查看', 1, 'market-quotes'],
                ['ops:market:quote:edit', '询价报价监管：处理', 2, null],
                ['ops:market:marketplace:view', '撮合制：查看', 1, 'market-marketplace'],
                ['ops:market:marketplace:approve', '撮合制：入驻 / 切换审核', 2, null],
                ['ops:market:feedback:view', '评价问答与举报：查看', 1, 'market-feedback'],
                ['ops:market:feedback:edit', '评价问答与举报：处理', 1, null],
                ['ops:market:supervision:view', '市场伙伴监管：查看', 1, 'market-supervision'],
                ['ops:market:supervision:edit', '市场伙伴监管：处理', 2, null],
                ['ops:market:install:view', '安装任务与残留：查看', 1, 'market-installs'],
                ['ops:market:install:edit', '安装任务与残留：重试 / 处理', 2, null],
                ['ops:market:report:view', '市场报表：查看', 1, 'market-reports'],
                ['ops:market:misc:view', '市场后台其他只读接口（兜底，含上游占位页）', 1, 'product-listing'],
                ['ops:market:misc:edit', '市场后台其他写接口（兜底）', 2, null],
            ],
            'g-ai' => [
                ['ops:ai:model:view', 'AI 模型主备：查看', 1, 'ai-models'],
                ['ops:ai:model:edit', 'AI 模型主备：切换 / 探测', 2, null],
                ['ops:ai:rule:view', 'AI 生成规则：查看', 1, 'ai-rules'],
                ['ops:ai:rule:edit', 'AI 生成规则：修改', 2, null],
                ['ops:ai:prompt:view', 'AI 提示词库：查看', 1, 'sys-ai-prompts'],
                ['ops:ai:prompt:edit', 'AI 提示词库：编辑版本、提交生效', 2, null],
                ['ops:ai:prompt:approve', 'AI 提示词库：复核生效', 2, null],
                ['ops:ai:pattern:view', 'AI 模式库：查看', 1, 'sys-ai-patterns'],
                ['ops:ai:pattern:edit', 'AI 模式库：修改', 2, null],
                ['ops:ai:expert:view', 'AI 行业专家：查看用量', 1, 'sys-ai-experts'],
                // Y4
                ['ops:ai:quota:view', 'AI 额度与限流：查看', 1, 'sys-ai-quota'],
                ['ops:ai:quota:edit', 'AI 额度与限流：修改', 2, null],
                ['ops:ai:tool:view', 'AI 小工具模板与绑定规则：查看', 1, 'sys-ai-tools'],
                ['ops:ai:tool:edit', 'AI 小工具模板与绑定规则：新增 / 改版 / 下架', 2, null],
                // 平台教程问答（product/guide）
                ['ops:ai:guide:view', '教程问答：提问、查看自己的会话', 1, 'guide-chat'],
                ['ops:ai:guide-kb:view', '教程资料库：查看', 1, 'sys-guide'],
                ['ops:ai:guide-kb:edit', '教程资料库：修改、重建、处理没答好的问题', 2, null],
                // 平台 AI 配置助手（product/34）
                ['ops:ai:guide-config:edit', 'AI 配置助手：同意执行、撤回、驳回改动', 2, null],
                ['ops:ai:guide-config:approve', 'AI 配置助手：审核通过别人的改动', 3, null],
            ],
            'g-content' => [
                ['ops:content:push:view', '推送消息（上游占位）：查看', 1, 'push-message-manage'],
                ['ops:content:template:view', '平台模板：查看', 1, 'sys-templates'],
                ['ops:content:template:edit', '平台模板：修改 / 发布 / 下架', 2, null],
                // 企业官网 S5（契约 product/28 §1 S5；模块随菜单分组 g-content，见 site-handoff/S5.md）
                ['ops:content:website:view', '企业官网：站点、主题区块库、内容安全、起稿模板：查看', 1, 'sys-website'],
                ['ops:content:website-safety:edit', '企业官网内容安全：词库与外链规则维护、发布审核通过 / 驳回', 2, null],
                ['ops:content:website-status:edit', '企业官网：发起下线 / 恢复', 3, null],
                ['ops:content:website-status:approve', '企业官网：下线 / 恢复复核', 3, null],
                ['ops:content:website-assist:sensitive', '企业官网：代客调整（需客户授权）', 3, null],
                // 官网自有域名（product/51）。接口只认超级管理员，点用来进权限表和审计
                ['ops:content:website-domain:view', '官网自有域名与 CDN：查看、测试连接（仅超级管理员）', 1, null],
                ['ops:content:website-domain:edit', '官网自有域名与 CDN：设置、确认备案、停用 / 解绑（仅超级管理员）', 3, null],
            ],
            'g-audit' => [
                ['ops:audit:log:view', '日志中心：查看各类日志与时间线', 1, 'log-timeline'],
                ['ops:audit:login:view', '登录日志：查看', 1, 'log-login'],
                ['ops:audit:operation:view', '操作审计：查看', 1, 'log-audit'],
                ['ops:audit:event:view', '业务事件：查看', 1, 'log-events'],
                ['ops:audit:ai:view', 'AI 调用日志：查看', 1, 'log-ai'],
                ['ops:audit:billing:view', '计费流水日志：查看', 1, 'log-billing'],
                ['ops:audit:security:view', '安全事件：查看', 1, 'log-security'],
                ['ops:audit:system:view', '系统运行日志：查看', 1, 'log-system'],
                ['ops:audit:tail:view', '最近日志：查看', 1, 'log-tail'],
                ['ops:audit:access:view', '谁看过日志：查看', 1, 'log-access'],
                ['ops:audit:log:export', '日志导出', 2, null],
                // Y5
                ['ops:audit:chain:view', '日志哈希链校验：查看', 1, null],
            ],
            'g-system' => [
                ['ops:system:config:view', '功能开关与接入状态（8 个只读页）：查看', 1, 'sys-overview'],
                ['ops:system:channel:view', '消息与通道：查看', 1, 'sys-channels'],
                ['ops:system:doc:view', '文档与打印：查看', 1, 'sys-docs'],
                ['ops:system:qr:view', '二维码与移动 H5：查看', 1, 'sys-qr-h5'],
                ['ops:system:storage:view', '存储与备份：查看', 1, 'sys-storage'],
                ['ops:system:domain:view', '域名与证书：查看', 1, 'sys-domain'],
                ['ops:system:guard:view', '安全强制开关：查看', 1, 'sys-guards'],
                ['ops:system:growth:view', '注册与推广：查看', 1, 'sys-growth'],
                ['ops:system:config:edit', '功能配置：立即探测', 1, null],
                ['ops:system:page:view', '自定义页面配置：查看', 1, 'sys-custom-page'],
                ['ops:system:page:edit', '自定义页面配置：修改', 2, null],
                // 上线准备（product/32 C1）：收款账户、微信 / 支付宝、发信邮箱、审核人。修改只有超级管理员能做（网关另判），点只用来看页面和进审计
                ['ops:system:launch:view', '上线准备：查看', 1, 'sys-launch'],
                ['ops:system:launch:edit', '上线准备：填写 / 测试 / 停用（仅超级管理员）', 3, null],
                // Y5 配置变更单
                ['ops:system:change:view', '配置变更单：查看', 1, 'sys-changes'],
                ['ops:system:change:create', '配置变更单：发起 / 撤回', 3, null],
                ['ops:system:change:approve', '配置变更单：复核', 3, null],
                // Y1 员工与角色
                ['ops:system:staff:view', '员工与角色：查看', 1, 'sys-staff'],
                ['ops:system:staff:edit', '员工：新增 / 修改 / 停用 / 离职、数据范围、重置 2FA', 2, null],
                ['ops:system:role:view', '角色与权限点：查看', 1, null],
                ['ops:system:role:edit', '角色变更：提交（新建 / 改权限点 / 删除 / 给员工授角色）', 3, null],
                ['ops:system:role:approve', '角色变更：复核', 3, null],
                ['ops:system:user:edit', '上游 users 接口（JDY2_GW_USERS_API=platform 时）', 3, null],
            ],
        ];
    }
}
