/**
 * 应用市场枚举 → 中文与标签颜色（MF1 共享组件，MF2 只读复用）。
 * 枚举以 market-service 代码为准：Catalog\Support\Types、Trade\Services\{Orders,OrderLines}、License\Services\Licenses、AfterSale\Services\AfterSales。
 *
 * 总控定（2026-12-07）：
 *   - 售后单人退款、安装失败自动退款都要平台在 billing 审核一次 → 售后 REFUND_REVIEW、订单行 INSTALL_FAILED 的自动退款一律显示「待平台审核」；
 *   - 服务子项在服务商品开关未开时显示「待开通」。
 */

export type Tone = 'primary' | 'success' | 'warning' | 'danger' | 'info';

export interface Meta {
  label: string;
  tone: Tone;
  desc?: string;
}

function pick(map: Record<string, Meta>, key: string | null | undefined, fallback?: string): Meta {
  if (key && map[key]) return map[key];
  return { label: fallback ?? key ?? '—', tone: 'info' };
}

export const PRODUCT_TYPE: Record<string, Meta> = {
  APP_SYSTEM: { label: '系统', tone: 'primary' },
  TEMPLATE: { label: '模板', tone: 'success' },
  AI_TOOL: { label: 'AI 小工具', tone: 'warning' },
  BUNDLE: { label: '组合', tone: 'danger' },
  SERVICE: { label: '服务', tone: 'info' },
  ADDON: { label: '增值服务', tone: 'info' },
};

export const TEMPLATE_SUBTYPE: Record<string, string> = {
  form: '表单模板',
  section: '栏目模板',
  approval: '审批流模板',
  print: '打印模板',
  dataflow: '数据工厂模板',
  dashboard: '看板模板',
};

export const BUNDLE_KIND: Record<string, string> = {
  SAME_OWNER: '服务商组合',
  CURATED: '平台精选组合',
  JOINT: '联合组合',
  SOLUTION: '软服一体',
  ADD_ON: '搭配购',
};

export const PRICING_MODE: Record<string, string> = {
  FREE: '免费',
  ONE_TIME: '买断',
  SUBSCRIPTION: '订阅',
  PER_SEAT: '按席位订阅',
  FIXED_SERVICE: '固定价服务',
  PER_MANDAY: '按人天',
  MILESTONE: '按里程碑',
  QUOTE: '询价',
};

export const LICENSE_TYPE: Record<string, string> = {
  FREE: '免费',
  PERPETUAL: '买断',
  SUBSCRIPTION: '订阅',
  TRIAL: '试用',
  GIFT: '套餐赠送',
  BUNDLED: '组合内',
};

export const INSTALL_MODE: Record<string, Meta> = {
  COPY: { label: '副本', tone: 'info', desc: '装好后归你所有，可以自由修改；安装后不支持无理由退款' },
  MANAGED: { label: '托管', tone: 'primary', desc: '由服务商持续升级维护，结构不能自行修改' },
};

export const LICENSE_STATE: Record<string, Meta> = {
  ACTIVE: { label: '生效中', tone: 'success' },
  GRACE: { label: '宽限期', tone: 'warning', desc: '已到期，宽限期内可正常使用，请尽快续费' },
  READONLY: { label: '只读', tone: 'danger', desc: '只能查看和导出，不能新增、修改和发起审批' },
  SUSPENDED: { label: '已停用', tone: 'danger', desc: '栏目对成员隐藏，管理员仍可导出数据；续费即恢复' },
  TRIAL_FROZEN: { label: '试用冻结', tone: 'danger', desc: '试用已结束，只读 15 天；付费转正可保留数据' },
  EXPIRED: { label: '已过期', tone: 'info' },
  REFUNDED: { label: '已退款', tone: 'info' },
  REVOKED: { label: '已吊销', tone: 'info' },
};

export const LICENSE_SOURCE: Record<string, string> = {
  ORDER: '购买',
  BUNDLE: '组合',
  EDITION_GIFT: '套餐赠送',
  GIFT: '套餐赠送',
  TRIAL: '试用',
  ADMIN: '平台补发',
  FREE: '免费领取',
};

export const ORDER_STATUS: Record<string, Meta> = {
  PENDING_PAY: { label: '待支付', tone: 'warning' },
  TRANSFER_REVIEW: { label: '转账审核中', tone: 'warning' },
  PAID: { label: '已支付', tone: 'primary' },
  FULFILLING: { label: '履约中', tone: 'primary' },
  PARTIAL: { label: '部分交付', tone: 'warning' },
  DELIVERED: { label: '已交付', tone: 'success' },
  COMPLETED: { label: '已完成', tone: 'success' },
  CLOSED: { label: '已关闭', tone: 'info' },
  REFUNDED: { label: '已全额退款', tone: 'info' },
};

export const LINE_STATUS: Record<string, Meta> = {
  CREATED: { label: '待支付', tone: 'info' },
  PENDING: { label: '待履约', tone: 'info', desc: '等前置子项完成后自动开始' },
  TO_INSTALL: { label: '待安装', tone: 'warning' },
  INSTALLING: { label: '安装中', tone: 'primary' },
  INSTALL_FAILED: {
    label: '安装失败',
    tone: 'danger',
    desc: '已自动重试，服务方 48 小时内修复；仍未恢复将自动退款（退款需平台审核一次）',
  },
  BLOCKED: { label: '依赖未满足', tone: 'warning' },
  ENTITLED: { label: '已开通', tone: 'success' },
  IN_SERVICE: { label: '服务中', tone: 'primary' },
  DELIVERED: { label: '已交付', tone: 'success' },
  COMPLETED: { label: '已完成', tone: 'success' },
  OWNED: { label: '已拥有抵扣', tone: 'info' },
  REFUNDED: { label: '已退款', tone: 'info' },
  PART_REFUNDED: { label: '部分退款', tone: 'info' },
  CLOSED: { label: '已关闭', tone: 'info' },
};

export const AFTERSALE_KIND: Record<string, Meta> = {
  UNUSED_REFUND: { label: '未安装退款', tone: 'info', desc: '已付款、还没安装，支付后 7 天内可全额退' },
  INSTALL_FAILED: { label: '安装失败', tone: 'info', desc: '装不上或装完不能用，服务方先处理，处理不了退款' },
  QUALITY: { label: '质量问题', tone: 'info', desc: '与描述严重不符、无法使用，交付后 15 天内；服务方 48 小时内先修复' },
  MANAGED_NO_REASON: { label: '托管无理由退', tone: 'info', desc: '托管模式安装后 7 天内、业务数据不超过 20 条，每个商品限 1 次；退款即卸载' },
  BUNDLE_PARTIAL: { label: '组合部分退', tone: 'info', desc: '只能退未安装的子项，并失去组合优惠' },
  SUB_CANCEL: { label: '订阅退订', tone: 'info', desc: '年付中途退订：已用月份按月付标价扣除，余额退回' },
};

export const AFTERSALE_STATUS: Record<string, Meta> = {
  PARTNER_HANDLING: { label: '服务方处理中', tone: 'warning' },
  REPAIRING: { label: '修复中', tone: 'primary' },
  PARTNER_REJECTED: { label: '服务方已拒绝', tone: 'danger', desc: '7 天内可申请平台介入，逾期自动关闭' },
  PLATFORM_ARBITRATION: { label: '平台介入中', tone: 'warning' },
  REFUND_REVIEW: { label: '待平台审核', tone: 'warning', desc: '退款已提交，平台审核一次后原路退回' },
  REFUND_FAILED: { label: '退款异常', tone: 'danger', desc: '平台会重试或人工处理' },
  DONE: { label: '已退款', tone: 'success' },
  CLOSED: { label: '已关闭', tone: 'info' },
  CANCELLED: { label: '已撤销', tone: 'info' },
};

export const PR_STATUS: Record<string, Meta> = {
  PENDING: { label: '待处理', tone: 'warning' },
  APPROVED: { label: '已同意', tone: 'primary' },
  ORDERED: { label: '已下单', tone: 'success' },
  REJECTED: { label: '已驳回', tone: 'danger' },
  CANCELLED: { label: '已撤销', tone: 'info' },
  EXPIRED: { label: '已失效', tone: 'info' },
};

export const INSTALLATION_STATE: Record<string, Meta> = {
  INSTALLING: { label: '安装中', tone: 'primary' },
  ACTIVE: { label: '运行中', tone: 'success' },
  PARTIAL: { label: '部分成功', tone: 'warning' },
  FAILED: { label: '安装失败', tone: 'danger' },
  ROLLED_BACK: { label: '已回滚', tone: 'info' },
  UNINSTALLED: { label: '已卸载', tone: 'info' },
};

export const TASK_STATUS: Record<string, Meta> = {
  queued: { label: '排队中', tone: 'info' },
  pending: { label: '排队中', tone: 'info' },
  running: { label: '进行中', tone: 'primary' },
  succeeded: { label: '已完成', tone: 'success' },
  success: { label: '已完成', tone: 'success' },
  done: { label: '已完成', tone: 'success' },
  partial: { label: '部分成功', tone: 'warning' },
  failed: { label: '失败', tone: 'danger' },
  rolled_back: { label: '已回滚', tone: 'info' },
  rollback_incomplete: { label: '回滚未完成，平台处理中', tone: 'danger' },
  cancelled: { label: '已取消', tone: 'info' },
  compensated: { label: '失败（已撤回改动）', tone: 'danger' },
  compensate_incomplete: { label: '失败，撤回未完成，平台处理中', tone: 'danger' },
};

export const MILESTONE_STATUS: Record<string, Meta> = {
  PENDING: { label: '未开始', tone: 'info' },
  IN_PROGRESS: { label: '进行中', tone: 'primary' },
  SUBMITTED: { label: '待验收', tone: 'warning' },
  ACCEPTED: { label: '已验收', tone: 'success' },
  REJECTED: { label: '验收不通过', tone: 'danger' },
  REFUNDED: { label: '已退款', tone: 'info' },
  SETTLED_PART: { label: '部分结算', tone: 'info' },
};

/** MS2 WorkOrders::TRANSITIONS 的状态（旧键保留兼容） */
export const SERVICE_STATUS: Record<string, Meta> = {
  WAITING_ACTIVATION: { label: '待开通', tone: 'info' },
  PENDING_ACCEPT: { label: '待接单', tone: 'warning' },
  TO_START: { label: '待启动', tone: 'info' },
  TO_ACCEPT: { label: '待验收', tone: 'warning' },
  TERMINATING: { label: '终止协商中', tone: 'warning' },
  INTERVENING: { label: '平台介入中', tone: 'danger' },
  COMPLETED: { label: '已完成', tone: 'success' },
  TERMINATED: { label: '已终止', tone: 'info' },
  CLOSED_REFUNDED: { label: '已关闭退款', tone: 'info' },
  WAIT_ACCEPT: { label: '待接单', tone: 'warning' },
  WAIT_START: { label: '待启动', tone: 'info' },
  IN_SERVICE: { label: '服务中', tone: 'primary' },
  WAIT_ACCEPTANCE: { label: '待验收', tone: 'warning' },
  DONE: { label: '已完成', tone: 'success' },
  CLOSED: { label: '已关闭', tone: 'info' },
  REFUNDED: { label: '已退款', tone: 'info' },
};

export const QUOTE_STATUS: Record<string, Meta> = {
  OPEN: { label: '等待报价', tone: 'warning' },
  QUOTED: { label: '已报价', tone: 'primary' },
  ACCEPTED: { label: '已接受，待下单', tone: 'success' },
  ORDERED: { label: '已下单', tone: 'success' },
  CLOSED: { label: '已关闭', tone: 'info' },
  EXPIRED: { label: '已过期', tone: 'info' },
  // 单份报价（mkq_quotes.status）
  SENT: { label: '待接受', tone: 'primary' },
  DECLINED: { label: '已婉拒', tone: 'info' },
  WITHDRAWN: { label: '已撤回', tone: 'info' },
};

/** 服务子项未开通（服务商品开关关）时统一显示 */
export const SERVICE_PENDING: Meta = { label: '待开通', tone: 'info', desc: '服务商品暂未开通，开通后由服务商联系你排期' };

export const productTypeMeta = (k?: string | null) => pick(PRODUCT_TYPE, k);
export const licenseStateMeta = (k?: string | null) => pick(LICENSE_STATE, k);
export const orderStatusMeta = (k?: string | null) => pick(ORDER_STATUS, k);
export const lineStatusMeta = (k?: string | null) => pick(LINE_STATUS, k);
export const afterSaleStatusMeta = (k?: string | null) => pick(AFTERSALE_STATUS, k);
export const afterSaleKindMeta = (k?: string | null) => pick(AFTERSALE_KIND, k);
export const prStatusMeta = (k?: string | null) => pick(PR_STATUS, k);
export const installationStateMeta = (k?: string | null) => pick(INSTALLATION_STATE, k);
export const taskStatusMeta = (k?: string | null) => pick(TASK_STATUS, (k ?? '').toLowerCase(), k ?? '');
export const milestoneStatusMeta = (k?: string | null) => pick(MILESTONE_STATUS, k);
export const serviceStatusMeta = (k?: string | null) => pick(SERVICE_STATUS, k);
export const quoteStatusMeta = (k?: string | null) => pick(QUOTE_STATUS, k);
export const installModeMeta = (k?: string | null) => pick(INSTALL_MODE, k);

/** 商品类型文案（模板带子类型、组合带形态） */
export function productKindText(p: { product_type?: string | null; template_subtype?: string | null; bundle_kind?: string | null }): string {
  if (p.product_type === 'TEMPLATE' && p.template_subtype) return TEMPLATE_SUBTYPE[p.template_subtype] ?? '模板';
  if (p.product_type === 'BUNDLE' && p.bundle_kind) return BUNDLE_KIND[p.bundle_kind] ?? '组合';
  return productTypeMeta(p.product_type).label;
}

/** 终态任务 */
export function isTaskFinal(status: string | null | undefined): boolean {
  // MI 任务终态还有 COMPENSATED / COMPENSATE_INCOMPLETE（失败后补偿完成 / 补偿不完整）
  return ['succeeded', 'success', 'done', 'partial', 'failed', 'rolled_back', 'rollback_incomplete', 'cancelled', 'compensated', 'compensate_incomplete'].includes(
    String(status ?? '').toLowerCase(),
  );
}

export function isTaskOk(status: string | null | undefined): boolean {
  return ['succeeded', 'success', 'done'].includes(String(status ?? '').toLowerCase());
}

/** 运行时受限状态（横幅 / 我的应用醒目提示） */
export const LIMITED_STATES = ['GRACE', 'READONLY', 'SUSPENDED', 'TRIAL_FROZEN'];

/** 字段类型 → 中文（inventory 里的 22 种字段类型，认不出原样显示） */
export const FIELD_TYPE: Record<string, string> = {
  input_text: '单行文本',
  textarea: '多行文本',
  input_number: '数字',
  amount: '金额',
  select: '下拉单选',
  select_multiple: '下拉多选',
  radio: '单选',
  checkbox: '多选',
  date: '日期',
  datetime: '日期时间',
  date_range: '日期区间',
  member: '成员',
  department: '部门',
  image: '图片',
  file: '附件',
  address: '地址',
  location: '定位',
  phone: '电话',
  email: '邮箱',
  serial_number: '流水号',
  sub_table: '子表',
  sub_form: '子表单',
  select_data: '关联数据',
  formula: '计算公式',
  signature: '手写签名',
  rich_text: '富文本',
  divider: '分割线',
  description: '说明文字',
};

export function fieldTypeText(t: string | null | undefined): string {
  return (t && FIELD_TYPE[t]) || t || '—';
}

export const FLOW_NODE_TYPE: Record<string, string> = {
  start: '发起',
  approver: '审批',
  approve: '审批',
  cc: '抄送',
  handler: '办理',
  condition: '条件分支',
  branch: '条件分支',
  parallel: '并行',
  end: '结束',
  notify: '通知',
};

/**
 * 处理记录、退款原因里夹着的售后类型代码换成中文（RT3：「提交售后：UNUSED_REFUND」）。
 * 新记录服务端已经写中文，这里管已经存下来的老记录。
 */
export function aftersaleText(text?: string | null): string {
  return String(text ?? '').replace(/\b[A-Z][A-Z_]+[A-Z]\b/g, (code) => AFTERSALE_KIND[code]?.label ?? code);
}
