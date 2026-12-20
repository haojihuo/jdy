/* eslint-disable no-await-in-loop -- 鼠标动作本来就要一步一步来 */
/** 找控件、让开遮挡、选下拉。定位只认补丁 99x 加的 data-ai 标记 */
import type { ApprovalContext } from './host';
import { ApprovalActionError } from './types';

export const mark = (name: string): string => `[data-ai="${CSS.escape(name)}"]`;
export const attr = (name: string, value: string | number): string => `[data-ai-${name}="${CSS.escape(String(value))}"]`;

export function visible(el: Element | null | undefined): el is HTMLElement {
  if (!(el instanceof HTMLElement) || !el.isConnected) return false;
  const r = el.getBoundingClientRect();
  const s = getComputedStyle(el);
  return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none';
}

export function find(selector: string, root: ParentNode = document): HTMLElement | null {
  return Array.from(root.querySelectorAll<HTMLElement>(selector)).find(visible) ?? null;
}

/** 弹窗正在收起：还看得见，但已经不能用了 */
const leaving = (el: Element): boolean => el.closest('[class*="-leave-active"]') !== null;

/** 同一个弹窗有时会叠着开两份（几个页面都留着它，共用一份数据），人看到、能点的是最上面那份 */
export function topmost(selector: string): HTMLElement | null {
  const all = Array.from(document.querySelectorAll<HTMLElement>(selector)).filter((el) => visible(el) && !leaving(el));
  return all.find((el) => coverOf(el) === null) ?? all.at(-1) ?? null;
}

export async function waitFor<T>(
  ctx: ApprovalContext,
  probe: () => T | null | undefined | false,
  what: string,
  timeout = 5000,
): Promise<T> {
  const end = performance.now() + timeout;
  for (;;) {
    ctx.hand.checkpoint();
    const v = probe();
    if (v) return v;
    if (performance.now() > end) throw new ApprovalActionError('target_missing', `页面上没等到${what}`, true);
    await ctx.hand.sleep(30);
  }
}

function coverOf(el: HTMLElement): Element | null {
  const r = el.getBoundingClientRect();
  const top = document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2);
  return !top || el.contains(top) || top.contains(el) ? null : top;
}

function inView(el: HTMLElement): boolean {
  const r = el.getBoundingClientRect();
  const x = r.x + r.width / 2;
  const y = r.y + r.height / 2;
  if (x < 0 || y < 0 || x > innerWidth || y > innerHeight) return false;
  // 命中的不是它自己，多半是被滚动容器裁掉了一截，点下去会点空
  return el.contains(document.elementFromPoint(x, y));
}

/**
 * 点之前先确认鼠标下面就是它。
 * 展开着的下拉、气泡：像人一样点一下空白处收起；提示条：等它消失；AI 悬浮窗：等它让开；
 * 目标自己所在的弹窗还在展开：等它停稳；别的弹窗（多半是人打开的）：不替人关，停下说明。
 */
async function clearCover(ctx: ApprovalContext, el: HTMLElement, what: string): Promise<void> {
  if (!inView(el)) {
    el.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' as ScrollBehavior });
    await ctx.hand.sleep(30);
  }
  const end = performance.now() + 5000;
  let tries = 0;
  for (;;) {
    ctx.hand.checkpoint();
    const cover = coverOf(el);
    if (!cover) return;
    if (cover.closest('.el-popper') && tries < 3) {
      tries += 1;
      const blank = find(mark('approval.blank'));
      if (blank && !coverOf(blank)) await ctx.hand.click(blank);
    } else if (cover.closest('.el-overlay') && !leaving(cover) && cover.closest('.el-overlay') !== el.closest('.el-overlay')) {
      throw new ApprovalActionError('covered', `有个弹窗开着，挡住了${what}。关掉它再继续`, true);
    }
    if (performance.now() > end) throw new ApprovalActionError('covered', `${what}被挡住了，点不到`, true);
    await ctx.hand.sleep(60);
  }
}

/** 所有点击的唯一出口：留给人点的（启用、删除版本）和 AI 自己的悬浮窗，一律拒绝 */
export async function tap(ctx: ApprovalContext, el: HTMLElement, what: string): Promise<void> {
  if (el.closest('[data-ai-human], [data-cube-ai-ui]')) {
    throw new ApprovalActionError('human_only', `${what}只能由你来点`);
  }
  if ((el as HTMLButtonElement).disabled) {
    throw new ApprovalActionError('target_disabled', `${what}现在不能点`, true);
  }
  await clearCover(ctx, el, what);
  await ctx.hand.click(el);
}

export async function fill(ctx: ApprovalContext, el: HTMLElement | null, text: string, what: string): Promise<void> {
  const input = (el?.matches('input,textarea') ? el : el?.querySelector('input,textarea')) as HTMLInputElement | null;
  if (!input) throw new ApprovalActionError('target_missing', `页面上没找到${what}`, true);
  await clearCover(ctx, input, what);
  await ctx.hand.type(input, text);
}

/**
 * 下拉单选。几个下拉会同时留在页面上，只认「这个框自己的那一个」（aria-controls），不按文字满页面找。
 * 选项可能还在加载，等它出现。
 */
export async function choose(
  ctx: ApprovalContext,
  box: HTMLElement | null,
  match: (option: HTMLElement) => boolean,
  what: string,
): Promise<void> {
  const trigger = box?.matches('.el-select__wrapper') ? box : box?.querySelector<HTMLElement>('.el-select__wrapper');
  const combo = trigger?.querySelector<HTMLElement>('[role="combobox"]');
  if (!trigger || !combo) throw new ApprovalActionError('target_missing', `页面上没找到${what}`, true);
  const list = () => document.getElementById(combo.getAttribute('aria-controls') ?? '');
  const open = () => combo.getAttribute('aria-expanded') === 'true' && visible(list());
  if (!open()) await tap(ctx, trigger, what);
  await waitFor(ctx, open, `${what}的选项`);
  const option = await waitFor(
    ctx,
    () => Array.from(list()?.querySelectorAll<HTMLElement>('[role="option"]') ?? []).find((o) => visible(o) && match(o)),
    `${what}里要选的那一项`,
  );
  if (option.getAttribute('aria-disabled') === 'true') {
    throw new ApprovalActionError('option_disabled', `${what}里的「${option.textContent?.trim()}」不能选`);
  }
  await tap(ctx, option, `「${option.textContent?.trim()}」`);
  await waitFor(ctx, () => !open(), `${what}收起`);
}
