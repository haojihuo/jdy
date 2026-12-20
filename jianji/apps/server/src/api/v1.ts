import { ASPECTS, ASPECT_POLICIES, emptyTemplate } from '@zhenyin/engine';
import type { FastifyInstance, FastifyRequest } from 'fastify';
import { z } from 'zod';
import { q, q1 } from '../db';
import { assetView, getAsset, ingestStream } from '../services/assets';
import { RenderBody, createRender, enqueueWebhook, renderView, type RenderRow, type Tenant } from '../services/renders';
import { TEMPLATE_LIST_SQL, createEditorLink, getTemplate, templateView, type TemplateRow, type TemplateRowWithVersion } from '../services/templates';
import { config } from '../config';
import { checkReturnUrl } from '../services/return-url';
import { fileBaseFor } from '../storage';
import { ApiError, newId, sha256 } from '../util';

declare module 'fastify' {
  interface FastifyRequest {
    tenant?: Tenant;
  }
}

const keyCache = new Map<string, { tenant: Tenant | null; at: number }>();

async function authenticate(req: FastifyRequest) {
  const h = req.headers.authorization ?? '';
  const m = /^Bearer\s+(zy_[A-Za-z0-9_-]{20,100})$/.exec(h);
  if (!m) throw new ApiError(401, 'unauthorized', '缺少或错误的 API Key（Authorization: Bearer zy_...）');
  const hash = sha256(m[1]);
  const hit = keyCache.get(hash);
  let tenant: Tenant | null;
  if (hit && Date.now() - hit.at < 30_000) tenant = hit.tenant;
  else {
    tenant = await q1<Tenant>(
      `SELECT t.id, t.name, t.webhook_secret, t.max_concurrency, t.max_queued, t.rate_limit_per_min
       FROM api_keys k JOIN tenants t ON t.id = k.tenant_id
       WHERE k.key_hash = $1 AND k.revoked_at IS NULL AND t.disabled = false`,
      [hash],
    );
    keyCache.set(hash, { tenant, at: Date.now() });
    if (keyCache.size > 5000) keyCache.clear();
  }
  if (!tenant) throw new ApiError(401, 'unauthorized', 'API Key 无效或已吊销');
  req.tenant = tenant;
}

const idParam = z.object({ id: z.string().regex(/^[A-Za-z0-9_-]{1,64}$/) });
const listQuery = z.object({
  limit: z.coerce.number().int().min(1).max(100).default(20),
  before: z.string().datetime().optional(),
});

async function mustTemplate(req: FastifyRequest): Promise<TemplateRow> {
  const { id } = idParam.parse(req.params);
  const t = await getTemplate(req.tenant!.id, id);
  if (!t) throw new ApiError(404, 'template_not_found', '模板不存在');
  return t;
}

export async function v1Routes(app: FastifyInstance) {
  app.addHook('onRequest', authenticate);

  // ---------- 模板 ----------
  app.post('/templates', async (req, reply) => {
    const body = z
      .object({
        name: z.string().trim().min(1).max(80).default('未命名模板'),
        aspect: z.enum(ASPECTS).default('16:9'),
        aspect_policy: z.enum(ASPECT_POLICIES).default('reject'),
        editor_expires_in: z.number().int().min(60).optional(),
        // 编辑器发布后跳回调用方（白名单见 EDITOR_RETURN_ORIGINS）
        return_url: z.string().max(1024).optional(),
        // 底片：已上传的视频素材，作为编辑器里的示例视频
        sample_asset_id: z.string().regex(/^[A-Za-z0-9_-]{1,64}$/).optional(),
      })
      .parse(req.body ?? {});
    if (body.return_url) checkReturnUrl(body.return_url, config.editorReturnOrigins);
    if (body.sample_asset_id) {
      const a = await getAsset(req.tenant!.id, body.sample_asset_id);
      if (!a || a.kind !== 'video') throw new ApiError(422, 'invalid_sample', `素材 ${body.sample_asset_id} 不存在或不是视频`);
    }
    const doc = emptyTemplate(body.aspect);
    doc.canvas.aspect_policy = body.aspect_policy;
    const id = newId('tpl');
    const row = await q1<TemplateRow>('INSERT INTO templates (id, tenant_id, name, draft_doc, sample_asset_id) VALUES ($1,$2,$3,$4,$5) RETURNING *', [
      id,
      req.tenant!.id,
      body.name,
      doc,
      body.sample_asset_id ?? null,
    ]);
    const link = await createEditorLink(id, req.tenant!.id, body.editor_expires_in, 'edit', body.return_url);
    reply.code(201);
    return { ...(await templateView(row!)), editor_url: link.url, editor_url_expires_at: link.expires_at, return_url: link.return_url };
  });

  app.get('/templates', async (req) => {
    const { limit, before } = listQuery.parse(req.query);
    const rows = await q<TemplateRowWithVersion>(
      `${TEMPLATE_LIST_SQL} WHERE t.tenant_id = $1 AND t.deleted_at IS NULL AND ($2::timestamptz IS NULL OR t.updated_at < $2)
       ORDER BY t.updated_at DESC LIMIT $3`,
      [req.tenant!.id, before ?? null, limit],
    );
    return { data: await Promise.all(rows.map(templateView)) };
  });

  app.get('/templates/:id', async (req) => templateView(await mustTemplate(req)));

  app.get('/templates/:id/versions', async (req) => {
    const t = await mustTemplate(req);
    const rows = await q('SELECT version, var_schema AS variables, engine_version, published_at FROM template_versions WHERE template_id = $1 ORDER BY version DESC', [t.id]);
    return { data: rows };
  });

  app.get('/templates/:id/versions/:version', async (req) => {
    const t = await mustTemplate(req);
    const v = z.coerce.number().int().positive().parse((req.params as any).version);
    const row = await q1('SELECT version, doc, var_schema AS variables, engine_version, published_at FROM template_versions WHERE template_id = $1 AND version = $2', [t.id, v]);
    if (!row) throw new ApiError(404, 'version_not_found', '版本不存在');
    return row;
  });

  app.post('/templates/:id/editor-sessions', async (req, reply) => {
    const t = await mustTemplate(req);
    const body = z
      .object({ expires_in: z.number().int().min(60).optional(), mode: z.enum(['edit', 'view']).default('edit'), return_url: z.string().max(1024).optional() })
      .parse(req.body ?? {});
    reply.code(201);
    return createEditorLink(t.id, t.tenant_id, body.expires_in, body.mode, body.return_url);
  });

  app.post('/templates/:id/duplicate', async (req, reply) => {
    const t = await mustTemplate(req);
    const body = z.object({ name: z.string().trim().min(1).max(80).optional() }).parse(req.body ?? {});
    const id = newId('tpl');
    const row = await q1<TemplateRow>(
      'INSERT INTO templates (id, tenant_id, name, draft_doc, sample_asset_id) VALUES ($1,$2,$3,$4,$5) RETURNING *',
      [id, t.tenant_id, body.name ?? `${t.name} 副本`.slice(0, 80), t.draft_doc, t.sample_asset_id],
    );
    reply.code(201);
    return templateView(row!);
  });

  app.delete('/templates/:id', async (req, reply) => {
    const t = await mustTemplate(req);
    await q('UPDATE templates SET deleted_at = now() WHERE id = $1', [t.id]);
    await q('UPDATE editor_links SET revoked_at = now() WHERE template_id = $1 AND revoked_at IS NULL', [t.id]);
    reply.code(204);
    return null;
  });

  // ---------- 素材 ----------
  app.post('/assets', async (req, reply) => {
    if (!req.isMultipart()) throw new ApiError(415, 'unsupported_media', '请用 multipart/form-data 上传，字段名 file');
    const file = await req.file();
    if (!file) throw new ApiError(400, 'missing_file', '缺少文件字段 file');
    const row = await ingestStream(req.tenant!.id, file.file, file.filename ?? '');
    reply.code(201);
    return assetView(row, fileBaseFor(req.headers));
  });

  app.get('/assets', async (req) => {
    const { limit } = listQuery.parse(req.query);
    const kind = z.enum(['image', 'video', 'audio']).optional().parse((req.query as any).kind);
    const rows = await q('SELECT * FROM assets WHERE tenant_id = $1 AND ($2::text IS NULL OR kind = $2) ORDER BY created_at DESC LIMIT $3', [req.tenant!.id, kind ?? null, limit]);
    return { data: rows.map((a) => assetView(a, fileBaseFor(req.headers))) };
  });

  app.get('/assets/:id', async (req) => {
    const { id } = idParam.parse(req.params);
    const a = await getAsset(req.tenant!.id, id);
    if (!a) throw new ApiError(404, 'asset_not_found', '素材不存在');
    return assetView(a, fileBaseFor(req.headers));
  });

  // ---------- 渲染 ----------
  app.post('/renders', async (req, reply) => {
    const body = RenderBody.parse(req.body);
    const key = req.headers['idempotency-key'];
    const { row, replay } = await createRender(req.tenant!, body, { idempotencyKey: typeof key === 'string' ? key : undefined });
    reply.code(replay ? 200 : 202);
    if (replay) reply.header('Idempotent-Replayed', 'true');
    return renderView(row, fileBaseFor(req.headers));
  });

  app.post('/renders/batch', async (req, reply) => {
    const body = z
      .object({ items: z.array(z.unknown()).min(1).max(100) })
      .parse(req.body);
    const results = [];
    for (let i = 0; i < body.items.length; i++) {
      const raw = body.items[i] as any;
      try {
        const idem = typeof raw?.idempotency_key === 'string' ? raw.idempotency_key : undefined;
        const { idempotency_key: _drop, ...rest } = raw ?? {};
        const parsed = RenderBody.parse(rest);
        const { row, replay } = await createRender(req.tenant!, parsed, { idempotencyKey: idem });
        results.push({ index: i, ok: true, replay, render: renderView(row, fileBaseFor(req.headers)) });
      } catch (e: any) {
        const err = e instanceof ApiError ? { code: e.code, message: e.message } : e?.issues ? { code: 'invalid_request', message: e.issues.map((x: any) => `${x.path.join('.')}: ${x.message}`).join('；') } : null;
        if (!err) throw e;
        results.push({ index: i, ok: false, error: err });
      }
    }
    reply.code(207);
    return { data: results };
  });

  app.get('/renders', async (req) => {
    const { limit, before } = listQuery.parse(req.query);
    const f = z
      .object({ status: z.enum(['queued', 'running', 'succeeded', 'failed', 'canceled']).optional(), template_id: z.string().max(64).optional(), include_preview: z.enum(['true', 'false']).optional() })
      .parse(req.query);
    const rows = await q<RenderRow>(
      `SELECT * FROM renders WHERE tenant_id = $1 AND ($2::text IS NULL OR status = $2) AND ($3::text IS NULL OR template_id = $3)
         AND ($4::timestamptz IS NULL OR created_at < $4) AND ($6 OR preview = false)
       ORDER BY created_at DESC LIMIT $5`,
      [req.tenant!.id, f.status ?? null, f.template_id ?? null, before ?? null, limit, f.include_preview === 'true'],
    );
    return { data: rows.map((r) => renderView(r, fileBaseFor(req.headers))) };
  });

  app.get('/renders/:id', async (req) => {
    const { id } = idParam.parse(req.params);
    const r = await q1<RenderRow>('SELECT * FROM renders WHERE id = $1 AND tenant_id = $2', [id, req.tenant!.id]);
    if (!r) throw new ApiError(404, 'render_not_found', '渲染任务不存在');
    return renderView(r, fileBaseFor(req.headers));
  });

  app.post('/renders/:id/cancel', async (req) => {
    const { id } = idParam.parse(req.params);
    const r = await q1<RenderRow>(
      `UPDATE renders SET status = 'canceled', finished_at = now(), error_code = 'canceled', error_message = '调用方取消'
       WHERE id = $1 AND tenant_id = $2 AND status IN ('queued','running') RETURNING *`,
      [id, req.tenant!.id],
    );
    if (!r) {
      const exists = await q1<RenderRow>('SELECT status FROM renders WHERE id = $1 AND tenant_id = $2', [id, req.tenant!.id]);
      if (!exists) throw new ApiError(404, 'render_not_found', '渲染任务不存在');
      throw new ApiError(409, 'not_cancelable', `任务状态为 ${exists.status}，不能取消`);
    }
    await enqueueWebhook(r);
    return renderView(r, fileBaseFor(req.headers));
  });
}
