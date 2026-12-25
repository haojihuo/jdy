/**
 * 应用市场卖家侧（伙伴端 + 平台端，MF2）的中文名、颜色与字典。
 * 状态机照 M2 §2.5（商品 / 版本）、M1 §5.6（售后）、M2 §5.2 + MH（结算）、M2 §4.1（定价规则）、契约 §0.3 C1 C2（授权）。
 * 未知值原样灰色显示（后端加状态不会把页面弄崩）。
 */
import type { StatusMeta, TagType } from '@/components/partner/partner-dict';

export type { StatusMeta, TagType };

function m(label: string, type: TagType = 'info', desc = ''): StatusMeta {
  return { label, type, desc };
}

export function metaOf(map: Record<string, StatusMeta>, s: string | null | undefined): StatusMeta {
  return (s && (map[s] || map[String(s).toUpperCase()])) || { label: s || '—', type: 'info', desc: '' };
}

export function labelOf(map: Record<string, string>, s: string | null | undefined): string {
  return (s && (map[s] ?? map[String(s).toUpperCase()])) || s || '—';
}

/** 下拉选项 */
export function optionsOf(map: Record<string, StatusMeta | string>): { value: string; label: string }[] {
  return Object.entries(map).map(([value, v]) => ({ value, label: typeof v === 'string' ? v : v.label }));
}

// ---------------- 商品 ----------------

export const PRODUCT_TYPES: Record<string, string> = {
  APP_SYSTEM: '整系统',
  TEMPLATE: '模板',
  AI_TOOL: 'AI 小工具',
  BUNDLE: '组合',
  SERVICE: '服务',
  ADDON: '增值项',
};

export const TEMPLATE_SUBTYPES: Record<string, string> = {
  form: '表单模板',
  section: '栏目组',
  approval: '审批模板',
  print: '打印模板',
  dataflow: '数据流模板',
  dashboard: '看板模板',
};

export const BUNDLE_KINDS: Record<string, string> = {
  SAME_OWNER: '同服务商组合',
  CURATED: '平台组合',
  JOINT: '联合组合',
  SOLUTION: '软服一体',
  ADD_ON: '搭配购',
};

export const SERVICE_KINDS: Record<string, string> = {
  IMPLEMENT: '实施',
  TRAINING: '培训',
  CUSTOM: '定制开发',
  MIGRATION: '数据迁移',
  SUPPORT: '运维支持',
};

export const PRICING_MODES: Record<string, string> = {
  FREE: '免费',
  ONE_TIME: '买断',
  SUBSCRIPTION: '订阅',
  PER_SEAT: '按席位订阅',
  FIXED_SERVICE: '服务包价',
  PER_MANDAY: '按人天',
  MILESTONE: '里程碑',
  QUOTE: '询价',
};

export const INSTALL_MODES: Record<string, string> = { COPY: '一次性安装', MANAGED: '平台持续更新' };

export const SOURCE_TYPES: Record<string, string> = {
  own_system: '本企业系统',
  sandbox_work: '委托沙箱作品',
  delegation_work: '委托作品',
  ai_generated: 'AI 生成',
  ai_tool: 'AI 小工具',
  derived: '派生',
  platform: '平台自营',
};

export const PRODUCT_STATUS: Record<string, StatusMeta> = {
  DRAFT: m('草稿', 'info', '可随时保存，提审前不占上架名额'),
  IN_REVIEW: m('审核中', 'warning', '机审 → 试装 → 人审；旧版本照常销售'),
  APPROVED: m('待上架', 'primary', '审核已通过，点「上架」或到定时时间自动上架'),
  REJECTED: m('已驳回', 'danger', '按驳回原因修改后可重新提审'),
  ON_SALE: m('在售', 'success'),
  OFF_SHELF: m('已下架', 'info', '下架不影响已售授权、服务与结算'),
  PAUSED: m('暂停销售', 'warning', '可见不可买：价格越界宽限期满、或组合子项下架'),
  FORCE_DELISTED: m('违规下架', 'danger', '平台强制下架，整改后复制为新版本重提'),
  LOCKED: m('伙伴已冻结或退出', 'danger', '伙伴暂停 / 退出 / 清退：全部不可买，已售不受影响'),
  ARCHIVED: m('已归档', 'info', '下架满 180 天，只读，释放名额'),
};

export const PRICE_STATUS: Record<string, StatusMeta> = {
  OK: m('价格正常', 'success'),
  NEEDS_ADJUST: m('价格待调整', 'warning', '规则变更后价格越界，宽限期满未改将暂停销售'),
};

export const VERSION_STATUS: Record<string, StatusMeta> = {
  DRAFT: m('草稿', 'info'),
  PACKAGING: m('打包中', 'primary'),
  MACHINE_REVIEW: m('机审中', 'warning'),
  SMOKE_INSTALL: m('试装中', 'warning'),
  UPGRADE_DRILL: m('升级演练', 'warning'),
  MANUAL_REVIEW: m('人审中', 'warning'),
  APPROVED: m('审核通过', 'primary'),
  SIGNING: m('签名中', 'primary'),
  RELEASED: m('已发布', 'success'),
  SUPERSEDED: m('已被替代', 'info'),
  REJECTED: m('已驳回', 'danger'),
  WITHDRAWN: m('已撤回', 'info'),
  YANKED: m('已召回', 'danger', '新装不再使用该版本'),
};

export const BUILD_STATUS: Record<string, StatusMeta> = {
  QUEUED: m('排队中', 'info'),
  REQUESTED: m('排队中', 'info'),
  RUNNING: m('打包中', 'primary'),
  SUCCEEDED: m('打包成功', 'success'),
  DONE: m('打包成功', 'success'),
  FAILED: m('打包失败', 'danger'),
  BLOCKED: m('有阻断项', 'danger'),
};

export const STAGE_STATUS: Record<string, StatusMeta> = {
  PENDING: m('未开始', 'info'),
  RUNNING: m('进行中', 'primary'),
  PASSED: m('通过', 'success'),
  FAILED: m('未通过', 'danger'),
  SKIPPED: m('跳过', 'info'),
};

/** 提审各阶段（契约 §7.3） */
export const REVIEW_STAGES: { key: string; name: string; desc: string }[] = [
  { key: 'package_verify', name: '机审', desc: 'G1 市场规范 · G2 数据残留 · G3 个人信息 · G4 内容安全' },
  { key: 'smoke_install', name: '试装', desc: 'G5 审核沙箱安装 · G6 每表单录一条、审批走通、看板与打印渲染' },
  { key: 'upgrade_drill', name: '升级演练', desc: 'G7 版本 ≥ 2 时从上一版升级' },
  { key: 'fingerprint', name: '查重', desc: 'G8 结构指纹：≥ 85% 转人工、≥ 95% 疑似重复' },
  { key: 'manual_review', name: '人审', desc: '标题内容相符、截图真实、承诺可执行、定价合理' },
  { key: 'package_sign', name: '签名发布', desc: '平台签名后成为在售版本' },
];

export const JOINT_STATUS: Record<string, StatusMeta> = {
  DRAFT: m('草稿', 'info'),
  PENDING_CONSENT: m('待各方同意', 'warning'),
  ACTIVE: m('生效中', 'success'),
  PAUSED: m('暂停中', 'warning', '有参与方退出或子项下架：14 天内替换并快审，否则组合下架'),
  SUSPENDED: m('已暂停', 'warning'),
  TERMINATED: m('已终止', 'info'),
  IN_REVIEW: m('审核中', 'warning'),
  REJECTED: m('已驳回', 'danger'),
};

// ---------------- 交易 / 售后 / 服务 ----------------

export const ORDER_STATUS: Record<string, StatusMeta> = {
  PENDING_PAY: m('待付款', 'warning'),
  PENDING: m('待付款', 'warning'),
  PAID: m('已付款', 'primary'),
  FULFILLING: m('履约中', 'primary'),
  DELIVERED: m('已交付', 'success'),
  COMPLETED: m('已完成', 'success'),
  CLOSED: m('已关闭', 'info'),
  CANCELLED: m('已取消', 'info'),
  REFUNDING: m('退款中', 'warning'),
  REFUNDED: m('已退款', 'info'),
  PARTIAL_REFUNDED: m('部分退款', 'warning'),
  // MA Orders::STATES / OrderLines::TRANSITIONS 的实际值
  TRANSFER_REVIEW: m('转账审核中', 'warning', '对公转账回单审核中，订单保留 7 天'),
  PARTIAL: m('部分交付', 'primary'),
  PART_REFUNDED: m('部分退款', 'warning'),
  CREATED: m('已创建', 'info'),
  TO_INSTALL: m('待安装', 'warning'),
  INSTALLING: m('安装中', 'primary'),
  INSTALL_FAILED: m('安装失败', 'danger', '48 小时内未装成功自动退款（需平台审核一次）'),
  BLOCKED: m('受阻', 'danger'),
  ENTITLED: m('已开通', 'success'),
  IN_SERVICE: m('服务中', 'primary'),
  OWNED: m('已拥有', 'info'),
};

export const AFTER_SALE_KINDS: Record<string, string> = {
  // MA AfterSales::KINDS
  UNUSED_REFUND: '未安装退款',
  BUNDLE_PARTIAL: '组合部分退（K3）',
  MANAGED_NO_REASON: '平台持续更新的无理由退款',
  SUB_CANCEL: '订阅退订',
  INSTALL_FAILED: '安装失败退款',
  UNAVAILABLE: '商品装不了，退款',
  REPAIR: '报修',
  REFUND: '退款',
  NO_REASON_REFUND: '无理由退款',
  QUALITY: '质量问题',
  QUALITY_REFUND: '质量退款',
  INSTALL_FAIL: '安装失败',
  SERVICE: '服务未交付',
  COMPLAINT: '投诉',
};

export const AFTER_SALE_STATUS: Record<string, StatusMeta> = {
  // MA AfterSales::TRANSITIONS 的实际值
  PARTNER_HANDLING: m('待服务商处理', 'warning'),
  PARTNER_REJECTED: m('服务商不同意', 'danger', '买家可申请平台介入'),
  PLATFORM_ARBITRATION: m('平台仲裁中', 'danger'),
  REFUND_FAILED: m('退款失败', 'danger'),
  SUBMITTED: m('待服务商处理', 'warning'),
  OPEN: m('待服务商处理', 'warning'),
  PARTNER_PROCESSING: m('服务商处理中', 'primary'),
  REPAIRING: m('修复中', 'primary'),
  WAIT_BUYER: m('待买家确认', 'warning'),
  ESCALATED: m('平台介入', 'danger'),
  ARBITRATING: m('仲裁中', 'danger'),
  REFUND_REVIEW: m('待平台审核退款', 'warning', '退款要平台财务在「伙伴结算 → 退款审批」审核一次'),
  REFUNDING: m('退款中', 'warning'),
  DONE: m('已完成', 'success'),
  CLOSED: m('已关闭', 'info'),
  CANCELLED: m('已撤销', 'info'),
  REJECTED: m('已拒绝', 'danger'),
};

export const SERVICE_STATUS: Record<string, StatusMeta> = {
  // MKI：后端（Service 模块）工单状态
  WAITING_ACTIVATION: m('待开通', 'info', '组合 / 套餐付款后等待买家开通服务'),
  PENDING_ACCEPT: m('待接单', 'warning', '48 小时不接单全额自动退款'),
  TO_START: m('待开工', 'primary'),
  IN_SERVICE: m('服务中', 'primary'),
  TO_ACCEPT: m('待验收', 'warning'),
  TERMINATING: m('终止中', 'warning'),
  INTERVENING: m('平台介入', 'danger'),
  COMPLETED: m('已完成', 'success'),
  CLOSED_REFUNDED: m('已关闭退款', 'info'),
  // 旧键（兼容）
  WAIT_ACCEPT: m('待接单', 'warning', '48 小时不接单全额自动退款'),
  ACCEPTED: m('已接单', 'primary'),
  WAIT_DELEGATION: m('待买家确认委托范围', 'warning'),
  IN_PROGRESS: m('履约中', 'primary'),
  WAIT_ACCEPTANCE: m('待验收', 'warning'),
  DONE: m('已完成', 'success'),
  TERMINATED: m('已终止', 'info'),
  REFUNDED: m('已退款', 'info'),
  DISPUTED: m('平台介入', 'danger'),
};

export const MILESTONE_STATUS: Record<string, StatusMeta> = {
  PENDING: m('未开始', 'info'),
  IN_PROGRESS: m('进行中', 'primary'),
  SUBMITTED: m('待验收', 'warning'),
  ACCEPTED: m('已验收', 'success'),
  AUTO_ACCEPTED: m('自动验收', 'success'),
  REJECTED: m('验收未通过', 'danger'),
  OVERDUE: m('已逾期', 'danger'),
  REFUNDED: m('已退款', 'info'),
  SETTLED_PART: m('部分结算', 'primary'),
};

export const QUOTE_STATUS: Record<string, StatusMeta> = {
  OPEN: m('待报价', 'warning'),
  REQUESTED: m('待报价', 'warning'),
  OFFERED: m('已报价', 'primary'),
  QUOTED: m('已报价', 'primary'),
  ACCEPTED: m('买家已接受', 'success'),
  ORDERED: m('已下单', 'success'),
  DECLINED: m('已婉拒', 'info'),
  EXPIRED: m('已过期', 'info'),
  CLOSED: m('已关闭', 'info'),
};

export const PROMOTION_STATUS: Record<string, StatusMeta> = {
  PENDING_PAY: m('待付款', 'warning'),
  PENDING_REVIEW: m('待审核', 'warning'),
  IN_REVIEW: m('待审核', 'warning'),
  APPROVED: m('已排期', 'primary'),
  SCHEDULED: m('已排期', 'primary'),
  RUNNING: m('投放中', 'success'),
  ENDED: m('已结束', 'info'),
  REJECTED: m('已驳回', 'danger'),
  CANCELLED: m('已取消', 'info'),
  REFUNDED: m('已退款', 'info'),
};

export const APPLICATION_STATUS: Record<string, StatusMeta> = {
  NONE: m('未申请', 'info'),
  DRAFT: m('草稿', 'info'),
  SUBMITTED: m('审核中', 'warning'),
  APPROVED: m('已通过', 'success'),
  WHITELISTED: m('已进白名单', 'success'),
  REJECTED: m('未通过', 'danger'),
  WITHDRAWN: m('已撤回', 'info'),
};

export const LICENSE_TYPES: Record<string, string> = {
  FREE: '免费',
  PERPETUAL: '买断',
  SUBSCRIPTION: '订阅',
  TRIAL: '试用',
  GIFT: '套餐赠送',
  BUNDLED: '组合子授权',
};

export const LICENSE_STATE: Record<string, StatusMeta> = {
  ACTIVE: m('有效', 'success'),
  GRACE: m('宽限期', 'warning', '到期后 7 天宽限'),
  READONLY: m('只读', 'warning', '宽限后只读 30 天，在办审批可办完'),
  SUSPENDED: m('已停用', 'danger'),
  TRIAL_FROZEN: m('试用冻结', 'warning'),
  EXPIRED: m('已过期', 'info'),
  REFUNDED: m('已退款', 'info'),
  REVOKED: m('已撤销', 'danger'),
};

// ---------------- 结算（MH） ----------------

export const SETTLE_ITEM_STATUS: Record<string, StatusMeta> = {
  WAITING: m('待扣除', 'info', '分销佣金冷静期内；期满且对应货款到期后随结算单扣除'),
  PENDING: m('售后期内', 'info', '履约完成，售后期满后进入可结算'),
  ON_HOLD: m('售后冻结', 'warning', '买家申请售后，结束后解冻或作废'),
  DUE: m('待出单', 'primary', '已到结算日，下一期出结算单'),
  IN_STATEMENT: m('已出单', 'primary'),
  DISPUTED: m('异议中', 'danger'),
  SETTLED: m('已结算', 'success'),
  VOID: m('已作废', 'info'),
};

export const SETTLE_ITEM_TYPES: Record<string, string> = {
  SALE: '销售货款',
  RETENTION: '质保金留存',
  REFUND_REVERSAL: '退款冲回',
  ADJUST: '调账',
  MILESTONE: '里程碑货款',
  DIST_DEDUCT: '分销佣金代扣',
};

export const STATEMENT_STATUS: Record<string, StatusMeta> = {
  GENERATED: m('待确认', 'warning', '3 个工作日内确认或按行异议，逾期视为无异议'),
  PARTIAL_DISPUTED: m('部分异议', 'danger'),
  CONFIRMED: m('已确认', 'primary'),
  AWAITING_INVOICE: m('待开票', 'warning', '按「需开票金额」开采购发票并上传'),
  INVOICE_SUBMITTED: m('待验票', 'primary'),
  INVOICE_VERIFIED: m('已验票', 'primary', '可选择转预存款 / 补保证金，剩余部分等待付款'),
  PAY_PENDING_APPROVAL: m('付款审批中', 'primary'),
  PAID: m('已付款', 'success'),
  CLOSED: m('已关闭', 'info'),
  NETTED: m('已抵扣', 'info', '本期合计 ≤ 0，转入应付平台款继续抵扣'),
  RECEIVABLE_ISSUED: m('应付平台款', 'danger', '请按单对公付款，宽限 15 天'),
  RECEIVABLE_RECEIVED: m('已收款', 'success'),
};

export const STATEMENT_KINDS: Record<string, string> = {
  PURCHASE_PAYABLE: '货款结算单',
  COMMISSION_INVOICE: '佣金单（伙伴直接收款）',
  RECEIVABLE: '应付平台款',
};

export const DEBT_STAGE: Record<string, StatusMeta> = {
  NETTING: m('抵后续结算', 'warning', '先抵后续结算单，抵满 2 期且满 30 天进入下一级'),
  DEPOSIT_DUE: m('待扣保证金', 'danger'),
  RECEIVABLE_ISSUED: m('已出应付平台款', 'danger'),
  OVERDUE: m('已逾期', 'danger'),
  CLEARED: m('已结清', 'success'),
};

export const OP_KINDS: Record<string, string> = {
  PAY: '结算付款',
  DEPOSIT_DEDUCT: '扣保证金',
  ADJUST: '调账',
  VOID: '异议作废',
  RECEIVABLE_RECEIVED: '确认收到应付平台款',
  DEBT_TO_PENALTY: '欠款转违约账单',
  SETTLE_OFFSET: '抵销',
};

export const OP_STATUS: Record<string, StatusMeta> = {
  PENDING: m('待审批', 'warning'),
  APPROVED: m('已执行', 'success'),
  REJECTED: m('已驳回', 'info'),
};

export const REFUND_STATUS: Record<string, StatusMeta> = {
  PENDING: m('待审批', 'warning'),
  PROCESSING: m('处理中', 'primary'),
  REFUNDED: m('已退款', 'success'),
  REJECTED: m('已驳回', 'info'),
  FAILED: m('失败', 'danger'),
};

// ---------------- 定价规则（M2 §4） ----------------

export const RULE_LAYERS: { value: string; label: string; desc: string }[] = [
  { value: 'L0', label: '全局', desc: '全部商品' },
  { value: 'L1', label: '类目', desc: '按后台类目' },
  { value: 'L2', label: '商品类型', desc: '系统 / 模板 / AI 工具 / 服务 / 组合' },
  { value: 'L3', label: '角色套餐', desc: '伙伴角色类型 × 伙伴套餐' },
  { value: 'L4', label: '伙伴等级', desc: '按伙伴等级 / 评分档' },
  { value: 'L5', label: '伙伴合同', desc: '战略伙伴合同' },
  { value: 'L6', label: '单品特批', desc: '可破锁；要另一位平台人员批准、写原因、有效期 ≤ 180 天' },
  { value: 'LC', label: '营销活动', desc: '只作用于促销字段与佣金减免，有起止时间，不能破锁' },
];

export function layerName(l: string | null | undefined): string {
  return RULE_LAYERS.find((x) => x.value === l)?.label ?? l ?? '—';
}

export const RULE_STATUS: Record<string, StatusMeta> = {
  DRAFT: m('草稿', 'info'),
  PENDING_APPROVAL: m('待审批', 'warning', '需另一位平台管理员审批'),
  SCHEDULED: m('待生效', 'primary'),
  ACTIVE: m('生效中', 'success'),
  RETIRED: m('已停用', 'info'),
};

export const RULE_GROUPS: Record<string, string> = {
  A: 'A 定价模式',
  B: 'B 价格区间',
  C: 'C 佣金',
  D: 'D 到手',
  E: 'E 改价',
  F: 'F 促销',
  G: 'G 组合',
  H: 'H 订阅续费',
  I: 'I 试用',
  J: 'J 地区 / 行业差价',
  K: 'K 服务',
  L: 'L 售后 / 结算',
};

/** 字段注册表兜底（M2 §4.2）：后端 /price-rules/fields 不可用时用来渲染名字与类型 */
export const RULE_FIELD_FALLBACK: { code: string; group: string; label: string; type: string; merge: string; options?: string[] }[] = [
  { code: 'pricing_modes', group: 'A', label: '允许的定价模式', type: 'set', merge: 'INTERSECT', options: Object.keys(PRICING_MODES) },
  { code: 'sku_max_count', group: 'A', label: '每商品最多规格数', type: 'number', merge: 'O' },
  { code: 'price_min_cents', group: 'B', label: '标价下限', type: 'cents', merge: 'O' },
  { code: 'price_max_cents', group: 'B', label: '标价上限', type: 'cents', merge: 'O' },
  { code: 'suggested_price', group: 'B', label: '建议价', type: 'struct', merge: 'O' },
  { code: 'free_allowed', group: 'B', label: '允许免费', type: 'bool', merge: 'S' },
  { code: 'commission_rate_bp', group: 'C', label: '基础佣金', type: 'bp', merge: 'O' },
  { code: 'commission_ladder', group: 'C', label: '佣金阶梯', type: 'struct', merge: 'O' },
  { code: 'rating_float', group: 'C', label: '评分浮动', type: 'struct', merge: 'O' },
  { code: 'commission_floor_bp', group: 'C', label: '佣金下限', type: 'bp', merge: 'G' },
  { code: 'commission_ceiling_bp', group: 'C', label: '佣金上限', type: 'bp', merge: 'G' },
  { code: 'commission_fixed_cents', group: 'C', label: '每单固定服务费', type: 'cents', merge: 'O' },
  { code: 'partner_net_min_cents', group: 'D', label: '伙伴单笔最低到手', type: 'cents', merge: 'S' },
  { code: 'usage_cost_mode', group: 'D', label: 'AI 消耗计价', type: 'enum', merge: 'O', options: ['EXCLUDED', 'INCLUDED'] },
  { code: 'cost_linkage', group: 'D', label: '成本联动', type: 'struct', merge: 'O' },
  { code: 'price_change_limit', group: 'E', label: '改价频次限制', type: 'struct', merge: 'S' },
  { code: 'price_review_threshold', group: 'E', label: '触发人审的调价幅度', type: 'struct', merge: 'S' },
  { code: 'price_raise_notice_days', group: 'E', label: '涨价提前通知天数', type: 'days', merge: 'S' },
  { code: 'discount_max_pct', group: 'F', label: '单品促销最大折扣', type: 'pct', merge: 'S' },
  { code: 'promo_price_floor_cents', group: 'F', label: '促销价下限', type: 'cents', merge: 'S' },
  { code: 'promo_max_days', group: 'F', label: '单次促销最长天数', type: 'days', merge: 'S' },
  { code: 'promo_per_90d', group: 'F', label: '90 天内促销次数', type: 'number', merge: 'S' },
  { code: 'original_price_basis', group: 'F', label: '划线价口径', type: 'enum', merge: 'G', options: ['MIN_30D_DEAL', 'LIST_PRICE'] },
  { code: 'bundle_discount_max_pct', group: 'G', label: '组合最大折扣', type: 'pct', merge: 'S' },
  { code: 'bundle_price_floor_mode', group: 'G', label: '组合底价算法', type: 'struct', merge: 'O' },
  { code: 'bundle_allow_cross_partner', group: 'G', label: '允许联合组合', type: 'bool', merge: 'S' },
  { code: 'bundle_stack_promo', group: 'G', label: '组合可叠加促销', type: 'bool', merge: 'S' },
  { code: 'renewal_price_rule', group: 'H', label: '续费价格规则', type: 'struct', merge: 'O' },
  { code: 'renewal_commission_rate_bp', group: 'H', label: '续费佣金', type: 'bp', merge: 'O' },
  { code: 'subscription_terms_allowed', group: 'H', label: '允许的订阅周期', type: 'set', merge: 'INTERSECT', options: ['MONTH', 'QUARTER', 'YEAR'] },
  { code: 'trial_rule', group: 'I', label: '试用规则', type: 'struct', merge: 'O' },
  { code: 'regional_price_allowed', group: 'J', label: '允许地区差价', type: 'bool', merge: 'S' },
  { code: 'industry_price_allowed', group: 'J', label: '允许行业差价', type: 'bool', merge: 'S' },
  { code: 'price_variance_max_pct', group: 'J', label: '差价上限', type: 'pct', merge: 'S' },
  { code: 'man_day_price_range', group: 'K', label: '人天单价区间', type: 'range', merge: 'O' },
  { code: 'milestone_rule', group: 'K', label: '里程碑规则', type: 'struct', merge: 'S' },
  { code: 'after_sale_days', group: 'L', label: '售后期', type: 'days', merge: 'S' },
  { code: 'quality_retention_pct', group: 'L', label: '质保金留存比例', type: 'pct', merge: 'S' },
  { code: 'list_quota', group: 'L', label: '本作用域可上架数', type: 'number', merge: 'O' },
  { code: 'listing_deposit_min_cents', group: 'L', label: '上架最低保证金', type: 'cents', merge: 'S' },
];

export const MERGE_NAMES: Record<string, string> = {
  O: '越具体越优先',
  S: '越严越优先',
  G: '只能全局设（强制锁）',
  INTERSECT: '与上层取交集',
};

/** 定价阻断 / 提示码（M2 §4.4） */
export const PRICING_CODES: Record<string, string> = {
  PRICE_OUT_OF_RANGE: '价格超出允许区间',
  PRICING_MODE_NOT_ALLOWED: '该定价模式不允许',
  NET_BELOW_MIN: '到手低于最低到手',
  DISCOUNT_EXCEEDS_CAP: '促销折扣超过上限',
  PROMO_TOO_LONG: '促销时间过长或次数过多',
  PRICE_CHANGE_TOO_FREQUENT: '改价过于频繁',
  BUNDLE_DISCOUNT_EXCEEDS_CAP: '组合折扣超过上限',
  BUNDLE_BELOW_FLOOR: '组合价低于底价',
  BUNDLE_PARTY_NET_BELOW_MIN: '组合中某一方到手低于最低到手',
  MILESTONE_RULE_VIOLATION: '里程碑设置不符合规则',
  REGIONAL_PRICE_NOT_ALLOWED: '不允许地区 / 行业差价',
  LISTING_QUOTA_EXCEEDED: '上架名额已用完',
  DEPOSIT_SHORTFALL: '保证金不足',
  PRICE_NEEDS_REVIEW: '将进入人工复核',
  FAR_FROM_SUGGESTED: '偏离建议价较多',
};

/** LISTING_FORBIDDEN 的细分原因（M2 §1.1） */
export const LISTING_REASONS: Record<string, string> = {
  PARTNER_NOT_ACTIVE: '伙伴身份不是「正常」状态（宽限期只能维护已上架商品，不能新上架）',
  PARTNER_RESTRICTED: '伙伴身份有限制标记（冻结 / 欠费 / 资质过期），暂不能上架',
  CAPABILITY_MISSING: '伙伴角色没有上架该类商品的能力',
  NOT_WHITELISTED: '还没有进入上架白名单（市场目前为邀请制），可在「申请上架资格」里申请',
  CATEGORY_NOT_AUTHORIZED: '该类目不在你的主营类目白名单里',
  DEPOSIT_SHORTFALL: '保证金不足：可以存草稿，补足后再提审',
};

/** 开关名（FEATURE_DISABLED.data.feature） */
export const FEATURE_NAMES: Record<string, string> = {
  market: '应用市场',
  partner_listing: '伙伴上架',
  subscription: '订阅与试用',
  upgrade_merge: '保留修改升级',
  auto_renew: '自动续费',
  service_products: '服务商品',
  service_standalone: '服务单独售卖',
  solution_bundle: '软服一体',
  joint_bundle: '联合组合',
  addon_bundle: '搭配购',
  curated_subsidy: '平台组合补贴',
  cart: '采购清单',
  flash_sale: '限时折扣',
  paid_promotion: '付费推广位',
  self_apply: '自助申请上架',
  qa: '商品问答',
  objects_batch2: '二维码 / 示例数据随包',
  coupon: '优惠券',
  quote: '询价报价',
  regional_pricing: '地区 / 行业差价',
  marketplace: '伙伴直接收款',
  edition_gift_partner: '套餐赠送伙伴商品',
};

/** 伙伴团队角色（M2 §1.3；partner-service team 的编码） */
export const SELLER_TEAM_ROLES: Record<string, string> = {
  SUPER_ADMIN: '企业超管',
  OWNER: '负责人',
  PARTNER_ADMIN: '伙伴事务管理员',
  PRODUCT_OPS: '作品运营',
  FINANCE: '伙伴财务',
  SALES: '销售',
  ENGINEER: '工程师',
};
