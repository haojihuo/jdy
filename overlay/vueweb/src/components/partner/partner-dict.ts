/**
 * 合作伙伴体系的中文名、颜色与字典（J 包共享组件，其他包只读不改）。
 *
 * 状态与限制标记以契约 Z14 为准（P4、P6 的其他叫法在这里映射）；能力清单、p_* 权益照 P1 §2.2、§3.3，
 * 公海 / 新客线索的月度上限按 Z12 用 p_pool_monthly_claims（替换 P1 的 p_pool_daily_claims）。
 * 后端的能力 / 权益字典接口可用时以接口为准，这里是兜底与展示名。
 */

export type TagType = 'success' | 'warning' | 'danger' | 'info' | 'primary';

export interface StatusMeta {
  label: string;
  type: TagType;
  /** 一句话说明（tooltip） */
  desc: string;
}

// ---------------- Z14 身份状态 ----------------

export const MEMBERSHIP_STATUS: Record<Api.PartnerCore.MembershipStatus, StatusMeta> = {
  APPLYING: { label: '申请中', type: 'info', desc: '已提交申请，等待入驻流程启动' },
  ONBOARDING: { label: '入驻中', type: 'primary', desc: '入驻流程进行中（资料、审核、缴费）' },
  ACTIVE: { label: '正常', type: 'success', desc: '身份生效，能力与权益全部可用' },
  GRACE: { label: '宽限期', type: 'warning', desc: '已到期未续费，宽限期内照常可用，请尽快续费' },
  SUSPENDED: { label: '已暂停', type: 'danger', desc: '宽限期满未续费：名录隐藏、不能接新业务，续费后恢复' },
  DEACTIVATED: { label: '已停用', type: 'danger', desc: '暂停期满或平台处罚停用，保留期满后进入退出结算' },
  EXITING: { label: '退出中', type: 'warning', desc: '正在结清在途委托、合作、投诉与欠款' },
  EXITED: { label: '已退出', type: 'info', desc: '身份已终结，资金按钱包规则结算' },
  REJECTED: { label: '已驳回', type: 'info', desc: '申请未通过' },
  WITHDRAWN: { label: '已撤回', type: 'info', desc: '申请人撤回了申请' },
};

/** P4 / P6 / 旧文档里的其他叫法 → Z14 */
const STATUS_ALIASES: Record<string, Api.PartnerCore.MembershipStatus> = {
  PENDING: 'APPLYING',
  REVIEWING: 'ONBOARDING',
  IN_REVIEW: 'ONBOARDING',
  NORMAL: 'ACTIVE',
  EXPIRED: 'GRACE',
  PAUSED: 'SUSPENDED',
  DISABLED: 'DEACTIVATED',
  QUIT: 'EXITED',
  CANCELLED: 'WITHDRAWN',
};

export function normalizeStatus(s: string | null | undefined): Api.PartnerCore.MembershipStatus | null {
  if (!s) return null;
  const up = String(s).toUpperCase();
  if (up in MEMBERSHIP_STATUS) return up as Api.PartnerCore.MembershipStatus;
  return STATUS_ALIASES[up] ?? null;
}

export function membershipStatusMeta(s: string | null | undefined): StatusMeta {
  const key = normalizeStatus(s);
  return key ? MEMBERSHIP_STATUS[key] : { label: s || '未知', type: 'info', desc: '' };
}

/** 计入「有效伙伴」的状态（能看到伙伴中心大部分页面） */
export const LIVE_STATUSES: Api.PartnerCore.MembershipStatus[] = ['ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED', 'EXITING'];
/** 未终结（同一角色同时只能有一个） */
export const OPEN_STATUSES: Api.PartnerCore.MembershipStatus[] = [
  'APPLYING',
  'ONBOARDING',
  'ACTIVE',
  'GRACE',
  'SUSPENDED',
  'DEACTIVATED',
  'EXITING',
];

// ---------------- Z14 限制标记 ----------------

export const HOLD_FLAGS: Record<Api.PartnerCore.HoldFlag, StatusMeta> = {
  PLATFORM_FROZEN: { label: '平台冻结', type: 'danger', desc: '调查期间停掉全部对外能力，名录隐藏；平台双人解除' },
  DEPOSIT_SHORTFALL: { label: '保证金不足', type: 'warning', desc: '不能接新委托、新合作、领取公海；补足后自动解除' },
  QUALIFICATION_EXPIRED: { label: '资质过期', type: 'warning', desc: '名录隐藏、不能接新业务；重新认证后解除' },
  PENALTY_APPEALING: { label: '违约申诉中', type: 'primary', desc: '违约账单申诉期内，对应金额已冻结' },
  ARREARS: { label: '欠费', type: 'danger', desc: '违约账单待缴：停新合作、新委托，名录下架；补缴后解除' },
  OUTREACH_BLOCKED: { label: '禁止主动联系', type: 'warning', desc: '暂停搜索企业、发意向邀约与领取线索' },
  EXPELLED: { label: '已清退', type: 'danger', desc: '平台清退，不得再入驻' },
};

const FLAG_ALIASES: Record<string, Api.PartnerCore.HoldFlag> = {
  CERT_EXPIRED: 'QUALIFICATION_EXPIRED',
  PENALTY_APPEAL: 'PENALTY_APPEALING',
  FROZEN: 'PLATFORM_FROZEN',
  BLACKLISTED: 'EXPELLED',
  DEBT: 'ARREARS',
};

export function normalizeFlag(f: string | null | undefined): Api.PartnerCore.HoldFlag | null {
  if (!f) return null;
  const up = String(f).toUpperCase();
  if (up in HOLD_FLAGS) return up as Api.PartnerCore.HoldFlag;
  return FLAG_ALIASES[up] ?? null;
}

export function holdFlagMeta(f: string | null | undefined): StatusMeta {
  const key = normalizeFlag(f);
  return key ? HOLD_FLAGS[key] : { label: f || '未知标记', type: 'info', desc: '' };
}

/** 平台可手动打 / 撤的标记（DEPOSIT_SHORTFALL、ARREARS、PENALTY_APPEALING 由系统维护） */
export const MANUAL_FLAGS: Api.PartnerCore.HoldFlag[] = [
  'PLATFORM_FROZEN',
  'QUALIFICATION_EXPIRED',
  'OUTREACH_BLOCKED',
];

// ---------------- 主体 ----------------

export const SUBJECT_STATUS: Record<Api.PartnerCore.SubjectStatus, StatusMeta> = {
  NORMAL: { label: '正常', type: 'success', desc: '' },
  INACTIVE: { label: '无有效身份', type: 'info', desc: '所有身份都已退出' },
  BLACKLISTED: { label: '已拉黑', type: 'danger', desc: '不能再申请任何角色' },
};

export const SUBJECT_TYPES: Record<Api.PartnerCore.SubjectType, string> = {
  ENTERPRISE: '企业',
  INDIVIDUAL_BUSINESS: '个体工商户',
  NATURAL_PERSON: '自然人',
};

/** 入驻资质：常用资质（可自定义编码） */
export const QUALIFICATION_DOCS: Record<string, string> = {
  BUSINESS_LICENSE: '营业执照',
  ENTERPRISE_CERT: '平台企业认证',
  REAL_NAME: '实名认证',
  INDUSTRY_CERT: '行业资质证书',
  SIGNED_AGREEMENT: '盖章合作协议',
  BANK_ACCOUNT: '对公账户证明',
};

// ---------------- 企业内伙伴事务分工（契约 §4 staffRoles） ----------------

export const STAFF_ROLES: Record<Api.PartnerCore.StaffRole, { label: string; desc: string }> = {
  SUPER_ADMIN: { label: '企业超管', desc: '自动拥有全部伙伴事务，唯一能退出、能加身份付费' },
  PARTNER_ADMIN: { label: '伙伴事务管理员', desc: '除退出外的全部伙伴事务' },
  COOP_MANAGER: { label: '合作管理', desc: '合作请求、公海与线索、对话、意向邀约' },
  DELEGATE_STAFF: { label: '委托成员', desc: '委托工作台（只看指派给自己的委托）' },
  FINANCE: { label: '伙伴财务', desc: '钱包、违约账单、年费订单' },
};

export const ASSIGNABLE_STAFF_ROLES: Api.PartnerCore.StaffRole[] = [
  'PARTNER_ADMIN',
  'COOP_MANAGER',
  'DELEGATE_STAFF',
  'FINANCE',
];

// ---------------- P2 用途 ----------------

export const FLOW_PURPOSES: Record<Api.PartnerCore.FlowPurpose, string> = {
  onboard: '入驻',
  add_role: '加身份',
  upgrade: '升级',
  downgrade: '降级',
  renew: '续费',
  exit: '退出',
  reactivate: '恢复',
  profile_change: '资料变更',
};

/**
 * 套餐上可以直接绑定流程的用途（A 的 pt_plans 只有 onboarding / renew / upgrade / exit 四列）。
 * 加身份、降级、恢复等其它用途的绑定由 B 的 /admin/flow/bindings 管，不在套餐编辑里。
 */
export const PLAN_FLOW_PURPOSES: Api.PartnerCore.FlowPurpose[] = ['onboard', 'renew', 'upgrade', 'exit'];

// ---------------- P1 §2.2 能力清单（兜底，接口 /admin/capabilities 为准） ----------------

export const CAPABILITY_GROUPS = ['基础', '曝光', '撮合', '委托', '搭建', '市场', '服务', '渠道', '结算'];

export const CAPABILITIES: Api.PartnerCore.Capability[] = [
  { code: 'CAP_CONSOLE', name: '进入伙伴控台', group: '基础', risk_level: 'LOW', phase: '一期' },
  { code: 'CAP_HOMEPAGE', name: '维护伙伴主页', group: '曝光', risk_level: 'LOW', phase: '一期' },
  { code: 'CAP_DIRECTORY', name: '进入服务商名录的资格', group: '曝光', risk_level: 'LOW', phase: '一期', system_requires: ['CAP_HOMEPAGE'] },
  { code: 'CAP_RECEIVE_COLLAB', name: '接收合作请求', group: '撮合', risk_level: 'LOW', phase: '一期' },
  { code: 'CAP_OUTREACH_POOL', name: '领取公海池 / 新客线索', group: '撮合', risk_level: 'MEDIUM', phase: '一期' },
  { code: 'CAP_OUTREACH_SEARCH', name: '搜索企业并发起意向', group: '撮合', risk_level: 'MEDIUM', phase: '一期' },
  { code: 'CAP_TEMP_CHAT', name: '与企业临时对话', group: '撮合', risk_level: 'LOW', phase: '一期', requires_any: ['CAP_RECEIVE_COLLAB', 'CAP_OUTREACH_POOL', 'CAP_OUTREACH_SEARCH'] },
  { code: 'CAP_COLLAB_MAIL', name: '通过平台发合作邮件', group: '撮合', risk_level: 'MEDIUM', phase: '一期', requires_any: ['CAP_RECEIVE_COLLAB', 'CAP_OUTREACH_POOL', 'CAP_OUTREACH_SEARCH'] },
  { code: 'CAP_DELEGATE_BUILD', name: '接受搭建委托', group: '委托', risk_level: 'HIGH', phase: '一期' },
  { code: 'CAP_DELEGATE_DATA', name: '接受数据维护委托', group: '委托', risk_level: 'HIGH', phase: '一期' },
  { code: 'CAP_DELEGATE_ADMIN', name: '接受管理类委托', group: '委托', risk_level: 'HIGH', phase: '二期', system_requires: ['CAP_DELEGATE_BUILD'] },
  { code: 'CAP_DEMO_TENANT', name: '开演示 / 打样企业', group: '搭建', risk_level: 'LOW', phase: '一期' },
  { code: 'CAP_LIST_SOFTWARE', name: '上架软件商品', group: '市场', risk_level: 'MEDIUM', phase: '市场上线后' },
  { code: 'CAP_LIST_SERVICE', name: '上架服务商品', group: '市场', risk_level: 'MEDIUM', phase: '市场二期' },
  { code: 'CAP_LIST_HARDWARE', name: '上架硬件销售条目', group: '市场', risk_level: 'HIGH', phase: '后续' },
  { code: 'CAP_LIST_HW_MODULE', name: '上架硬件接入模块', group: '市场', risk_level: 'MEDIUM', phase: '后续' },
  { code: 'CAP_HW_MODEL_LIB', name: '维护硬件型号库', group: '市场', risk_level: 'MEDIUM', phase: '后续' },
  { code: 'CAP_AFTER_SALES', name: '处理售后工单', group: '服务', risk_level: 'LOW', phase: '市场上线后', requires_any: ['CAP_LIST_SOFTWARE', 'CAP_LIST_SERVICE', 'CAP_LIST_HARDWARE', 'CAP_LIST_HW_MODULE'] },
  { code: 'CAP_REFERRAL', name: '推广链接、客户报备', group: '渠道', risk_level: 'MEDIUM', phase: '二期' },
  { code: 'CAP_SUB_CHANNEL', name: '发展下级渠道', group: '渠道', risk_level: 'HIGH', phase: '三期', system_requires: ['CAP_REFERRAL'] },
  { code: 'CAP_RESELL_PLAN', name: '替客户购买平台套餐', group: '渠道', risk_level: 'HIGH', phase: '二期' },
  { code: 'CAP_SETTLEMENT', name: '查看结算单、申请结算', group: '结算', risk_level: 'MEDIUM', phase: '二期' },
  { code: 'CAP_INVOICE_ISSUE', name: '以自己名义开票', group: '结算', risk_level: 'HIGH', phase: '二期', system_requires: ['CAP_SETTLEMENT'] },
  { code: 'CAP_CERT_ENGINEER', name: '登记平台认证工程师', group: '委托', risk_level: 'LOW', phase: '二期', requires_any: ['CAP_DELEGATE_BUILD', 'CAP_DELEGATE_DATA'] },
];

/** P1 §2.2 系统硬约束 */
export const NATURAL_PERSON_CAPS = ['CAP_CONSOLE', 'CAP_REFERRAL'];
export const ENTERPRISE_ONLY_CAPS = ['CAP_DELEGATE_BUILD', 'CAP_DELEGATE_DATA', 'CAP_DELEGATE_ADMIN'];
/** 接入持牌分账前不可勾选 */
export const LOCKED_CAPS = ['CAP_INVOICE_ISSUE'];

export function capabilityName(code: string, dict?: Api.PartnerCore.Capability[]): string {
  return (dict ?? CAPABILITIES).find((c) => c.code === code)?.name ?? CAPABILITIES.find((c) => c.code === code)?.name ?? code;
}

export const RISK_META: Record<string, StatusMeta> = {
  LOW: { label: '低风险', type: 'info', desc: '' },
  MEDIUM: { label: '中风险', type: 'warning', desc: '' },
  HIGH: { label: '高风险', type: 'danger', desc: '' },
};

// ---------------- P1 §3.3 伙伴专属权益 p_*（兜底，接口 /admin/entitlement-keys 为准） ----------------

export const PARTNER_ENTITLEMENT_KEYS: Api.PartnerCore.EntitlementKey[] = [
  { key: 'p_directory_listed', name: '进入服务商名录', type: 'BOOL', required_caps: ['CAP_DIRECTORY'] },
  { key: 'p_directory_pin_weight', name: '付费排序加权', type: 'NUM', unit: '%', required_caps: ['CAP_DIRECTORY'] },
  { key: 'p_directory_badge', name: '名录套餐徽标', type: 'ENUM', required_caps: ['CAP_DIRECTORY'] },
  { key: 'p_homepage_cases', name: '主页案例数', type: 'NUM', unit: '个', required_caps: ['CAP_HOMEPAGE'] },
  { key: 'p_collab_response_hours', name: '合作请求答复时限', type: 'NUM', unit: '小时', required_caps: ['CAP_RECEIVE_COLLAB'] },
  { key: 'p_pool_monthly_claims', name: '每月公海 / 新客线索领取', type: 'MONTHLY', unit: '条', required_caps: ['CAP_OUTREACH_POOL'] },
  { key: 'p_search_daily', name: '每日搜索企业次数', type: 'DAILY', unit: '次', required_caps: ['CAP_OUTREACH_SEARCH'] },
  { key: 'p_outreach_daily', name: '每日主动发起意向', type: 'DAILY', unit: '次' },
  { key: 'p_temp_chats', name: '同时进行的临时对话', type: 'STOCK', unit: '个', required_caps: ['CAP_TEMP_CHAT'] },
  { key: 'p_collab_mails_monthly', name: '每月合作邮件', type: 'MONTHLY', unit: '封', required_caps: ['CAP_COLLAB_MAIL'] },
  { key: 'p_concurrent_delegations', name: '同时委托数', type: 'STOCK', unit: '个' },
  { key: 'p_delegation_staff', name: '可参与委托的员工数', type: 'STOCK', unit: '人' },
  { key: 'p_delegation_max_days', name: '单次委托最长期限', type: 'NUM', unit: '天' },
  { key: 'p_sandbox_systems', name: '每个委托的沙箱系统数', type: 'NUM', unit: '个', required_caps: ['CAP_DELEGATE_BUILD'] },
  { key: 'p_demo_tenants', name: '演示企业数', type: 'STOCK', unit: '个', required_caps: ['CAP_DEMO_TENANT'] },
  { key: 'p_market_listings', name: '上架商品数', type: 'STOCK', unit: '个' },
  { key: 'p_market_hw_listings', name: '上架硬件条目数', type: 'STOCK', unit: '个' },
  { key: 'p_commission_tier', name: '佣金比例档', type: 'ENUM' },
  { key: 'p_settlement_cycle', name: '结算周期档', type: 'ENUM', required_caps: ['CAP_SETTLEMENT'] },
  { key: 'p_support_level', name: '平台支持等级', type: 'ENUM' },
];

export const ENTITLEMENT_TYPE_NAMES: Record<string, string> = {
  BOOL: '开关',
  NUM: '数值上限',
  DAILY: '每日计数',
  MONTHLY: '每月计数',
  STOCK: '同时数量',
  ENUM: '档位',
};

export function partnerEntitlementName(key: string, dict?: Api.PartnerCore.EntitlementKey[]): string {
  return (
    (dict ?? PARTNER_ENTITLEMENT_KEYS).find((k) => k.key === key)?.name ??
    PARTNER_ENTITLEMENT_KEYS.find((k) => k.key === key)?.name ??
    key
  );
}

// ---------------- A 类加成的合并方式（P1 §3.2、§3.4） ----------------

export const COMBINE_MODES: Record<Api.PartnerCore.CombineMode, { label: string; desc: string }> = {
  ADD: { label: '相加', desc: '企业套餐额度 + 伙伴加成' },
  MAX: { label: '取大', desc: '企业套餐与伙伴加成取更大的' },
  MIN: { label: '取小', desc: '仅反向上限（越小越好，如定时任务最短间隔）' },
  OVERRIDE: { label: '覆盖', desc: '直接用这个值（-1 = 不限）' },
  OR: { label: '开关取或', desc: '功能开关：任一来源打开即打开' },
};

/** 计量项类型 → 默认合并方式（P1 §3.2 表） */
export function defaultCombineMode(meterType: string | null | undefined, key: string): Api.PartnerCore.CombineMode {
  if (key.startsWith('f_') || meterType === 'FEATURE') return 'OR';
  if (key === 'df_min_schedule_minutes') return 'MIN';
  if (key === 'max_super_admins') return 'MAX';
  if (meterType === 'CAP' || meterType === 'RATE') return 'MAX';
  return 'ADD';
}

// ---------------- 礼包 ----------------

export const GIFT_ITEM_TYPES: Record<Api.PartnerCore.GiftItemType, string> = {
  METER_PACK: '计量项赠送（资源包）',
  GIFT_CASH: '赠送金',
  TYPED_WALLET_GIFT: '钱包赠送余额',
  EDITION_MONTHS: '企业套餐月数',
};

export const GIFT_RELEASE: Record<Api.PartnerCore.GiftRelease, string> = {
  ON_ACTIVATE: '身份生效时',
  AFTER_DAYS: '生效满 N 天',
  ON_FIRST_RENEW: '首次续费时',
};

export const GIFT_STATUS: Record<string, StatusMeta> = {
  PENDING: { label: '待发放', type: 'info', desc: '' },
  GRANTED: { label: '已发放', type: 'success', desc: '' },
  CLAWED_BACK: { label: '已收回', type: 'warning', desc: '' },
  VOID: { label: '已作废', type: 'info', desc: '' },
};

// ---------------- 违约账单 / 复核 ----------------

export const PENALTY_STATUS: Record<string, StatusMeta> = {
  PENDING_REVIEW: { label: '待复核', type: 'info', desc: '平台双人审核中' },
  APPEALING: { label: '申诉期（冻结）', type: 'warning', desc: '申诉期内只冻结，不划走' },
  FROZEN: { label: '已冻结', type: 'warning', desc: '' },
  EXECUTED: { label: '已扣款', type: 'danger', desc: '' },
  UNPAID: { label: '待缴', type: 'danger', desc: '余额与保证金都不够，需补缴' },
  CANCEL_PENDING: { label: '撤销复核中', type: 'info', desc: '平台双人复核撤销' },
  CANCELLED: { label: '已撤销', type: 'info', desc: '' },
  REVERSED: { label: '已撤销退回', type: 'success', desc: '已扣款项原路退回' },
  OVERTURNED: { label: '申诉成立', type: 'success', desc: '已解冻' },
};

export const REVIEW_STATUS: Record<string, StatusMeta> = {
  PENDING: { label: '待复核', type: 'warning', desc: '' },
  APPROVED: { label: '已通过', type: 'success', desc: '' },
  REJECTED: { label: '已驳回', type: 'info', desc: '' },
};

export function metaOf(map: Record<string, StatusMeta>, s: string | null | undefined): StatusMeta {
  return (s && map[s]) || { label: s || '—', type: 'info', desc: '' };
}

// ---------------- 平台身份操作 ----------------

export const MEMBERSHIP_OPS: Record<
  Api.PartnerCore.MembershipOp,
  { label: string; dual: boolean; danger?: boolean; allowed: Api.PartnerCore.MembershipStatus[] }
> = {
  'assign-plan': { label: '指派档位', dual: false, allowed: ['ACTIVE', 'GRACE', 'SUSPENDED'] },
  extend: { label: '延期', dual: false, allowed: ['ACTIVE', 'GRACE', 'SUSPENDED'] },
  freeze: { label: '冻结', dual: false, danger: true, allowed: ['ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED'] },
  unfreeze: { label: '解冻', dual: true, allowed: ['ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED'] },
  deactivate: { label: '停用', dual: false, danger: true, allowed: ['ACTIVE', 'GRACE', 'SUSPENDED'] },
  restore: { label: '恢复', dual: false, allowed: ['DEACTIVATED'] },
  'force-exit': { label: '强制退出', dual: true, danger: true, allowed: ['ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED'] },
};
