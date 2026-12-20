/**
 * AI 自己打开的弹窗、抽屉、下拉：停下来的时候要收掉，不然遮罩会盖住悬浮窗。
 *
 * 怎么认「是 AI 开的」：AI 每点一下、打一次字、拖一次，接下来 1.5 秒里新出现的浮层都记在 AI 名下。
 * 人自己开的（AI 停着时、或者 AI 动手以前就开着的）不在名单里，一律不碰。浮层收起就从名单里去掉。
 */
import { CUBE_AI_UI_ATTR } from '../contract';
import { visible } from './hand';

const CLAIM_MS = 1500;
const SELECTOR = '.el-overlay, .el-popper';

let claimUntil = 0;
let timer = 0;
const shown = new Set<HTMLElement>();
const mine = new Set<HTMLElement>();

/** 悬浮窗里的浮层是界面的，不算 */
const layers = () =>
  Array.from(document.querySelectorAll<HTMLElement>(SELECTOR)).filter(
    (el) => visible(el) && !el.closest(`[${CUBE_AI_UI_ATTR}]`) && !el.querySelector(`[${CUBE_AI_UI_ATTR}]`),
  );

/** AI 刚动了一下：接下来冒出来的浮层算 AI 的 */
export function claim(): void {
  claimUntil = performance.now() + CLAIM_MS;
}

/** 人动手了：从这一刻起冒出来的浮层算人的（AI 前一下刚开的已经记过了） */
export function unclaim(): void {
  scan();
  claimUntil = 0;
}

/** 看一眼现在开着哪些浮层，新开的按时间记到 AI 或人名下 */
export function scan(): void {
  const now = new Set(layers());
  for (const el of shown) {
    if (!now.has(el)) {
      shown.delete(el);
      mine.delete(el);
    }
  }
  const ai = performance.now() < claimUntil;
  for (const el of now) {
    if (shown.has(el)) continue;
    shown.add(el);
    if (ai) mine.add(el);
  }
}

export function watchLayers(on: boolean): void {
  window.clearInterval(timer);
  timer = 0;
  if (on) {
    scan();
    timer = window.setInterval(scan, 100);
  }
}

function outsidePress(): void {
  const t = document.body;
  const opt = { bubbles: true, cancelable: true, clientX: 1, clientY: 1, button: 0 };
  t.dispatchEvent(new PointerEvent('pointerdown', { ...opt, pointerType: 'mouse' }));
  t.dispatchEvent(new MouseEvent('mousedown', opt));
  t.dispatchEvent(new PointerEvent('pointerup', { ...opt, pointerType: 'mouse' }));
  t.dispatchEvent(new MouseEvent('mouseup', opt));
  t.dispatchEvent(new MouseEvent('click', opt));
}

function close(el: HTMLElement): void {
  if (el.matches('.el-overlay')) {
    // 右上角的叉和「取消」：和人点一样走弹窗自己的关闭流程，不改任何内容
    const x = el.querySelector<HTMLElement>('.el-dialog__headerbtn, .el-drawer__close-btn, .el-message-box__headerbtn');
    const cancel = Array.from(el.querySelectorAll<HTMLElement>('button')).find((b) => visible(b) && ['取消', '关闭'].includes((b.textContent ?? '').trim()));
    (x ?? cancel)?.click();
    return;
  }
  outsidePress();
}

/**
 * 收掉 AI 开着的浮层。手上那一下可能刚点完、弹窗还在往外弹，所以盯一小会儿。
 * still()：还该收吗（重新开始搭了就不收）
 */
export async function tidyLayers(still: () => boolean): Promise<void> {
  const end = performance.now() + CLAIM_MS + 600;
  while (performance.now() < end && still()) {
    scan();
    const open = [...mine].filter((el) => visible(el));
    // 先收最上面的
    open.reverse().forEach(close);
    // eslint-disable-next-line no-await-in-loop -- 等收起动画
    await new Promise((r) => setTimeout(r, 120));
  }
  scan();
}

/** 自测用：现在 AI 名下还开着几个 */
export const openMine = (): number => [...mine].filter((el) => visible(el)).length;
