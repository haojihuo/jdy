import { reactive } from 'vue';

/**
 * 「扩展中心 / AI 小工具」的叫法，全站只从这里取（契约 product/76 第 1、8 节）。
 *
 * 叫什么由后台总开关 EXT_CENTER_ENABLED 决定，所以这里是响应式的，不能在模块最外层把值拷出来存成常量：
 *   模板里直接写 {{ extName.item }}；脚本里在函数或 computed 里读；模块级的表用 get label() { … }。
 * 先看左侧菜单的标题（网关跟着同一个开关走），接口的 meta.ext 回来后以接口为准。都没有 = 旧名字。
 */

/** 接口 meta.ext。旧后台没有这一段，按全部关着处理 */
export interface ExtMeta {
  enabled: boolean;
  chat: boolean;
  mobile: boolean;
  name: string;
  item: string;
}

const NAMES = {
  off: {
    center: 'AI 小工具',
    place: '小工具中心',
    full: 'AI 小工具',
    one: ' AI 小工具',
    item: '小工具',
    tool: '工具',
    admin: 'AI 小工具模板',
    run: 'AI 识别',
    talk: 'AI 生成小工具',
  },
  on: {
    center: '扩展中心',
    place: '扩展中心',
    full: '扩展',
    one: '扩展',
    item: '扩展',
    tool: '扩展',
    admin: '扩展模板',
    run: '识别并填写',
    talk: '说话生成扩展',
  },
};

/**
 * center / place 这个地方（关着时分别是「AI 小工具」「小工具中心」）；
 * full / item / tool 都指单个（关着时分别是「AI 小工具」「小工具」「工具」，保住原来的写法）；
 * one 同 full，前面紧跟中文时用：关着时自带一个空格，和原来一字不差；
 * admin 平台后台的模板页；run 表单里按钮的默认文字；talk 说话生成。
 */
export const extName = reactive({ enabled: false, chat: false, ...NAMES.off });

let fromApi = false;

function apply(enabled: boolean, chat: boolean): void {
  Object.assign(extName, enabled ? NAMES.on : NAMES.off, { enabled, chat: enabled && chat });
}

/** 接口回来以后校正。meta 为空（请求失败）不动；meta 里没有 ext = 旧后台，按关着 */
export function syncExtFromMeta(meta: { ext?: ExtMeta | null } | null | undefined): void {
  if (!meta) return;
  fromApi = true;
  apply(meta.ext?.enabled === true, meta.ext?.chat === true);
}

interface MenuNode {
  routeKey?: unknown;
  title?: unknown;
  children?: unknown;
}

function menuTitle(nodes: unknown, key: string): string | null {
  if (!Array.isArray(nodes)) return null;
  for (const node of nodes as MenuNode[]) {
    if (node?.routeKey === key) return String(node.title ?? '');
    const inner = menuTitle(node?.children, key);
    if (inner !== null) return inner;
  }
  return null;
}

/** 菜单加载好时先猜一下；接口已经说过就不再猜。菜单里没有这一项（没权限）也不动 */
export function syncExtFromMenu(menus: unknown): void {
  if (fromApi) return;
  const title = menuTitle(menus, 'ai-tools');
  if (title !== null) apply(title.trim() === NAMES.on.center, false);
  else {
    // 平台后台的人可能没有扩展中心这个菜单，看模板页的叫法
    const admin = menuTitle(menus, 'platform-manage_sys-ai-tools');
    if (admin !== null) apply(admin.trim() === NAMES.on.admin, false);
  }
}

/** 只给测试用 */
export function resetExtName(): void {
  fromApi = false;
  apply(false, false);
}
