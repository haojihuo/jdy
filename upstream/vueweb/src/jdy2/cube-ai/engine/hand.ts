/* eslint-disable no-await-in-loop -- 鼠标动作本来就要一步一步来 */
/** AI 的手：点、打字、拖。发的是界面自己会处理的事件，走的是界面自己的校验和保存 */
import { CUBE_AI_UI_ATTR, type CubeAiTargetRect } from '../contract';
import { frame, sleep } from './clock';
import { type Point, cursorAt, place, press, ripple } from './cursor';
import { setDragging } from './guard';
import { claim } from './tidy';
import { type Hand, StepError } from './types';

/**
 * show 看得清的原速；quick 加速，还看得到鼠标飞；burst 连放，鼠标直接跳过去；none 不放动画。
 * 不管哪一档，点的、输入的、保存的都是同一套。
 */
export type PaceLevel = 'show' | 'quick' | 'burst' | 'none';

export interface HandIo {
  checkpoint: () => void;
  pace: () => { level: PaceLevel; factor: number };
  onTarget: (rect: CubeAiTargetRect | null) => void;
  /** 人插手的那一刻立刻要做的收尾；返回注销函数 */
  onHalt: (fn: (e?: Event) => void) => () => void;
}

export function visible(el: Element | null | undefined): el is HTMLElement {
  if (!(el instanceof HTMLElement) || !el.isConnected) return false;
  const r = el.getBoundingClientRect();
  if (r.width <= 0 || r.height <= 0) return false;
  const s = getComputedStyle(el);
  return s.visibility !== 'hidden' && s.display !== 'none';
}

export const find = (sel: string, root: ParentNode = document): HTMLElement | null =>
  Array.from(root.querySelectorAll<HTMLElement>(sel)).find(visible) ?? null;

export const textOf = (el: Element | null | undefined): string => (el?.textContent || '').replace(/\s+/g, ' ').trim();

function pointer(type: string, p: Point, extra: PointerEventInit = {}): PointerEvent {
  return new PointerEvent(type, {
    bubbles: true, cancelable: true, composed: true, view: window, pointerId: 77, pointerType: 'mouse', isPrimary: true,
    clientX: p.x, clientY: p.y, ...extra,
  });
}

function mouse(type: string, p: Point, extra: MouseEventInit = {}): MouseEvent {
  return new MouseEvent(type, { bubbles: true, cancelable: true, composed: true, view: window, clientX: p.x, clientY: p.y, ...extra });
}

const center = (el: Element): Point => {
  const r = el.getBoundingClientRect();
  return { x: r.x + r.width / 2, y: r.y + r.height / 2 };
};

/** 这一点是不是滚到滚动区外面去了。外面正好有别的东西时，光看命中了谁会误以为是被挡住 */
function clipped(el: HTMLElement, p: Point): boolean {
  for (let n = el.parentElement; n && n !== document.body; n = n.parentElement) {
    const s = getComputedStyle(n);
    if (s.overflowY !== 'visible' || s.overflowX !== 'visible') {
      const r = n.getBoundingClientRect();
      if (r.width && r.height && (p.x < r.left || p.x > r.right || p.y < r.top || p.y > r.bottom)) return true;
    }
    if (s.position === 'fixed') return false;
  }
  return false;
}

/** 点下去真的会点到它吗。命中外层容器不算：那说明它被滚动区裁掉了，会点空 */
function coverOf(el: HTMLElement, p: Point): Element | null | 'out' {
  if (clipped(el, p)) return 'out';
  const top = document.elementFromPoint(p.x, p.y);
  if (!top) return 'out';
  if (el.contains(top)) return null;
  return top.contains(el) ? 'out' : top;
}

const ease = (t: number) => (t < 0.5 ? 4 * t * t * t : 1 - (-2 * t + 2) ** 3 / 2);

export function setValue(el: HTMLInputElement | HTMLTextAreaElement, v: string, data?: string): void {
  const proto = el instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
  Object.getOwnPropertyDescriptor(proto, 'value')!.set!.call(el, v);
  el.dispatchEvent(new InputEvent('input', { bubbles: true, data: data ?? null, inputType: data ? 'insertText' : 'deleteContent' }));
}

export function createHand(io: HandIo): Hand {
  const { checkpoint } = io;

  /** 走一段时间。中途调速、跳过都立刻生效；每一帧都看一眼有没有人插手 */
  async function pass(ms: number, onStep?: (t: number) => void, quiet = false): Promise<void> {
    let t = 0;
    let last = performance.now();
    for (;;) {
      if (!quiet) checkpoint();
      const { level, factor } = io.pace();
      const now = performance.now();
      t = level === 'burst' || level === 'none' || ms <= 0 ? ms : t + Math.min(60, now - last) * factor;
      last = now;
      const p = ms > 0 ? Math.min(1, t / ms) : 1;
      onStep?.(p);
      if (p >= 1) return;
      await frame();
    }
  }

  async function glide(to: () => Point, ms: number, onMove?: (p: Point) => void): Promise<void> {
    const from = cursorAt();
    await pass(ms, (p) => {
      const end = to();
      const dx = end.x - from.x;
      const dy = end.y - from.y;
      const d = Math.hypot(dx, dy) || 1;
      const k = ease(p);
      const a = Math.sin(Math.PI * k) * Math.min(d * 0.12, 46);
      place({ x: from.x + dx * k + (dy / d) * a, y: from.y + dy * k - (dx / d) * a });
      onMove?.(cursorAt());
    });
  }

  const brisk = () => ['burst', 'none'].includes(io.pace().level);
  const wait = (full: number, quick: number) => {
    const { level } = io.pace();
    return level === 'show' ? full : level === 'quick' ? quick : 0;
  };

  async function waitFor<T>(probe: () => T | null | undefined | false, what: string, timeout = 5000): Promise<T> {
    const end = performance.now() + timeout;
    for (;;) {
      checkpoint();
      const v = probe();
      if (v) return v;
      if (performance.now() > end) throw new StepError('TIMEOUT', `页面上没等到${what}`, true);
      await (brisk() && !document.hidden ? frame() : sleep(16));
    }
  }

  /** 位置不再变了才点：弹窗在动、列表在重排时会点偏 */
  async function settle(el: HTMLElement): Promise<void> {
    const need = brisk() ? 1 : 2;
    const end = performance.now() + 900;
    let last = '';
    let same = 0;
    while (performance.now() < end) {
      const r = el.getBoundingClientRect();
      const now = `${r.x.toFixed(1)},${r.y.toFixed(1)},${r.width.toFixed(1)}`;
      same = now === last ? same + 1 : 0;
      if (same >= need) return;
      last = now;
      await frame();
      checkpoint();
    }
  }

  function tell(el: HTMLElement): void {
    const { left, top, width, height } = el.getBoundingClientRect();
    io.onTarget({ left, top, width, height });
  }

  async function approach(el: HTMLElement): Promise<Point> {
    checkpoint();
    if (el.closest(`[${CUBE_AI_UI_ATTR}], [data-ai-human]`)) throw new StepError('FORBIDDEN', '这个按钮只能由你来点');
    if ((el as HTMLButtonElement).disabled || el.classList.contains('is-disabled')) {
      throw new StepError('BLOCKED', `「${textOf(el) || '这个控件'}」现在不能点`, true);
    }
    const view = () => {
      const r = el.getBoundingClientRect();
      if (r.top < 4 || r.bottom > innerHeight - 4 || coverOf(el, center(el)) === 'out') {
        el.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' as ScrollBehavior });
        return true;
      }
      return false;
    };
    if (view()) await frame();
    await settle(el);
    tell(el);
    const c = center(el);
    const d = Math.hypot(c.x - cursorAt().x, c.y - cursorAt().y);
    await glide(() => center(el), wait(Math.min(520, 240 + d * 0.4), 110));
    const end = performance.now() + 4000;
    for (;;) {
      checkpoint();
      if (!el.isConnected) throw new StepError('TARGET_NOT_FOUND', '要点的东西不见了', true);
      const p = center(el);
      const cover = coverOf(el, p);
      if (!cover) {
        place(p);
        return p;
      }
      if (cover === 'out') view();
      else {
        tell(el);
        const modal = cover.closest('.el-overlay');
        if (modal && !modal.contains(el) && performance.now() > end - 2500) {
          throw new StepError('BLOCKED', '有个弹窗开着，挡住了要点的地方。关掉它再继续', true);
        }
      }
      if (performance.now() > end) throw new StepError('BLOCKED', '要点的地方被挡住了', true);
      await sleep(40);
    }
  }

  async function click(el: HTMLElement): Promise<void> {
    const p = await approach(el);
    await pass(wait(90, 15));
    claim();
    const target = (document.elementFromPoint(p.x, p.y) as HTMLElement | null) ?? el;
    if (!brisk()) {
      press(true);
      ripple();
    }
    const release = io.onHalt(() => press(false));
    try {
      target.dispatchEvent(pointer('pointerover', p));
      target.dispatchEvent(mouse('mouseover', p));
      // 悬停展开的菜单、级联靠它；它不冒泡，要一层层发
      for (let n: HTMLElement | null = target; n; n = n.parentElement) n.dispatchEvent(mouse('mouseenter', p, { bubbles: false }));
      target.dispatchEvent(pointer('pointerdown', p, { button: 0, buttons: 1 }));
      const go = target.dispatchEvent(mouse('mousedown', p, { button: 0, buttons: 1, detail: 1 }));
      // 浏览器不会替假的按下移动焦点，要自己补，否则「离开输入框就保存」不会触发
      if (go) {
        const f = target.closest<HTMLElement>('input,textarea,button,select,[tabindex],[contenteditable=true]');
        if (f) f.focus({ preventScroll: true });
        else (document.activeElement as HTMLElement | null)?.blur?.();
      }
      target.dispatchEvent(pointer('pointerup', p, { button: 0 }));
      target.dispatchEvent(mouse('mouseup', p, { button: 0, detail: 1 }));
      target.dispatchEvent(mouse('click', p, { button: 0, detail: 1 }));
      await frame();
      await pass(wait(120, 20));
    } finally {
      claim();
      release();
      if (!brisk()) press(false);
    }
  }

  /** 逐字输入。人一插手就把框里恢复成原来的字，不留半截；人正好在这个框里打字时不动它 */
  async function type(el: HTMLInputElement | HTMLTextAreaElement, text: string, opt: { blur?: boolean } = {}): Promise<void> {
    await click(el);
    const before = el.value;
    let mine = before;
    const release = io.onHalt((e) => {
      // 按功能键、方向键不算在框里打字
      const k = (e as KeyboardEvent | undefined)?.key ?? '';
      const typing = e?.type === 'keydown' ? k.length === 1 || k === 'Backspace' || k === 'Delete' : ['beforeinput', 'compositionstart', 'paste'].includes(e?.type ?? '');
      const here = typing && e?.target === el;
      if (!here && el.isConnected && el.value === mine && mine !== before) setValue(el, before);
    });
    try {
      claim();
      const chars = [...text];
      const stepText = (n: number) => {
        if (el.value !== mine) throw new StepError('BLOCKED', '输入框里的字刚被改过，我先停一下', true);
        const next = chars.slice(0, n).join('');
        if (next === mine) return;
        mine = next;
        setValue(el, next, chars[n - 1]);
      };
      if (before) stepText(0);
      await pass(wait(Math.max(160, chars.length * 55), Math.min(140, chars.length * 12)), (p) => stepText(Math.max(1, Math.round(chars.length * p))));
      if (!text) stepText(0);
      await frame();
      checkpoint();
      el.dispatchEvent(new Event('change', { bubbles: true }));
      if (opt.blur !== false) el.blur();
      await frame();
    } finally {
      release();
    }
  }

  /**
   * 拖拽。按下的事件标成触摸，拖拽库就走它自带的「副本跟手」那条路：每 50 毫秒按副本位置判断落点。
   * 人中途插手：先吞掉他那一下，把字段送回原处再松手，全程在 0.2 秒内。
   */
  async function drag(from: HTMLElement, to: () => Point, ready?: () => boolean): Promise<void> {
    const start = await approach(from);
    const src = (document.elementFromPoint(start.x, start.y) as HTMLElement | null) ?? from;
    const touch = { pointerType: 'touch', button: 0, buttons: 1 };
    const move = (p: Point) => document.dispatchEvent(pointer('pointermove', p, touch));
    const tick = () => (document.hidden ? 2200 : 70);
    setDragging(true);
    claim();
    press(true);
    let dropped = false;
    try {
      src.dispatchEvent(pointer('pointerdown', start, touch));
      move({ x: start.x + 4, y: start.y + 4 });
      const d = Math.hypot(to().x - start.x, to().y - start.y);
      await glide(to, wait(Math.min(640, 320 + d * 0.35), 160), move);
      await sleep(tick());
      checkpoint();
      // 占位出来以后布局会变，松手前按现在的布局再对一次
      await glide(to, wait(90, 0), move);
      await sleep(tick());
      // 占位还没排到要放的位置：轻轻挪一下，等拖拽库重新判断（它只在指针动了才判断）
      // 到位以后再看一拍，确认没有又被换走
      for (let i = 0; ready && i < 14; i += 1) {
        if (ready()) {
          await sleep(tick());
          if (ready()) break;
        }
        const nudge = () => ({ x: to().x + (i % 2 ? 2 : -2), y: to().y });
        // 路上不报位置，免得经过别的字段时又被换走
        await glide(nudge, 60, () => undefined);
        move(cursorAt());
        await sleep(tick());
      }
      await pass(wait(80, 0));
      dropped = true;
    } finally {
      if (!dropped) {
        place(start);
        move(start);
        await sleep(tick() + 20);
      }
      document.dispatchEvent(pointer('pointerup', cursorAt(), { ...touch, buttons: 0 }));
      document.dispatchEvent(mouse('mouseup', cursorAt(), { button: 0 }));
      setDragging(false);
      // 拖拽库拖完会吞掉整个页面的下一次点击；这里自己点一下空的让它吞，免得吞了人的
      document.body.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
      press(false);
    }
    await frame();
  }

  /** 真的等这么久，不随速度变；动作库拿它轮询 */
  async function rest(ms: number): Promise<void> {
    checkpoint();
    await sleep(ms);
    checkpoint();
  }

  return { click, type, drag, checkpoint, sleep: rest, waitFor };
}
