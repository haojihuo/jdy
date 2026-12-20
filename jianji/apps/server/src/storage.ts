import fs from 'node:fs';
import path from 'node:path';
import { config } from './config';
import { hmac, safeEqualHex } from './util';

const KEY_RE = /^(assets|outputs)\/[A-Za-z0-9_-]+\/[A-Za-z0-9_-]+\.(mp4|webm|png|jpg|webp|mp3|wav|m4a|aac|ogg|flac)$/;

export function validKey(key: string): boolean {
  return KEY_RE.test(key) && !key.includes('..');
}

export function absPath(key: string): string {
  if (!validKey(key)) throw new Error('非法存储路径');
  const p = path.resolve(config.dataDir, key);
  if (!p.startsWith(config.dataDir + path.sep)) throw new Error('非法存储路径');
  return p;
}

export function tmpDir(name: string): string {
  const d = path.join(config.dataDir, 'tmp', name);
  fs.mkdirSync(d, { recursive: true });
  return d;
}

export function cacheDir(): string {
  const d = path.join(config.dataDir, 'cache');
  fs.mkdirSync(d, { recursive: true });
  return d;
}

export function ensureParent(file: string) {
  fs.mkdirSync(path.dirname(file), { recursive: true });
}

/** 带过期时间的签名下载链接；base 默认 PUBLIC_BASE_URL（签名只覆盖 key + exp，与前缀无关） */
export function signedUrl(key: string, ttlSeconds: number, base: string = config.publicBaseUrl): { url: string; expires_at: string } {
  const exp = Math.floor(Date.now() / 1000) + ttlSeconds;
  const sig = hmac(config.fileSecret, `${key}\n${exp}`);
  return { url: `${base}/files/${key}?exp=${exp}&sig=${sig}`, expires_at: new Date(exp * 1000).toISOString() };
}

/**
 * API 回包里签名链接用哪个前缀：配置了 API_BASE_URL 且请求不是经反代来的（没有 X-Forwarded-Host）→ API_BASE_URL；
 * 否则 PUBLIC_BASE_URL。只影响链接的写法，不影响鉴权（下载仍要签名）。
 */
export function fileBaseFor(headers: Record<string, unknown>, cfg: { apiBaseUrl: string; publicBaseUrl: string } = config): string {
  return cfg.apiBaseUrl && !headers['x-forwarded-host'] ? cfg.apiBaseUrl : cfg.publicBaseUrl;
}

/** 回调里的链接：接收方是调用方的服务端，有 API_BASE_URL 就用它 */
export function webhookFileBase(cfg: { apiBaseUrl: string; publicBaseUrl: string } = config): string {
  return cfg.apiBaseUrl || cfg.publicBaseUrl;
}

export function verifySignature(key: string, exp: string, sig: string): boolean {
  if (!validKey(key) || !/^\d{1,12}$/.test(exp) || !/^[0-9a-f]{64}$/.test(sig)) return false;
  if (Number(exp) < Date.now() / 1000) return false;
  return safeEqualHex(hmac(config.fileSecret, `${key}\n${exp}`), sig);
}

export function moveFile(src: string, dest: string) {
  ensureParent(dest);
  try {
    fs.renameSync(src, dest);
  } catch {
    fs.copyFileSync(src, dest);
    fs.rmSync(src, { force: true });
  }
}
