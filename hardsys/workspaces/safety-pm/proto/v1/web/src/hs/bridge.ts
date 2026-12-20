/**
 * iframe ↔ 津点云前端 的 postMessage 桥（ai-locked）。
 *
 * 父页（vueweb 的 iframe 容器页）→ 子页：
 *   { type: 'hs:theme', theme: { primary, dark } }
 *   { type: 'hs:navigate', path }                  父侧要求子页跳到某路由
 * 子页 → 父页：
 *   { type: 'hs:ready', slug }                      已就绪，可以发主题
 *   { type: 'hs:title', title }                     当前页标题（父侧更新 tab 标题 / 面包屑）
 *   { type: 'hs:route', path }                      当前路由（父侧可记在 URL query 里，刷新还原）
 *   { type: 'hs:toast', level, message }            需要父侧提示（可选）
 *   { type: 'hs:session-expired' }                  401：父侧重新换一次性码再载入 iframe
 *
 * 只和 window.parent 对话，且只接受同源消息；不在 iframe 里时所有调用都是 no-op。
 */
export type HsTheme = { primary?: string; dark?: boolean };

type Inbound =
  | { type: 'hs:theme'; theme: HsTheme }
  | { type: 'hs:navigate'; path: string }
  | { type: 'hs:role'; role: string };   // 原型模式：父页（假外壳）切换查看角色

type Outbound =
  | { type: 'hs:ready'; slug: string }
  | { type: 'hs:title'; title: string }
  | { type: 'hs:route'; path: string }
  | { type: 'hs:toast'; level: 'success' | 'warning' | 'error' | 'info'; message: string }
  | { type: 'hs:session-expired' };

const inIframe = typeof window !== 'undefined' && window.parent !== window;
const listeners = new Set<(m: Inbound) => void>();

if (inIframe) {
  window.addEventListener('message', (ev: MessageEvent) => {
    if (ev.origin !== window.location.origin) return;
    const data = ev.data as Inbound | undefined;
    if (!data || typeof data !== 'object' || typeof (data as { type?: unknown }).type !== 'string') return;
    if (!(data as { type: string }).type.startsWith('hs:')) return;
    listeners.forEach((fn) => fn(data));
  });
}

export const bridge = {
  inIframe,
  send(msg: Outbound): void {
    if (!inIframe) return;
    window.parent.postMessage(msg, window.location.origin);
  },
  on(fn: (m: Inbound) => void): () => void {
    listeners.add(fn);
    return () => listeners.delete(fn);
  },
  ready(slug: string): void {
    this.send({ type: 'hs:ready', slug });
  },
  title(title: string): void {
    document.title = title;
    this.send({ type: 'hs:title', title });
  },
  route(path: string): void {
    this.send({ type: 'hs:route', path });
  },
  sessionExpired(): void {
    this.send({ type: 'hs:session-expired' });
  },
};

/** 应用主题：设置 Element Plus 的 CSS 变量（主色与派生色） */
export function applyTheme(theme: HsTheme): void {
  const root = document.documentElement;
  if (theme.primary) {
    root.style.setProperty('--el-color-primary', theme.primary);
    const rgb = hexToRgb(theme.primary);
    if (rgb) {
      for (let i = 1; i <= 9; i++) {
        root.style.setProperty(`--el-color-primary-light-${i}`, mix(rgb, [255, 255, 255], i / 10));
      }
      root.style.setProperty('--el-color-primary-dark-2', mix(rgb, [0, 0, 0], 0.2));
    }
  }
  root.classList.toggle('dark', !!theme.dark);
}

function hexToRgb(hex: string): [number, number, number] | null {
  const m = /^#?([0-9a-f]{6})$/i.exec(hex.trim());
  if (!m) return null;
  const n = parseInt(m[1], 16);
  return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
}

function mix(a: [number, number, number], b: [number, number, number], w: number): string {
  const c = a.map((v, i) => Math.round(v * (1 - w) + b[i] * w));
  return `rgb(${c[0]}, ${c[1]}, ${c[2]})`;
}
