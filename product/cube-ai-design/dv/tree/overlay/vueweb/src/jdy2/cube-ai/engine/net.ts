/**
 * AI 动手期间，页面自己发出的请求都盖上「AI」的章，写服务端的再带一次性凭证；人一接手就不盖。
 * 在浏览器最底层加，不管页面用哪个请求工具都盖得到。网关认这两个头（product/37 第 6.8 节）。
 */
import type { WriteResult } from './types';

const OWN_API = '/cube-build/';

let marking = false;
let pending: { ticket: string; match: (method: string, path: string) => boolean; done?: (r: WriteResult) => void } | null = null;
let installed = false;

const pathOf = (url: string) => {
  try {
    const u = new URL(url, location.href);
    return { path: u.pathname, api: u.pathname.startsWith('/api/') };
  } catch {
    return { path: url, api: false };
  }
};

export function installNet(): void {
  if (installed) return;
  installed = true;
  const proto = XMLHttpRequest.prototype;
  const { open, send } = proto;
  const info = new WeakMap<XMLHttpRequest, { method: string; url: string }>();

  proto.open = function patchedOpen(this: XMLHttpRequest, method: string, url: string | URL, ...rest: any[]) {
    info.set(this, { method: method.toUpperCase(), url: String(url) });
    return (open as any).call(this, method, url, ...rest);
  } as typeof proto.open;

  proto.send = function patchedSend(this: XMLHttpRequest, body?: Document | XMLHttpRequestBodyInit | null) {
    const req = info.get(this);
    if (marking && req) {
      const { path, api } = pathOf(req.url);
      if (api && !path.includes(OWN_API)) {
        this.setRequestHeader('X-Jdy2-Cube-Actor', 'ai');
        // 凭证只给对得上的那一个写请求，用过就没了
        if (pending && req.method !== 'GET' && pending.match(req.method, path)) {
          this.setRequestHeader('X-Jdy2-Cube-Ticket', pending.ticket);
          const { done } = pending;
          pending = null;
          if (done) {
            this.addEventListener('loadend', () => {
              let parsed: any = null;
              try {
                parsed = typeof this.response === 'string' ? JSON.parse(this.response) : this.response;
              } catch {
                // 不是 JSON 就当没有内容
              }
              done({ status: this.status, body: parsed });
            });
          }
        }
      }
    }
    return send.call(this, body as any);
  };
}

export function markRequests(on: boolean): void {
  marking = on;
}

export function armTicket(ticket: string, match: (method: string, path: string) => boolean, done?: (r: WriteResult) => void): void {
  pending = { ticket, match, done };
}

export function disarmTicket(): void {
  pending = null;
}
