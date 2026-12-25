import { ref } from 'vue';
import QRCode from 'qrcode';
import { ElMessage } from 'element-plus';

/** 手机端入口：本企业 H5 地址、二维码、可打印的二维码图片（顶栏弹层和「手机端入口」页共用） */

/** 微信公众平台：网页授权域名、自定义菜单 */
export const WECHAT_PLATFORM_URL = 'https://mp.weixin.qq.com';
/** 微信开发者平台：AppID、AppSecret、IP 白名单（微信 2025 年起从公众平台搬过来的） */
export const WECHAT_DEVELOPER_URL = 'https://developers.weixin.qq.com/';

/** 顶栏点「绑定公众号」时加一，已经打开的微信服务页据此切回「手机端入口」并打开向导 */
export const bindGuideRequest = ref(0);

/** {站点}/m/?cid={企业号}。H5 部署在别处时由 VITE_REGISTER_H5_ORIGIN 指定（和 70-frontend 的注册二维码同一口径） */
export function h5EntryUrl(companyId: number | null | undefined): string {
  const id = Number(companyId);
  if (!Number.isInteger(id) || id < 1) return '';
  const origin =
    String(import.meta.env.VITE_REGISTER_H5_ORIGIN ?? '')
      .trim()
      .replace(/\/$/, '') || window.location.origin;
  return `${origin}/m/?cid=${id}`;
}

export function renderQr(text: string, width = 480): Promise<string> {
  return QRCode.toDataURL(text, { width, margin: 2, errorCorrectionLevel: 'M' });
}

/** 没有 https 的站点用不了 navigator.clipboard，退回选中文字再复制 */
function legacyCopy(text: string): boolean {
  const area = document.createElement('textarea');
  area.value = text;
  area.setAttribute('readonly', '');
  area.style.position = 'fixed';
  area.style.opacity = '0';
  // 弹窗会把焦点抢回自己里面，所以放进当前焦点所在的弹窗
  const host = document.activeElement?.closest('[role="dialog"]') ?? document.body;
  host.appendChild(area);
  area.select();
  let ok = false;
  try {
    ok = document.execCommand('copy');
  } catch {
    ok = false;
  }
  area.remove();
  return ok;
}

export async function copyWithTip(text: string, done = '已复制'): Promise<boolean> {
  if (!text) return false;
  let ok = false;
  try {
    await navigator.clipboard.writeText(text);
    ok = true;
  } catch {
    ok = legacyCopy(text);
  }
  if (ok) ElMessage.success(done);
  else ElMessage.warning('浏览器不让自动复制，请用鼠标选中文字，再按 Ctrl+C');
  return ok;
}

const POSTER_FONT = '"PingFang SC", "Microsoft YaHei", "Noto Sans CJK SC", sans-serif';

/** 企业名最多两行；字号缩到最小还放不下才省略 */
function wrapName(ctx: CanvasRenderingContext2D, name: string, maxWidth: number): string[] {
  const lines: string[] = [''];
  for (const char of name) {
    const last = lines.length - 1;
    if (ctx.measureText(lines[last] + char).width <= maxWidth) {
      lines[last] += char;
    } else if (lines.length < 2) {
      lines.push(char);
    } else {
      lines[last] = `${lines[last].slice(0, -1)}…`;
      break;
    }
  }
  return lines;
}

/** 1200×1500 的 PNG：企业名 + 二维码 + 「微信或浏览器扫码打开」 */
export async function buildQrPoster(url: string, companyName: string): Promise<HTMLCanvasElement> {
  const canvas = document.createElement('canvas');
  canvas.width = 1200;
  canvas.height = 1500;
  const ctx = canvas.getContext('2d');
  if (!ctx) throw new Error('浏览器不支持生成图片');
  ctx.fillStyle = '#ffffff';
  ctx.fillRect(0, 0, canvas.width, canvas.height);
  ctx.textAlign = 'center';
  ctx.textBaseline = 'middle';

  ctx.fillStyle = '#1f2937';
  const name = companyName.trim() || '手机端入口';
  let lines: string[] = [];
  for (const size of [68, 60, 52, 46]) {
    ctx.font = `600 ${size}px ${POSTER_FONT}`;
    lines = wrapName(ctx, name, 1040);
    if (lines.join('') === name) break;
  }
  const firstLineY = lines.length > 1 ? 120 : 165;
  lines.forEach((line, index) => ctx.fillText(line, 600, firstLineY + index * 90));

  const qr = document.createElement('canvas');
  await QRCode.toCanvas(qr, url, { width: 960, margin: 2, errorCorrectionLevel: 'M' });
  ctx.imageSmoothingEnabled = false;
  ctx.drawImage(qr, 120, 290, 960, 960);

  ctx.fillStyle = '#374151';
  ctx.font = `500 56px ${POSTER_FONT}`;
  ctx.fillText('微信或浏览器扫码打开', 600, 1360);
  return canvas;
}

function safeFileName(name: string): string {
  return name.replace(/[\\/:*?"<>|\s]+/g, '').slice(0, 40) || '企业';
}

export async function downloadQrPoster(url: string, companyName: string): Promise<void> {
  const canvas = await buildQrPoster(url, companyName);
  const link = document.createElement('a');
  link.href = canvas.toDataURL('image/png');
  link.download = `${safeFileName(companyName)}-手机端二维码.png`;
  document.body.appendChild(link);
  link.click();
  link.remove();
}

/** 用看不见的 iframe 打印，不弹新窗口（会被浏览器拦） */
export async function printQrPoster(url: string, companyName: string): Promise<void> {
  const canvas = await buildQrPoster(url, companyName);
  const frame = document.createElement('iframe');
  frame.style.cssText = 'position:fixed;width:0;height:0;border:0;right:0;bottom:0';
  document.body.appendChild(frame);
  const doc = frame.contentDocument;
  const win = frame.contentWindow;
  if (!doc || !win) {
    frame.remove();
    throw new Error('浏览器不支持直接打印');
  }
  const style = doc.createElement('style');
  style.textContent =
    '@page{margin:12mm}body{margin:0;text-align:center}img{max-width:100%;max-height:250mm}';
  doc.head.appendChild(style);
  const img = doc.createElement('img');
  img.src = canvas.toDataURL('image/png');
  await img.decode();
  doc.body.appendChild(img);
  win.addEventListener('afterprint', () => frame.remove(), { once: true });
  win.focus();
  win.print();
}
