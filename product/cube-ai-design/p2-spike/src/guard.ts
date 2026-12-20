/** 人的真实操作（isTrusted）一来，AI 立即让路。合成事件 isTrusted=false，不会自己触发自己 */
export class Interrupted extends Error {
  constructor(public by: string) {
    super(`人工介入：${by}`);
  }
}

export const human = { paused: false, reason: '', at: 0, events: 0 };
let cancelDrag: (() => void) | null = null;

export function setDragCancel(fn: (() => void) | null): void {
  cancelDrag = fn;
}

export function checkpoint(): void {
  if (human.paused) throw new Interrupted(human.reason);
}

export function resume(): void {
  human.paused = false;
  human.reason = '';
}

function take(e: Event): void {
  if (!e.isTrusted) return;
  human.events += 1;
  // 拖拽途中人按下 / 松开鼠标：Sortable 把 mouseup 挂在 document 上，会把 AI 手里的字段就地放下。
  // 先在捕获阶段吞掉这一下，再由 AI 把字段送回原处。
  if (cancelDrag) {
    e.stopImmediatePropagation();
    e.preventDefault();
    cancelDrag();
  }
  human.paused = true;
  human.reason = e.type;
  human.at = performance.now();
}

export function installGuard(): void {
  ['pointerdown', 'mousedown', 'mouseup', 'keydown', 'wheel'].forEach((t) =>
    window.addEventListener(t, take, { capture: true, passive: false }),
  );
}
