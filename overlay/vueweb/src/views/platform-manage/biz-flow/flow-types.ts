/**
 * 平台管理 → 业务流程（product/biz-flow/00-规范.md）：一张图 = 几条角色泳道 + 按先后排列的步骤 + 连线。
 * 流程内容是写在 flows/*.ts 里的静态数据，画法统一在 modules/flow-canvas.vue；flow-data.test.ts 守护内容格式。
 */

/** 三方 + 系统自动完成。颜色和图例都按它走 */
export type FlowSide = 'enterprise' | 'partner' | 'platform' | 'system';

export const SIDE_NAMES: Record<FlowSide, string> = {
  enterprise: '企业（客户）',
  partner: '机构（合作伙伴）',
  platform: '平台（我们）',
  system: '系统自动',
};

/** 左侧栏目的分组，顺序即展示顺序 */
export type FlowGroup = 'overview' | 'enterprise' | 'partner' | 'platform';

export const GROUP_NAMES: Record<FlowGroup, string> = {
  overview: '先看全景',
  enterprise: '企业怎么用',
  partner: '机构怎么合作',
  platform: '平台怎么管',
};

/** 一条泳道 = 一个业务角色 */
export interface FlowLane {
  id: string;
  side: FlowSide;
  /** 角色名，如「企业管理员」，≤ 10 字 */
  name: string;
  /** 一句话说明这个人是谁，如「客户公司里负责管系统的人」，≤ 24 字 */
  who: string;
}

export type StepKind = 'start' | 'action' | 'decision' | 'auto' | 'end';

export interface FlowStep {
  id: string;
  lane: string;
  /** 第几列（从 0 开始，越往右越晚）。同一泳道同一列只能放一步 */
  col: number;
  kind: StepKind;
  /** 动词开头的大白话，≤ 12 字；判断用问句 */
  title: string;
  /** 这一步具体做什么，≤ 70 字 */
  desc: string;
  /** 在哪里操作：真实菜单路径，如「费用中心 → 套餐」；不在系统里操作就写「线下」；系统自动的可不填 */
  where?: string;
  /** 平台角色的步骤可直达的页面路径（必须是真实平台页面） */
  path?: string;
  /** 做完的结果 / 对方会看到什么，≤ 50 字 */
  result?: string;
  /** 容易出错或要特别注意的，≤ 60 字 */
  warn?: string;
  /** 依据：教程资料库条目 id（billing.trial）或代码文件路径，至少 1 条；只给维护的人看，页面不显示 */
  sources: string[];
}

export interface FlowEdge {
  from: string;
  to: string;
  /** 判断的分支写「是 / 否 / 通过 / 驳回」等，≤ 8 字 */
  label?: string;
  /** back = 退回到前面的步骤，画成虚线 */
  kind?: 'back';
}

export interface BizFlow {
  id: string;
  group: FlowGroup;
  /** ≤ 14 字，如「企业购买套餐」 */
  title: string;
  /** 一句话讲清这条流程，≤ 60 字 */
  summary: string;
  /** 什么时候会用到这张图，≤ 40 字，如「客户问怎么付款、为什么没到账」 */
  when: string;
  /** 平台要做的事，0–4 条、每条 ≤ 40 字；平台什么都不用做时留空数组 */
  platformDuties: string[];
  /** 2–5 条，企业 → 机构 → 平台 → 系统 的顺序 */
  lanes: FlowLane[];
  /** 5–14 步，最多 9 列 */
  steps: FlowStep[];
  edges: FlowEdge[];
  /** 客户常问 / 常见卡点，≤ 4 条 */
  faqs?: { q: string; a: string }[];
  /** 接着看哪几张图（流程 id） */
  related?: string[];
}
