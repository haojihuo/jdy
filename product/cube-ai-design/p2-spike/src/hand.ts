/** AI 的手：点、打字、拖。全部是合成事件，走的是界面自己的监听函数 */
import { type Point, cursorPos, frame, glide, pace, ripple, sleep } from './cursor';
import { Interrupted, checkpoint, human, setDragCancel } from './guard';

export class ActionError extends Error {}

export function visible(el: Element | null | undefined): el is HTMLElement {
  if (!(el instanceof HTMLElement) || !el.isConnected) return false;
  const r = el.getBoundingClientRect();
  const s = getComputedStyle(el);
  return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none';
}

export async function waitFor<T>(
  probe: () => T | null | undefined | false,
  what: string,
  timeout = 4000,
): Promise<T> {
  const end = performance.now() + timeout;
  for (;;) {
    const v = probe();
    if (v) return v;
    if (performance.now() > end) throw new ActionError(`等不到：${what}`);
    // eslint-disable-next-line no-await-in-loop
    await sleep(16);
  }
}

/** 等元素位置连续两帧不变（弹窗动画、列表重排结束） */
export async function settle(el: HTMLElement, max = 800): Promise<void> {
  const end = performance.now() + max;
  let last = '';
  let same = 0;
  while (performance.now() < end) {
    const r = el.getBoundingClientRect();
    const now = `${r.x.toFixed(1)},${r.y.toFixed(1)},${r.width.toFixed(1)}`;
    same = now === last ? same + 1 : 0;
    if (same >= 2) return;
    last = now;
    // eslint-disable-next-line no-await-in-loop
    await frame();
  }
}

export function center(el: Element): Point {
  const r = el.getBoundingClientRect();
  return { x: r.x + r.width / 2, y: r.y + r.height / 2 };
}

function pointer(type: string, p: Point, extra: PointerEventInit = {}): PointerEvent {
  return new PointerEvent(type, {
    bubbles: true,
    cancelable: true,
    composed: true,
    view: window,
    pointerId: 77,
    pointerType: 'mouse',
    isPrimary: true,
    clientX: p.x,
    clientY: p.y,
    ...extra,
  });
}

function mouse(type: string, p: Point, extra: MouseEventInit = {}): MouseEvent {
  return new MouseEvent(type, {
    bubbles: true,
    cancelable: true,
    composed: true,
    view: window,
    clientX: p.x,
    clientY: p.y,
    ...extra,
  });
}

/** 该点真正命中的是不是目标；被弹窗、遮罩盖住时拒绝点击（和人一样点不到） */
function hit(el: HTMLElement, p: Point): boolean {
  const top = document.elementFromPoint(p.x, p.y);
  // 不能放宽成 top.contains(el)：元素被滚动容器裁掉时命中的是外层容器，会点空
  return Boolean(top && el.contains(top));
}

export async function moveTo(el: HTMLElement): Promise<Point> {
  checkpoint();
  const r = el.getBoundingClientRect();
  if (r.top < 60 || r.bottom > innerHeight - 8 || !hit(el, center(el))) {
    el.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' as ScrollBehavior });
    await frame();
  }
  await settle(el);
  await glide(center(el), pace.moveMs);
  checkpoint();
  const p = center(el);
  if (!hit(el, p)) throw new ActionError('目标被遮住，点不到');
  return p;
}

export async function click(el: HTMLElement): Promise<void> {
  const p = await moveTo(el);
  const target = (document.elementFromPoint(p.x, p.y) as HTMLElement) || el;
  ripple();
  target.dispatchEvent(pointer('pointerover', p));
  target.dispatchEvent(mouse('mouseover', p));
  // mouseenter 不冒泡，ElPopper / Cascader 的悬停展开靠它
  for (let n: HTMLElement | null = target; n; n = n.parentElement) {
    n.dispatchEvent(mouse('mouseenter', p, { bubbles: false }));
  }
  target.dispatchEvent(pointer('pointerdown', p, { button: 0, buttons: 1 }));
  const go = target.dispatchEvent(mouse('mousedown', p, { button: 0, buttons: 1, detail: 1 }));
  // 合成 mousedown 不会自动移焦点，要自己补，失焦保存才会触发
  if (go) {
    const f = target.closest<HTMLElement>('input,textarea,button,select,[tabindex],[contenteditable=true]');
    if (f) f.focus({ preventScroll: true });
    else (document.activeElement as HTMLElement | null)?.blur?.();
  }
  target.dispatchEvent(pointer('pointerup', p, { button: 0 }));
  target.dispatchEvent(mouse('mouseup', p, { button: 0, detail: 1 }));
  target.dispatchEvent(mouse('click', p, { button: 0, detail: 1 }));
  await sleep(pace.settleMs);
}

const setters = new Map<string, (v: string) => void>();
function nativeSet(el: HTMLInputElement | HTMLTextAreaElement, v: string): void {
  const proto = el instanceof HTMLTextAreaElement ? HTMLTextAreaElement : HTMLInputElement;
  const key = proto.name;
  if (!setters.has(key)) {
    setters.set(key, Object.getOwnPropertyDescriptor(proto.prototype, 'value')!.set as never);
  }
  (setters.get(key) as (this: unknown, v: string) => void).call(el, v);
}

/** 逐字输入。每个字都触发 input，双向绑定和校验照常走；最后失焦 */
export async function type(
  el: HTMLInputElement | HTMLTextAreaElement,
  text: string,
  opt: { blur?: boolean } = {},
): Promise<void> {
  await click(el);
  if (el.value) {
    el.select();
    nativeSet(el, '');
    el.dispatchEvent(new InputEvent('input', { bubbles: true, inputType: 'deleteContent' }));
    await frame();
  }
  const parts = pace.typeMs > 0 ? [...text] : [text];
  let acc = '';
  for (const ch of parts) {
    checkpoint();
    // 人在同一个框里插了字：值对不上就停手，不覆盖人写的
    if (el.value !== acc) throw new Interrupted('输入框内容被人改动');
    acc += ch;
    nativeSet(el, acc);
    el.dispatchEvent(new InputEvent('input', { bubbles: true, data: ch, inputType: 'insertText' }));
    // eslint-disable-next-line no-await-in-loop
    await (pace.typeMs > 0 ? sleep(pace.typeMs) : frame());
  }
  el.dispatchEvent(new Event('change', { bubbles: true }));
  if (opt.blur !== false) el.blur();
  await frame();
}

export type DragMode = 'touch' | 'html5';

/**
 * 拖拽。SortableJS 不检查 isTrusted，两条路都能走：
 *  touch：合成 pointerdown 带 pointerType=touch，Sortable 自动走自带的「跟手副本」路径，
 *         每 50ms 用 elementFromPoint 判断落点 —— 有真实的跟手效果，落点由真实布局决定；
 *  html5：合成 dragstart / dragover / drop，没有跟手副本，要自己算每一步命中的元素。
 */
export async function drag(
  from: HTMLElement,
  to: () => Point,
  opt: { mode?: DragMode; hold?: () => Promise<void> } = {},
): Promise<void> {
  const mode = opt.mode ?? 'touch';
  const start = await moveTo(from);
  const src = (document.elementFromPoint(start.x, start.y) as HTMLElement) || from;
  let cancelled = false;

  if (mode === 'html5') {
    src.dispatchEvent(pointer('pointerdown', start, { button: 0, buttons: 1 }));
    const dt = new DataTransfer();
    const item = (src.closest('[draggable=true]') as HTMLElement) || src;
    const ev = (t: string, p: Point) =>
      new DragEvent(t, { bubbles: true, cancelable: true, composed: true, clientX: p.x, clientY: p.y, dataTransfer: dt });
    item.dispatchEvent(ev('dragstart', start));
    await sleep(30);
    await glide(to(), pace.dragMs, (p) => {
      document.elementFromPoint(p.x, p.y)?.dispatchEvent(ev('dragover', p));
    });
    const end = cursorPos();
    for (let i = 0; i < 3; i += 1) {
      document.elementFromPoint(end.x, end.y)?.dispatchEvent(ev('dragover', end));
      // eslint-disable-next-line no-await-in-loop
      await sleep(40);
    }
    document.elementFromPoint(end.x, end.y)?.dispatchEvent(ev('drop', end));
    item.dispatchEvent(ev('dragend', end));
    await sleep(pace.settleMs);
    return;
  }

  const touch = { pointerType: 'touch', button: 0, buttons: 1 };
  const move = (p: Point) => document.dispatchEvent(pointer('pointermove', p, touch));
  setDragCancel(() => {
    cancelled = true;
  });
  try {
    src.dispatchEvent(pointer('pointerdown', start, touch));
    move({ x: start.x + 3, y: start.y + 3 });
    await glide(to(), pace.dragMs, (p) => {
      if (!cancelled) move(p);
    });
    if (!cancelled) await opt.hold?.();
    if (!cancelled) {
      // 布局会因占位变化，落手前重算一次落点；等 Sortable 的 50ms 轮询跑两轮
      await glide(to(), Math.min(120, pace.dragMs), move);
      await sleep(130);
    }
    if (cancelled) {
      // 送回原处再松手：经过来源列表时 Sortable 会撤回占位，不会留下半个字段
      await glide(start, 120, move);
      await sleep(130);
    }
  } finally {
    setDragCancel(null);
    document.dispatchEvent(mouse('mouseup', cursorPos(), { button: 0 }));
  }
  await sleep(pace.settleMs);
  if (cancelled) throw new Interrupted(human.reason || '拖拽被打断');
}
