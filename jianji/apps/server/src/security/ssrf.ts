import dns from 'node:dns';
import fs from 'node:fs';
import type { LookupAddress } from 'node:dns';
import ipaddr from 'ipaddr.js';
import { Agent, request } from 'undici';
import { config } from '../config';
import { ApiError } from '../util';

/**
 * SSRF 防护：所有由服务端代为访问的 URL（底片、图片变量、回调、推送地址）都走这里。
 * 1. 只允许 http(s)，生产默认只允许 https
 * 2. 字面量 IP 直接检查；域名在建立连接时检查解析结果（防 DNS 重绑定：检查与连接用的是同一次解析）
 * 3. 只放行公网单播地址；回环、内网、链路本地（含云元数据 169.254.169.254）、保留段一律拒绝
 * 4. 重定向手动处理，每一跳重新校验
 */
export function isPublicAddress(ip: string): boolean {
  if (!ipaddr.isValid(ip)) return false;
  let addr = ipaddr.parse(ip);
  if (addr.kind() === 'ipv6' && (addr as ipaddr.IPv6).isIPv4MappedAddress()) addr = (addr as ipaddr.IPv6).toIPv4Address();
  return addr.range() === 'unicast';
}

export class BlockedAddressError extends Error {
  code = 'EBLOCKED';
}

function safeLookup(hostname: string, options: any, cb: (...args: any[]) => void) {
  dns.lookup(hostname, { all: true, family: options?.family ?? 0 }, (err, addrs) => {
    if (err) return cb(err);
    const list = addrs as LookupAddress[];
    const bad = list.find((a) => !isPublicAddress(a.address));
    if (list.length === 0 || bad) return cb(new BlockedAddressError(`禁止访问内网或保留地址 ${bad?.address ?? ''}`));
    if (options?.all) cb(null, list);
    else cb(null, list[0].address, list[0].family);
  });
}

export const safeAgent = new Agent({
  connect: { lookup: safeLookup, timeout: 10_000 } as any,
  headersTimeout: 30_000,
  bodyTimeout: 60_000,
});

export interface UrlCheckOptions {
  allowHttp?: boolean;
}

/** 语法 + 协议 + 字面量 IP 检查（不解析域名） */
export function checkUrlSyntax(raw: string, opts: UrlCheckOptions = {}): URL {
  let u: URL;
  try {
    u = new URL(raw);
  } catch {
    throw new ApiError(422, 'invalid_url', `URL 格式不正确：${raw.slice(0, 200)}`);
  }
  const allowHttp = opts.allowHttp ?? config.fetchAllowHttp;
  if (!(u.protocol === 'https:' || (allowHttp && u.protocol === 'http:'))) {
    throw new ApiError(422, 'url_forbidden', allowHttp ? '只允许 http/https 地址' : '只允许 https 地址');
  }
  if (u.username || u.password) throw new ApiError(422, 'url_forbidden', 'URL 中不允许包含账号密码');
  const host = u.hostname.replace(/^\[|\]$/g, '');
  if (!host) throw new ApiError(422, 'invalid_url', 'URL 缺少主机名');
  if (ipaddr.isValid(host) && !isPublicAddress(host)) {
    throw new ApiError(422, 'url_forbidden', '禁止访问内网或保留地址');
  }
  if (/^(localhost|.*\.localhost|.*\.local|.*\.internal)$/i.test(host)) {
    throw new ApiError(422, 'url_forbidden', '禁止访问内网主机名');
  }
  return u;
}

/** 完整预检：额外解析一次域名（提交请求时尽早拒绝；真正访问时连接层还会再查一次） */
export async function assertPublicUrl(raw: string, opts: UrlCheckOptions = {}): Promise<URL> {
  const u = checkUrlSyntax(raw, opts);
  const host = u.hostname.replace(/^\[|\]$/g, '');
  if (ipaddr.isValid(host)) return u;
  let addrs: LookupAddress[];
  try {
    addrs = await dns.promises.lookup(host, { all: true });
  } catch {
    throw new ApiError(422, 'url_unresolvable', `无法解析域名 ${host}`);
  }
  if (addrs.length === 0 || addrs.some((a) => !isPublicAddress(a.address))) {
    throw new ApiError(422, 'url_forbidden', '该域名解析到了内网或保留地址');
  }
  return u;
}

export class FetchError extends Error {
  constructor(public code: string, message: string, public retryable = false) {
    super(message);
  }
}

function mapNetError(e: any): FetchError {
  if (e instanceof FetchError) return e;
  if (e?.code === 'EBLOCKED' || e?.cause?.code === 'EBLOCKED') return new FetchError('url_forbidden', '目标地址解析到了内网或保留地址');
  if (e instanceof ApiError) return new FetchError(e.code, e.message);
  const code = e?.code ?? e?.cause?.code ?? '';
  if (/TIMEOUT|ETIMEDOUT/i.test(code) || e?.name === 'AbortError') return new FetchError('fetch_timeout', '下载超时', true);
  if (/ENOTFOUND|EAI_AGAIN/.test(code)) return new FetchError('url_unresolvable', '无法解析目标域名', true);
  return new FetchError('fetch_failed', `下载失败：${String(e?.message ?? e).slice(0, 200)}`, true);
}

/** 下载到文件，超过 maxBytes 立即中断 */
export async function safeDownload(
  rawUrl: string,
  dest: string,
  opts: { maxBytes: number; timeoutMs?: number; signal?: AbortSignal },
): Promise<{ bytes: number; contentType: string; finalUrl: string }> {
  let url = rawUrl;
  const deadline = AbortSignal.timeout(opts.timeoutMs ?? config.fetchTimeoutMs);
  const signal = opts.signal ? AbortSignal.any([deadline, opts.signal]) : deadline;
  try {
    for (let hop = 0; hop <= 3; hop++) {
      checkUrlSyntax(url);
      const res = await request(url, { method: 'GET', dispatcher: safeAgent, maxRedirections: 0, signal, headers: { 'user-agent': 'zhenyin-fetcher/1.0' } });
      if ([301, 302, 303, 307, 308].includes(res.statusCode)) {
        const loc = res.headers.location;
        await res.body.dump();
        if (!loc || Array.isArray(loc)) throw new FetchError('fetch_failed', '重定向缺少 Location');
        url = new URL(loc, url).toString();
        continue;
      }
      if (res.statusCode < 200 || res.statusCode >= 300) {
        await res.body.dump();
        throw new FetchError('fetch_failed', `下载失败，HTTP ${res.statusCode}`, res.statusCode >= 500 || res.statusCode === 429);
      }
      const len = Number(res.headers['content-length'] ?? 0);
      if (len > opts.maxBytes) {
        await res.body.dump().catch(() => {});
        throw new FetchError('too_large', `文件过大（${len} 字节，上限 ${opts.maxBytes}）`);
      }
      const out = fs.createWriteStream(dest);
      let bytes = 0;
      try {
        for await (const chunk of res.body) {
          bytes += chunk.length;
          if (bytes > opts.maxBytes) throw new FetchError('too_large', `文件超过上限 ${opts.maxBytes} 字节`);
          if (!out.write(chunk)) await new Promise((r) => out.once('drain', r));
        }
      } catch (e) {
        res.body.destroy();
        out.destroy();
        fs.rmSync(dest, { force: true });
        throw e;
      }
      await new Promise<void>((resolve, reject) => out.end((err?: Error | null) => (err ? reject(err) : resolve())));
      return { bytes, contentType: String(res.headers['content-type'] ?? ''), finalUrl: url };
    }
    throw new FetchError('fetch_failed', '重定向次数过多');
  } catch (e) {
    throw mapNetError(e);
  }
}

/** 发送请求（回调、推送用），不跟随重定向 */
export async function safeSend(
  rawUrl: string,
  opts: { method: 'POST' | 'PUT'; headers: Record<string, string>; body: string | Buffer | NodeJS.ReadableStream; timeoutMs: number },
): Promise<{ status: number; text: string }> {
  try {
    checkUrlSyntax(rawUrl);
    const res = await request(rawUrl, {
      method: opts.method,
      dispatcher: safeAgent,
      maxRedirections: 0,
      headers: { 'user-agent': 'zhenyin-webhook/1.0', ...opts.headers },
      body: opts.body as any,
      signal: AbortSignal.timeout(opts.timeoutMs),
    });
    let text = '';
    for await (const c of res.body) {
      if (text.length < 1000) text += c.toString();
    }
    return { status: res.statusCode, text: text.slice(0, 1000) };
  } catch (e) {
    throw mapNetError(e);
  }
}
