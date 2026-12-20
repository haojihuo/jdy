/** AI 鼠标：只负责画。pointer-events:none，不挡人点，也不影响命中判断。样子和 prototype.html 一致 */
export interface Point {
  x: number;
  y: number;
}

const COLOR = '#6d4af0';
const CSS_TEXT = `
#jdy2-ai-cursor{position:fixed;left:0;top:0;z-index:2147483000;pointer-events:none;will-change:transform;opacity:0;transition:opacity .2s}
#jdy2-ai-cursor.show{opacity:1}
#jdy2-ai-cursor.rest{opacity:.45}
#jdy2-ai-cursor svg{display:block;filter:drop-shadow(0 1px 2px rgba(0,0,0,.3))}
#jdy2-ai-cursor.down svg{transform:scale(.86);transform-origin:2px 2px}
#jdy2-ai-cursor span{position:absolute;left:17px;top:17px;font-size:12px;font-weight:700;line-height:20px;padding:0 7px;border-radius:5px;color:#fff;white-space:nowrap;background:${COLOR};max-width:min(260px,40vw);box-sizing:border-box;overflow:hidden;text-overflow:ellipsis}
#jdy2-ai-cursor.left span{left:auto;right:20px}
#jdy2-ai-cursor.up span{top:auto;bottom:18px}
.jdy2-ai-rip{position:fixed;z-index:2147482999;pointer-events:none;width:26px;height:26px;margin:-13px 0 0 -13px;border-radius:50%;border:2px solid ${COLOR};animation:jdy2-ai-rip .45s ease-out forwards}
@keyframes jdy2-ai-rip{from{transform:scale(.3);opacity:.9}to{transform:scale(1.3);opacity:0}}`;

let root: HTMLElement | null = null;
const pos: Point = { x: 0, y: 0 };

function ensure(): HTMLElement {
  if (root?.isConnected) return root;
  if (!document.getElementById('jdy2-ai-cursor-css')) {
    const style = document.createElement('style');
    style.id = 'jdy2-ai-cursor-css';
    style.textContent = CSS_TEXT;
    document.head.append(style);
  }
  root = document.createElement('div');
  root.id = 'jdy2-ai-cursor';
  root.setAttribute('aria-hidden', 'true');
  root.innerHTML = `<svg width="24" height="26" viewBox="0 0 22 24"><path d="M2 2 L2 19 L6.6 14.9 L9.6 21.6 L12.6 20.3 L9.7 13.8 L16 13.4 Z" fill="${COLOR}" stroke="#fff" stroke-width="1.6" stroke-linejoin="round"/></svg><span>AI</span>`;
  document.body.append(root);
  if (!pos.x && !pos.y) Object.assign(pos, { x: innerWidth * 0.7, y: innerHeight * 0.6 });
  place(pos);
  return root;
}

export function place(p: Point): void {
  Object.assign(pos, p);
  if (!root) return;
  root.style.transform = `translate(${p.x - 2}px,${p.y - 2}px)`;
  // 说明靠右边、下边放不下就换到另一侧
  const tip = root.querySelector('span')!;
  root.classList.toggle('left', p.x + 15 + tip.offsetWidth + 6 > innerWidth);
  root.classList.toggle('up', p.y + 15 + tip.offsetHeight + 6 > innerHeight);
}

export const cursorAt = (): Point => ({ ...pos });

export function cursorMode(mode: 'show' | 'rest' | 'hide'): void {
  if (mode === 'hide') {
    root?.remove();
    root = null;
    return;
  }
  const el = ensure();
  el.classList.toggle('show', mode === 'show');
  el.classList.toggle('rest', mode === 'rest');
  if (mode === 'rest') el.classList.remove('down');
}

export const press = (down: boolean): void => {
  ensure().classList.toggle('down', down);
};

export function ripple(): void {
  const el = document.createElement('i');
  el.className = 'jdy2-ai-rip';
  el.style.left = `${pos.x}px`;
  el.style.top = `${pos.y}px`;
  document.body.append(el);
  setTimeout(() => el.remove(), 460);
}
