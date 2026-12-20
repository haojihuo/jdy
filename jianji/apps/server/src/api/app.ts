import fs from 'node:fs';
import path from 'node:path';
import cookie from '@fastify/cookie';
import multipart from '@fastify/multipart';
import rateLimit from '@fastify/rate-limit';
import fastifyStatic from '@fastify/static';
import Fastify, { type FastifyInstance } from 'fastify';
import { ZodError } from 'zod';
import { LIBRARY_IDS } from '@zhenyin/engine';
import { config } from '../config';
import { q1 } from '../db';
import { libraryFile } from '../media/library';
import { verifySignature } from '../storage';
import { ApiError } from '../util';
import { editorRoutes } from './editor';
import { v1Routes } from './v1';

const CSP = [
  "default-src 'self'",
  "script-src 'self'",
  "style-src 'self' 'unsafe-inline'",
  "img-src 'self' data: blob:",
  "media-src 'self' blob:",
  "font-src 'self'",
  "connect-src 'self'",
  "frame-ancestors 'none'",
  "base-uri 'none'",
  "form-action 'self'",
  "object-src 'none'",
].join('; ');

export async function buildApp(): Promise<FastifyInstance> {
  const app = Fastify({
    logger: { level: process.env.LOG_LEVEL ?? 'info' },
    bodyLimit: 1024 * 1024,
    // 有 HTTPS 反代时（TRUST_PROXY=127.0.0.1）从 X-Forwarded-For 取客户端 IP，限流才按真实来源计
    trustProxy: config.trustProxy ? config.trustProxy.split(',').map((s) => s.trim()).filter(Boolean) : false,
    disableRequestLogging: process.env.LOG_REQUESTS !== 'true',
  });

  await app.register(cookie);
  await app.register(multipart, { limits: { fileSize: config.maxVideoBytes, files: 1, fields: 10, fieldSize: 1024 } });
  await app.register(rateLimit, {
    global: true,
    hook: 'preHandler',
    max: (req: any) => req.tenant?.rate_limit_per_min ?? (req.url.startsWith('/files/') ? 2000 : config.defaultRateLimit * 2),
    timeWindow: 60_000,
    keyGenerator: (req: any) => (req.tenant ? `t:${req.tenant.id}` : `ip:${req.ip}`),
    errorResponseBuilder: (_req, ctx) => ({ statusCode: 429, error: { code: 'rate_limited', message: `请求过于频繁，请 ${Math.ceil(ctx.ttl / 1000)} 秒后重试` } }),
  });

  // 安全响应头
  app.addHook('onSend', async (_req, reply, payload) => {
    reply.header('X-Content-Type-Options', 'nosniff');
    reply.header('Referrer-Policy', 'no-referrer');
    reply.header('X-Frame-Options', 'DENY');
    reply.header('Content-Security-Policy', CSP);
    reply.header('Cross-Origin-Opener-Policy', 'same-origin');
    reply.header('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
    reply.removeHeader('x-powered-by');
    return payload;
  });

  app.setErrorHandler((err: any, req, reply) => {
    if (err instanceof ApiError) {
      return reply.status(err.status).send({ error: { code: err.code, message: err.message, details: err.details } });
    }
    if (err instanceof ZodError) {
      return reply.status(400).send({
        error: { code: 'invalid_request', message: '请求参数不合法', details: err.issues.slice(0, 20).map((i) => ({ path: i.path.join('.'), message: i.message })) },
      });
    }
    if (err.statusCode === 429) return reply.status(429).send(err.error ? { error: err.error } : { error: { code: 'rate_limited', message: '请求过于频繁' } });
    if (err.code === 'FST_REQ_FILE_TOO_LARGE') return reply.status(413).send({ error: { code: 'too_large', message: '文件过大' } });
    if (err.statusCode === 413 || err.code === 'FST_ERR_CTP_BODY_TOO_LARGE') return reply.status(413).send({ error: { code: 'too_large', message: '请求体过大' } });
    if (err.statusCode && err.statusCode >= 400 && err.statusCode < 500) {
      return reply.status(err.statusCode).send({ error: { code: 'bad_request', message: err.message?.slice(0, 200) ?? '请求错误' } });
    }
    req.log.error(err);
    return reply.status(500).send({ error: { code: 'internal_error', message: '服务器内部错误' } });
  });

  app.get('/healthz', async () => {
    await q1('SELECT 1');
    return { ok: true };
  });
  // 同上，给 jdy2 的 health.sh / 功能配置总览探针用（它们统一探 /health）
  app.get('/health', async () => {
    await q1('SELECT 1');
    return { ok: true };
  });

  // 前端静态资源
  const hasWeb = fs.existsSync(path.join(config.webDir, 'index.html'));
  await app.register(fastifyStatic, {
    root: hasWeb ? config.webDir : config.dataDir,
    prefix: '/',
    wildcard: false,
    index: false,
    serve: hasWeb,
    setHeaders: (res, p) => {
      if (p.includes(`${path.sep}assets${path.sep}`)) res.setHeader('Cache-Control', 'public, max-age=31536000, immutable');
    },
  });
  // 字体：浏览器与渲染进程用同一份文件
  if (fs.existsSync(config.fontsDir)) {
    await app.register(fastifyStatic, {
      root: config.fontsDir,
      prefix: '/fonts/',
      decorateReply: false,
      setHeaders: (res) => res.setHeader('Cache-Control', 'public, max-age=31536000, immutable'),
    });
  }

  // 内置音效与背景音乐（程序合成，公开、可长期缓存）
  app.get('/lib/:file', async (req, reply) => {
    const m = /^([a-z0-9_]{1,32})\.wav$/.exec((req.params as any).file ?? '');
    if (!m || !LIBRARY_IDS.has(m[1])) throw new ApiError(404, 'not_found', '内置音频不存在');
    const file = await libraryFile(m[1]);
    reply.header('Cache-Control', 'public, max-age=86400');
    reply.type('audio/wav');
    return reply.sendFile(path.basename(file), path.dirname(file));
  });

  // 签名下载：成片与素材
  app.get('/files/*', async (req, reply) => {
    const key = (req.params as any)['*'] as string;
    const { exp = '', sig = '' } = req.query as Record<string, string>;
    if (!verifySignature(key, exp, sig)) throw new ApiError(403, 'invalid_signature', '链接无效或已过期');
    const file = path.join(config.dataDir, key);
    if (!fs.existsSync(file)) throw new ApiError(404, 'not_found', '文件不存在或已过期清理');
    reply.header('Cache-Control', 'private, max-age=300');
    return reply.sendFile(key, config.dataDir);
  });

  await app.register(v1Routes, { prefix: '/v1' });
  await app.register(editorRoutes);

  app.setNotFoundHandler((req, reply) => {
    const accept = String(req.headers.accept ?? '');
    if (req.method === 'GET' && hasWeb && accept.includes('text/html') && !/^\/(v1|api|files|fonts|lib)\//.test(req.url)) {
      return reply.type('text/html').header('Cache-Control', 'no-cache').sendFile('index.html');
    }
    return reply.status(404).send({ error: { code: 'not_found', message: '接口不存在' } });
  });

  return app;
}
