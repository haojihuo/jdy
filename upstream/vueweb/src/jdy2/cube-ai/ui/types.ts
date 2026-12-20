/** 悬浮窗自己用的数据形状。接口返回的东西在 api.ts 里转成这些，界面不直接碰接口字段 */

/** 为什么现在不能让 AI 动手 */
export type BlockKind =
  /** 没有搭建权限 */
  | 'forbidden'
  /** 套餐不含，或企业关了 */
  | 'unavailable'
  /** 系统已经发布在用 */
  | 'published'
  /** AI 工作台管着这套系统 */
  | 'studio'
  /** 表单太多，这里搭不合适 */
  | 'many'
  /** 读不出来，多半是网络 */
  | 'error';

export interface Block {
  kind: BlockKind;
  message: string;
}

/** 正占着搭建的人 */
export interface Holder {
  name: string;
  /** 就是我自己，在另一个标签页或另一台电脑 */
  mine: boolean;
  /** 现在就能换到这里来（对方已经离线，或我是企业超管） */
  canTake: boolean;
}

export interface RunBrief {
  id: string;
  status: 'building' | 'paused' | 'stopped' | 'finished';
  /** 停在哪张，比如「维修工单」 */
  currentName: string;
  doneForms: number;
  totalForms: number;
  /** 上次为什么停下，只在没做成时才有 */
  why: string;
}

export interface Issue {
  id: string;
  name: string;
  reason: string;
}

export interface BuilderState {
  /** 总开关和套餐。false 时界面上什么都不出现 */
  enabled: boolean;
  block: Block | null;
  holder: Holder | null;
  sessionId: number | null;
  run: RunBrief | null;
}

export interface PlanItem {
  key: string;
  name: string;
  kind: 'form' | 'flow_form' | 'flow';
  /** 右边那句小字，比如「6 个字段」「1 个节点」「等你确认后细化」 */
  detail: string;
}

export interface BuildPlan {
  items: PlanItem[];
  forms: number;
  flows: number;
  /** 搭不了或要提前说明的事，比如「条件没覆盖全，先按不带条件的搭」 */
  notes: string[];
  seconds: number | null;
  pointsMin: number | null;
  pointsMax: number | null;
  /** null = 不限 */
  remaining: number | null;
  enough: boolean;
  /** 点数不够时还能先搭几张；0 = 一张都不够 */
  affordable: number;
  /** 超过这一版能搭的张数 */
  tooMany: boolean;
  limit: number;
}

export interface FinishItem {
  key: string;
  name: string;
  kind: 'form' | 'flow';
  columnId: number | null;
  detail: string;
  state: 'ok' | 'todo' | 'failed';
}

export interface FinishCheck {
  key: string;
  ok: boolean;
  text: string;
  /** 去哪里处理 */
  action: 'publish' | 'flow' | 'form' | 'members' | null;
  columnId: number | null;
  name: string;
}

export interface FinishReport {
  points: number | null;
  items: FinishItem[];
  checks: FinishCheck[];
  issues: Issue[];
  /** 保留了人改的哪些地方，一句一条 */
  kept: string[];
  /** 要人手工补的设置、这一版搭不了的东西 */
  notes: string[];
}

export interface NoticeAction {
  key: string;
  label: string;
  main?: boolean;
  /** 只认真人点击 */
  confirm?: boolean;
}
