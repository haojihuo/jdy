/**
 * 平台后台 M1：「平台管理」分组的前端定义（纯数据 + 纯函数，不引 vue，node:test 可直接跑）。
 *
 * 分组与组内顺序以网关 overlay/newcube/backend/config/jdy2_platform_menu.php 为准（唯一分组表，网关 Jdy2PlatformMenuGrouper
 * 按它重排 users/menu）；这里只放分组概览页需要的标题、图标、一句话说明。改组名两边一起改。
 * 分组节点必须是真实路由（views/platform-manage/g-* 概览页）：前端 transformBackendMenuToAppMenu 会丢掉本地没有路由的 routeKey。
 */

export interface PlatformGroupDef {
  /** 分组节点 routeKey（= elegant 路由名 platform-manage_g-*） */
  key: string;
  title: string;
  localIcon: string;
  /** 概览页顶部的一句话 */
  summary: string;
}

export const PLATFORM_GROUPS: PlatformGroupDef[] = [
  {
    key: 'platform-manage_g-customer',
    title: '企业客户',
    localIcon: 'menu-customer-manage',
    summary: '平台上的企业客户：客户中心（客户 360）、客户档案、合同与企业认证审核。',
  },
  {
    key: 'platform-manage_g-billing',
    title: '套餐与计费',
    localIcon: 'menu-package-config',
    summary: '版本套餐、价格、计量项，以及每家企业的版本与钱包余额。',
  },
  {
    key: 'platform-manage_g-finance',
    title: '财务与结算',
    localIcon: 'menu-data-factory',
    summary: '对公充值审核、伙伴结算与退款追偿、计费报表与对账。',
  },
  {
    key: 'platform-manage_g-partner',
    title: '合作伙伴',
    localIcon: 'menu-external-org',
    summary: '伙伴入驻、合作等级、名册名录、线索与合作、委托监管、评分与投诉、伙伴报表。',
  },
  {
    key: 'platform-manage_g-promo',
    title: '推广与佣金',
    localIcon: 'menu-message-push',
    summary: '推广视频模板、推荐归属与推广佣金。',
  },
  {
    key: 'platform-manage_g-market',
    title: '应用市场',
    localIcon: 'menu-product-listing',
    summary: '商品与上架审核、运营位与定价、订单售后与撮合、市场治理与报表。',
  },
  {
    key: 'platform-manage_g-ai',
    title: 'AI 配置',
    localIcon: 'menu-system-manage',
    summary: 'AI 模型主备切换与 AI 生成规则。',
  },
  {
    key: 'platform-manage_g-content',
    title: '消息与内容',
    localIcon: 'menu-message-push',
    summary: '面向企业的推送消息等平台内容。',
  },
  {
    key: 'platform-manage_g-audit',
    title: '日志与审计',
    localIcon: 'menu-enterprise-audit',
    summary: '登录日志、操作审计与安全事件。',
  },
  {
    key: 'platform-manage_g-system',
    title: '系统设置',
    localIcon: 'menu-basic-settings',
    summary: '功能开关、接入通道与平台级配置。',
  },
  {
    key: 'platform-manage_g-other',
    title: '其他',
    localIcon: 'menu-default',
    summary: '还没归入分组的新页面。',
  },
];

/** 组内页面的一句话说明（没有的页面只显示标题） */
export const PLATFORM_PAGE_DESCRIPTIONS: Record<string, string> = {
  // 企业客户
  'platform-manage_customer-center': '全平台企业的套餐、活跃、搭建与健康分一览，点进去看客户 360。',
  'platform-manage_customer-manage': '企业客户档案、开通与合同。',
  'platform-manage_contract-list': '客户合同清单。',
  'platform-manage_enterprise-audit': '审核企业提交的认证资料。',
  // 套餐与计费
  'platform-manage_billing-plans': '版本套餐、价格与上下架。',
  'platform-manage_billing-meters': '按量计费的计量项与单价。',
  'platform-manage_billing-companies': '每家企业的当前版本、到期时间与钱包余额。',
  'platform-manage_package-config': '上游旧版套餐配置（已由「套餐与价格」取代）。',
  // 财务与结算
  'platform-manage_billing-finance': '审核企业对公充值的银行回单。',
  'platform-manage_billing-settlements': '伙伴结算单、退款审批、对账与追偿。',
  'platform-manage_billing-reports': '收入、消耗报表与对账。',
  // 合作伙伴
  'platform-manage_partner-reviews': '审核伙伴入驻申请。',
  'platform-manage_partner-flows': '配置伙伴入驻流程。',
  'platform-manage_partner-conditions': '入驻与升级的门槛条件。',
  'platform-manage_partner-roles': '伙伴角色类型与所需资质。',
  'platform-manage_partner-tiers': '合作等级与各收入类型的分成比例。',
  'platform-manage_partner-tier-assign': '给个别伙伴手工指定合作等级。',
  'platform-manage_partner-list': '全部伙伴名册、状态与详情。',
  'platform-manage_partner-directory': '服务商名录展示与推广位。',
  'platform-manage_partner-leads': '公海线索与新客分配。',
  'platform-manage_partner-coop': '企业与伙伴的合作及对话监管。',
  'platform-manage_partner-delegations': '伙伴代客搭建 / 运维的委托监管。',
  'platform-manage_partner-sandbox-residuals': '委托沙箱残留的清理队列。',
  'platform-manage_partner-score': '伙伴评分规则与处罚规则。',
  'platform-manage_partner-complaints': '投诉、申诉与违约账单。',
  'platform-manage_partner-reports': '入驻漏斗、合作转化、委托交付与收入报表。',
  // 推广与佣金
  'platform-manage_partner-promo-templates': '推广视频 / 海报模板。',
  'platform-manage_partner-referral': '邀请码绑定的推荐归属治理。',
  'platform-manage_partner-commission': '推广佣金明细与月度账单审批。',
  'platform-manage_distribution-report': '服务商商品分销的成交、佣金与排行（只读）。', // Q5
  // 应用市场
  'platform-manage_market-products': '市场商品总览与上下架。',
  'platform-manage_market-reviews': '审核商品上架与版本。',
  'platform-manage_market-applications': '卖家上架申请与白名单。',
  'platform-manage_market-categories': '市场类目树。',
  'platform-manage_market-slots': '首页坑位与专题。',
  'platform-manage_market-bundles': '组合售卖与平台补贴。',
  'platform-manage_market-price-rules': '定价与抽佣规则。',
  'platform-manage_market-promo': '市场促销活动。',
  'platform-manage_market-search': '搜索词、排序与推荐运营。',
  'platform-manage_market-orders': '市场订单与授权记录。',
  'platform-manage_market-after-sales': '售后、退款与赔付。',
  'platform-manage_market-quotes': '询价与报价监管。',
  'platform-manage_market-marketplace': '需求撮合。',
  'platform-manage_market-feedback': '评价、问答与举报处理。',
  'platform-manage_market-supervision': '市场内伙伴的监管与处罚。',
  'platform-manage_market-installs': '应用安装任务与残留清理。',
  'platform-manage_market-reports': '市场交易与运营报表。',
  'platform-manage_product-listing': '上游占位页。',
  // AI 配置
  'platform-manage_ai-models': 'AI 模型主备与切换。',
  'platform-manage_ai-rules': 'AI 生成系统的规则配置。',
  // 消息与内容
  'platform-manage_push-message-manage': '给企业推送平台消息。',
  'platform-manage_sys-templates': '页面示例模板、页面组件库与问卷平台模板的发布。', // X5
  'platform-manage_sys-website': '企业官网：站点管理、下线恢复、代客调整、主题区块库、内容安全审核与起稿模板。', // 企业官网 S5
  // 系统设置
  'platform-manage_sys-launch': '开业前要填的资料：收款账户、微信和支付宝、发信邮箱、第二位审核人。', // product/32 C1
  'platform-manage_sys-overview': '各功能的开关、依赖配置与健康探针，红黄绿一览。',
  'platform-manage_sys-channels': '短信、邮件、消息中心、小程序与开放平台等通道的接入状态。',
  'platform-manage_sys-docs': '打印、在线文档与单据生成的接入状态。',
  'platform-manage_sys-qr-h5': '二维码与移动 H5 的接入状态。',
  'platform-manage_sys-storage': '文件存储、备份与日志中心的状态。',
  'platform-manage_sys-domain': '域名与证书到期情况。',
  'platform-manage_sys-guards': '各项安全强制开关的当前状态。',
  'platform-manage_sys-growth': '注册邀请与推广帧印的接入状态。',
  'platform-manage_sys-custom-page': '自定义页面的模型链与限额，页面助手对哪些企业开放。', // X5
  'platform-manage_sys-changes': '少数低风险配置在线修改：发起、两人复核、服务器自动执行与回滚。', // Y5
};

export const PLATFORM_GROUP_PREFIX = 'platform-manage_g-';

export function isPlatformGroupKey(key: string | undefined | null): boolean {
  return typeof key === 'string' && key.startsWith(PLATFORM_GROUP_PREFIX);
}

export function getPlatformGroupDef(key: string): PlatformGroupDef | undefined {
  return PLATFORM_GROUPS.find((g) => g.key === key);
}

/** 菜单节点的最小形状：后端 App.Menu.Item 用 routeKey，前端 App.Global.Menu 用 key / routeKey */
export interface MenuNodeLike {
  key?: string;
  routeKey?: string;
  children?: MenuNodeLike[];
}

function nodeKey(n: MenuNodeLike): string {
  return String(n.routeKey ?? n.key ?? '');
}

/** 在菜单树里递归找某个 routeKey 的节点 */
export function findMenuNode<T extends MenuNodeLike>(nodes: readonly T[] | undefined, key: string): T | null {
  for (const n of nodes ?? []) {
    if (nodeKey(n) === key) return n;
    const hit = findMenuNode((n.children ?? []) as T[], key);
    if (hit) return hit;
  }
  return null;
}

/**
 * 分组概览页的卡片：只取后端实际下发给当前用户（并经前端清洗留下）的子项，顺序同菜单。
 * 嵌套分组（不该出现）也展开，不让页面消失。
 */
export function platformGroupEntries<T extends MenuNodeLike>(menus: readonly T[] | undefined, groupKey: string): T[] {
  const group = findMenuNode(menus, groupKey);
  const out: T[] = [];
  const walk = (list: readonly MenuNodeLike[] | undefined) => {
    for (const c of list ?? []) {
      if (isPlatformGroupKey(nodeKey(c))) walk(c.children);
      else out.push(c as T);
    }
  };
  walk(group?.children);
  return out;
}
