import { parseTemplate, resolveInputs } from '@zhenyin/engine';
import type { FastifyInstance, FastifyReply, FastifyRequest } from 'fastify';
import { z } from 'zod';
import { config } from '../config';
import { q, q1 } from '../db';
import { assetView, getAsset, ingestStream, type AssetRow } from '../services/assets';
import { createRender, renderView, type RenderRow, type Tenant } from '../services/renders';
import { publish, saveDraft, type TemplateRow } from '../services/templates';
import { ApiError, randomToken, sha256 } from '../util';

/** 示例视频（底片）上传上限：MAX_SAMPLE_VIDEO_BYTES，没配就同 MAX_VIDEO_BYTES */
export function sampleLimit(): number {
  return config.maxSampleBytes > 0 ? Math.min(config.maxSampleBytes, config.maxVideoBytes) : config.maxVideoBytes;
}

interface EditorCtx {
  template: TemplateRow;
  tenant: Tenant;
  mode: 'edit' | 'view';
  expiresAt: Date;
  returnUrl: string | null;
}

declare module 'fastify' {
  interface FastifyRequest {
    editor?: EditorCtx;
  }
}

const COOKIE = 'zy_ed';

function safeOrigin(u: string): string | null {
  try {
    return new URL(u).origin;
  } catch {
    return null;
  }
}
const tplParam = z.object({ tpl: z.string().regex(/^[A-Za-z0-9_-]{1,64}$/) });

function expiredPage(reply: FastifyReply) {
  return reply
    .status(410)
    .type('text/html; charset=utf-8')
    .send('<!doctype html><meta charset="utf-8"><title>链接已失效</title><body style="font-family:sans-serif;padding:48px;color:#333"><h2>编辑链接已失效</h2><p>链接已过期、被吊销或模板已删除。请让平台方重新生成编辑链接。</p></body>');
}

async function editorAuth(req: FastifyRequest) {
  const { tpl } = tplParam.parse(req.params);
  const sid = req.cookies[COOKIE];
  if (!sid || !/^[A-Za-z0-9_-]{20,64}$/.test(sid)) throw new ApiError(401, 'editor_unauthorized', '编辑会话无效，请重新打开编辑链接');
  const row = await q1<any>(
    `SELECT l.mode, l.return_url AS link_return_url, LEAST(g.expires_at, l.expires_at) AS expires_at, t.*, tn.id AS t_id, tn.name AS t_name, tn.webhook_secret, tn.max_concurrency, tn.max_queued, tn.rate_limit_per_min
     FROM editor_logins g JOIN editor_links l ON l.id = g.link_id
     JOIN templates t ON t.id = g.template_id JOIN tenants tn ON tn.id = t.tenant_id
     WHERE g.session_hash = $1 AND g.template_id = $2 AND g.expires_at > now() AND l.expires_at > now()
       AND l.revoked_at IS NULL AND t.deleted_at IS NULL AND tn.disabled = false`,
    [sha256(sid), tpl],
  );
  if (!row) throw new ApiError(401, 'editor_unauthorized', '编辑会话已过期，请重新打开编辑链接');
  // CSRF：写操作必须带自定义头（跨站表单和简单请求无法设置）
  if (req.method !== 'GET' && req.headers['x-zhenyin-editor'] !== '1') throw new ApiError(403, 'csrf_rejected', '缺少编辑器请求头');
  if (req.method !== 'GET' && row.mode !== 'edit' && !req.url.endsWith('/preview')) throw new ApiError(403, 'read_only', '只读链接不能修改模板');
  const { mode, link_return_url, expires_at, t_id, t_name, webhook_secret, max_concurrency, max_queued, rate_limit_per_min, ...t } = row;
  req.editor = {
    template: t as TemplateRow,
    tenant: { id: t_id, name: t_name, webhook_secret, max_concurrency, max_queued, rate_limit_per_min },
    mode,
    expiresAt: expires_at,
    // 签发后白名单被收紧的，不再给前端（跳回地址每次读取都按当前白名单复核）
    returnUrl: link_return_url && config.editorReturnOrigins.some((o) => safeOrigin(link_return_url) === o) ? link_return_url : null,
  };
}

export async function editorRoutes(app: FastifyInstance) {
  // 编辑链接 → 换成 HttpOnly 会话 Cookie，并重定向到不带令牌的地址
  app.get('/e/:token', async (req, reply) => {
    const { token } = z.object({ token: z.string().max(100) }).parse(req.params);
    if (!/^[A-Za-z0-9_-]{20,64}$/.test(token)) return expiredPage(reply);
    const link = await q1<any>(
      `SELECT l.* FROM editor_links l JOIN templates t ON t.id = l.template_id
       WHERE l.link_hash = $1 AND l.expires_at > now() AND l.revoked_at IS NULL AND t.deleted_at IS NULL`,
      [sha256(token)],
    );
    if (!link) return expiredPage(reply);
    const sid = randomToken(32);
    await q('INSERT INTO editor_logins (session_hash, link_id, template_id, expires_at) VALUES ($1,$2,$3,$4)', [sha256(sid), link.id, link.template_id, link.expires_at]);
    const maxAge = Math.max(1, Math.floor((new Date(link.expires_at).getTime() - Date.now()) / 1000));
    reply.setCookie(COOKIE, sid, { path: `${config.basePath}/api/editor/${link.template_id}`, httpOnly: true, sameSite: 'strict', secure: config.cookieSecure, maxAge });
    reply.header('Cache-Control', 'no-store');
    return reply.redirect(`${config.basePath}/editor/${link.template_id}`, 302);
  });

  app.register(async (r) => {
    r.addHook('onRequest', editorAuth);

    r.get('/api/editor/:tpl', async (req) => {
      const { template: t, mode, expiresAt, returnUrl } = req.editor!;
      const sample = t.sample_asset_id ? await getAsset(t.tenant_id, t.sample_asset_id) : null;
      // 旧草稿补齐新字段默认值（音频轨、循环动画等），编辑器只处理完整结构
      const p = parseTemplate(t.draft_doc);
      return {
        template: { id: t.id, name: t.name, doc: p.ok ? p.doc : t.draft_doc, rev: t.draft_rev, latest_version: t.latest_version, updated_at: t.updated_at },
        sample_video: sample ? assetView(sample) : null,
        session: { mode, expires_at: expiresAt, return_url: returnUrl },
        // 编辑器先在浏览器里校验示例视频大小（F3）；服务端照样再校验
        limits: { max_sample_mb: Math.floor(sampleLimit() / 1048576) },
      };
    });

    r.put('/api/editor/:tpl/draft', async (req) => {
      const body = z.object({ doc: z.unknown(), rev: z.number().int().positive(), name: z.string().trim().min(1).max(80).optional() }).parse(req.body);
      return saveDraft(req.editor!.template.id, body.doc, body.rev, body.name);
    });

    r.post('/api/editor/:tpl/publish', async (req) => {
      const body = z.object({ rev: z.number().int().positive() }).parse(req.body);
      return publish(req.editor!.template.id, body.rev);
    });

    r.get('/api/editor/:tpl/versions', async (req) => {
      const rows = await q('SELECT version, var_schema AS variables, published_at FROM template_versions WHERE template_id = $1 ORDER BY version DESC LIMIT 50', [req.editor!.template.id]);
      return { data: rows };
    });

    r.get('/api/editor/:tpl/assets', async (req) => {
      const rows = await q<AssetRow>("SELECT * FROM assets WHERE tenant_id = $1 AND kind IN ('image','audio') ORDER BY created_at DESC LIMIT 200", [req.editor!.template.tenant_id]);
      return { data: rows.map((a) => assetView(a)) };
    });

    r.post('/api/editor/:tpl/assets', async (req, reply) => {
      if (!req.isMultipart()) throw new ApiError(415, 'unsupported_media', '请用 multipart/form-data 上传');
      const file = await req.file();
      if (!file) throw new ApiError(400, 'missing_file', '缺少文件');
      const purpose = String((file.fields as any)?.purpose?.value ?? 'image');
      const t = req.editor!.template;
      const row = await ingestStream(
        t.tenant_id,
        file.file,
        file.filename ?? '',
        purpose === 'sample' ? 'video' : purpose === 'audio' ? 'audio' : 'image',
        purpose === 'sample' ? sampleLimit() : 0,
      );
      if (purpose === 'sample') await q('UPDATE templates SET sample_asset_id = $1, updated_at = now() WHERE id = $2', [row.id, t.id]);
      reply.code(201);
      return assetView(row);
    });

    // 试渲染：用当前草稿 + 测试数据 + 示例视频渲染一个短片段
    r.post('/api/editor/:tpl/preview', async (req, reply) => {
      const body = z
        .object({ doc: z.unknown(), values: z.record(z.unknown()).default({}), start: z.number().min(0).max(36000).default(0), duration: z.number().min(0.5).max(5).default(3) })
        .parse(req.body);
      const { template: t, tenant } = req.editor!;
      if (!t.sample_asset_id) throw new ApiError(409, 'no_sample_video', '请先上传示例视频');
      const parsed = parseTemplate(body.doc);
      if (!parsed.ok) throw new ApiError(422, 'invalid_template', '模板结构不合法', parsed.issues);
      const vr = resolveInputs(parsed.doc, body.values);
      if (vr.errors.length) throw new ApiError(422, 'invalid_variables', vr.errors.map((e) => e.message).join('；'), vr.errors);
      const recent = await q1<{ n: number }>("SELECT count(*)::int AS n FROM renders WHERE template_id = $1 AND preview AND status IN ('queued','running')", [t.id]);
      if ((recent?.n ?? 0) >= 2) throw new ApiError(429, 'preview_busy', '已有试渲染在进行中，请稍候');
      const { row } = await createRender(
        tenant,
        { template_id: t.id, source: { asset_id: t.sample_asset_id }, output: { quality: 'medium' } },
        { preview: { doc: parsed.doc, start: body.start, duration: body.duration, values: vr.values, sampleAssetId: t.sample_asset_id } },
      );
      reply.code(202);
      return renderView(row);
    });

    r.get('/api/editor/:tpl/renders/:id', async (req) => {
      const id = z.string().regex(/^[A-Za-z0-9_-]{1,64}$/).parse((req.params as any).id);
      const row = await q1<RenderRow>('SELECT * FROM renders WHERE id = $1 AND template_id = $2 AND preview', [id, req.editor!.template.id]);
      if (!row) throw new ApiError(404, 'render_not_found', '试渲染任务不存在');
      return renderView(row);
    });
  });
}
