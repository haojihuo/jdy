/** AI 鼠标：只负责画和移动，pointer-events:none，不挡真实点击，也不影响 elementFromPoint 命中 */
export interface Point {
  x: number;
  y: number;
}

let root: HTMLDivElement | null = null;
const pos: Point = { x: 640, y: 400 };

export const pace = { moveMs: 420, typeMs: 45, settleMs: 80, dragMs: 620 };
export function setPace(mode: 'demo' | 'fast'): void {
  Object.assign(
    pace,
    mode === 'demo'
      ? { moveMs: 420, typeMs: 45, settleMs: 80, dragMs: 620 }
      : { moveMs: 60, typeMs: 0, settleMs: 16, dragMs: 180 },
  );
}

export function ensureCursor(): HTMLDivElement {
  if (root?.isConnected) return root;
  root = document.createElement('div');
  root.id = 'p2-ai-cursor';
  root.setAttribute('aria-hidden', 'true');
  root.style.cssText =
    'position:fixed;left:0;top:0;z-index:2147483647;pointer-events:none;will-change:transform;';
  root.innerHTML =
    '<svg width="22" height="26" viewBox="0 0 22 26"><path d="M2 2 L2 20 L7 15.5 L10.5 23 L14 21.4 L10.6 14.2 L17.5 14 Z" fill="#5b5bf6" stroke="#fff" stroke-width="1.6"/></svg>' +
    '<span style="position:absolute;left:18px;top:18px;background:#5b5bf6;color:#fff;font:600 12px/18px sans-serif;padding:1px 7px;border-radius:9px;white-space:nowrap;box-shadow:0 2px 8px rgb(0 0 0/.25)">AI</span>';
  document.body.appendChild(root);
  place(pos);
  return root;
}

function place(p: Point): void {
  pos.x = p.x;
  pos.y = p.y;
  if (root) root.style.transform = `translate(${p.x}px, ${p.y}px)`;
}

export function cursorPos(): Point {
  return { ...pos };
}

export function setNote(text: string): void {
  const tag = ensureCursor().querySelector('span');
  if (tag) tag.textContent = text ? `AI · ${text}` : 'AI';
}

export function sleep(ms: number): Promise<void> {
  return new Promise((r) => setTimeout(r, ms));
}

/** 页签在后台时 rAF 不走，退回 setTimeout，流程不会停死 */
export function frame(): Promise<void> {
  return new Promise((r) => {
    if (document.hidden) setTimeout(r, 16);
    else requestAnimationFrame(() => r());
  });
}

export async function glide(to: Point, ms: number, onMove?: (p: Point) => void): Promise<void> {
  ensureCursor();
  const from = { ...pos };
  const start = performance.now();
  for (;;) {
    const t = ms <= 0 ? 1 : Math.min(1, (performance.now() - start) / ms);
    const e = t < 0.5 ? 2 * t * t : 1 - (-2 * t + 2) ** 2 / 2;
    place({ x: from.x + (to.x - from.x) * e, y: from.y + (to.y - from.y) * e });
    onMove?.({ ...pos });
    if (t >= 1) return;
    // eslint-disable-next-line no-await-in-loop
    await frame();
  }
}

export function ripple(): void {
  const el = document.createElement('div');
  el.style.cssText = `position:fixed;left:${pos.x - 4}px;top:${pos.y - 4}px;width:8px;height:8px;border-radius:50%;border:2px solid #5b5bf6;z-index:2147483646;pointer-events:none;`;
  document.body.appendChild(el);
  const a = el.animate(
    [
      { transform: 'scale(1)', opacity: 1 },
      { transform: 'scale(4)', opacity: 0 },
    ],
    { duration: 320 },
  );
  a.onfinish = () => el.remove();
  a.oncancel = () => el.remove();
}
