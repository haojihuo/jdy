/// <reference types="vite/client" />
/**
 * 挂载前缀：构建时 ZY_WEB_BASE=/zhenyin/ → '/zhenyin'；默认挂在根路径 → ''。
 * 反代把前缀剥掉再转给服务端，所以服务端路由不变；浏览器发出的请求和页面里的绝对路径都要带上它。
 */
export const BASE = import.meta.env.BASE_URL.replace(/\/+$/, '');

/** 站内绝对路径加前缀（'/v1/x' → '/zhenyin/v1/x'）；完整 URL 原样返回 */
export function withBase(p: string): string {
  return p.startsWith('/') && !p.startsWith('//') ? `${BASE}${p}` : p;
}

/** 字体：浏览器与渲染进程用同一份文件（原先写在 styles.css 里的绝对路径，带前缀时要在运行时拼） */
const FACES: [string, string, number][] = [
  ['Noto Sans SC', 'NotoSansSC-Regular.otf', 400],
  ['Noto Sans SC', 'NotoSansSC-Medium.otf', 500],
  ['Noto Sans SC', 'NotoSansSC-Bold.otf', 700],
  ['Noto Serif SC', 'NotoSerifSC-Regular.otf', 400],
  ['Noto Serif SC', 'NotoSerifSC-Bold.otf', 700],
];

export function installFontFaces(doc: Document = document): void {
  const css = FACES.map(
    ([family, file, weight]) =>
      `@font-face { font-family: '${family}'; src: url('${withBase(`/fonts/${file}`)}') format('opentype'); font-weight: ${weight}; font-display: block; }`,
  ).join('\n');
  const el = doc.createElement('style');
  el.setAttribute('data-zy-fonts', '');
  el.textContent = css;
  doc.head.appendChild(el);
}
