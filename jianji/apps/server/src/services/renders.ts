import fs from 'node:fs';
import { LIBRARY_IDS, interpolate, parseAudioRef, parseImageRef, parseTemplate, qrMatrix, resolveInputs, type TemplateDoc } from '@zhenyin/engine';
import { z } from 'zod';
import { config } from '../config';
import { pool, q, q1 } from '../db';
import { assertPublicUrl } from '../security/ssrf';
import { absPath, signedUrl, webhookFileBase } from '../storage';
import { ApiError, canonicalJson, newId, sha256 } from '../util';
import { getAsset } from './assets';
import { getTemplate } from './templates';

export interface Tenant {
  id: string;
  name: string;
  webhook_secret: string;
  max_concurrency: number;
  max_queued: number;
  rate_limit_per_min: number;
}

const UPLOAD_HEADER_RE = /^(content-type|cache-control|content-disposition|x-oss-[a-z0-9-]+|x-amz-[a-z0-9-]+|x-cos-[a-z0-9-]+)$/i;

export const RenderBody = z.object({
  template_id: z.string().max(64),
  version: z.number().int().positive().optional(),
  source: z
    .object({ video_url: z.string().max(2048).optional(), asset_id: z.string().max(64).optional() })
    .refine((s) => !!s.video_url !== !!s.asset_id, '必须且只能提供 source.video_url 或 source.asset_id 之一'),
  variables: z.record(z.unknown()).optional(),
  output: z
    .object({
      quality: z.enum(['high', 'medium', 'low']).default('medium'),
      upload_url: z.string().max(4096).optional(),
      upload_headers: z
        .record(z.string().max(500))
        .refine((h) => Object.keys(h).length <= 10 && Object.keys(h).every((k) => UPLOAD_HEADER_RE.test(k)), '推送请求头只允许 Content-Type、Cache-Control、x-oss-*、x-amz-*、x-cos-*')
        .optional(),
    })
    .default({}),
  callback_url: z.string().max(2048).optional(),
  metadata: z
    .record(z.union([z.string().max(500), z.number(), z.boolean()]))
    .refine((m) => Object.keys(m).length <= 20, 'metadata 最多 20 个字段')
    .optional(),
});
export type RenderBodyT = z.infer<typeof RenderBody>;

export interface RenderInput {
  source: { video_url?: string; asset_id?: string };
  values: Record<string, string>;
  quality: 'high' | 'medium' | 'low';
  upload_url?: string;
  upload_headers?: Record<string, string>;
  trim?: { start: number; duration: number };
}

export interface RenderRow {
  id: string;
  tenant_id: string;
  template_id: string;
  version: number | null;
  preview: boolean;
  doc: TemplateDoc;
  input: RenderInput;
  input_hash: string;
  request_hash: string | null;
  idempotency_key: string | null;
  status: 'queued' | 'running' | 'succeeded' | 'failed' | 'canceled';
  priority: number;
  progress: number;
  attempts: number;
  created_at: Date;
  started_at: Date | null;
  finished_at: Date | null;
  output_key: string | null;
  output_size: number | null;
  output_meta: any;
  output_expired: boolean;
  cached: boolean;
  delivery: any;
  warnings: any[];
  error_code: string | null;
  error_message: string | null;
  metadata: Record<string, unknown> | null;
  callback_url: string | null;
}

export function renderView(r: RenderRow, fileBase: string = config.publicBaseUrl) {
  const out =
    r.status === 'succeeded' && r.output_key && !r.output_expired
      ? { ...signedUrl(r.output_key, config.outputUrlTtl, fileBase), size_bytes: r.output_size, ...(r.output_meta ?? {}) }
      : null;
  return {
    id: r.id,
    status: r.status,
    progress: r.status === 'succeeded' ? 1 : Math.round(r.progress * 1000) / 1000,
    template_id: r.template_id,
    version: r.version,
    preview: r.preview,
    cached: r.cached,
    attempts: r.attempts,
    created_at: r.created_at,
    started_at: r.started_at,
    finished_at: r.finished_at,
    output: out,
    output_expired: r.output_expired,
    delivery: r.delivery,
    warnings: r.warnings,
    error: r.error_code ? { code: r.error_code, message: r.error_message } : null,
    metadata: r.metadata,
  };
}

async function sourceFingerprint(tenantId: string, src: RenderInput['source']): Promise<string> {
  if (src.asset_id) {
    const a = await getAsset(tenantId, src.asset_id);
    if (!a || a.kind !== 'video') throw new ApiError(422, 'invalid_source', `素材 ${src.asset_id} 不存在或不是视频`);
    if (!fs.existsSync(absPath(a.storage_key))) throw new ApiError(422, 'invalid_source', '素材文件已不存在');
    return `asset:${a.sha256}`;
  }
  await assertPublicUrl(src.video_url!);
  return `url:${src.video_url}`;
}

const KIND_LABEL = { image: '图片', audio: '音频' } as const;

/** 媒体变量与模板里固定引用的素材：素材必须属于本租户、类型正确；URL 先做 SSRF 预检 */
async function checkMediaValues(tenantId: string, doc: TemplateDoc, values: Record<string, string>) {
  for (const v of doc.variables) {
    if ((v.type !== 'image' && v.type !== 'audio') || !values[v.key]) continue;
    const ref = v.type === 'image' ? parseImageRef(values[v.key]) : parseAudioRef(values[v.key]);
    if (!ref) throw new ApiError(422, 'invalid_variables', `变量 ${v.key} 的值无效`);
    if (ref.kind === 'asset') {
      const a = await getAsset(tenantId, ref.id);
      if (!a || a.kind !== v.type) throw new ApiError(422, 'invalid_variables', `变量 ${v.key} 引用的素材不存在或不是${KIND_LABEL[v.type]}`);
    } else if (ref.kind === 'lib') {
      if (!LIBRARY_IDS.has(ref.id)) throw new ApiError(422, 'invalid_variables', `变量 ${v.key} 引用的内置音频 ${ref.id} 不存在`);
    } else {
      await assertPublicUrl(ref.url);
    }
  }
  // 模板里固定的 asset: 素材也必须属于本租户
  const fixed: { src: string; kind: 'image' | 'audio'; owner: string }[] = [];
  for (const l of doc.layers) {
    if (l.type === 'image') fixed.push({ src: l.src, kind: 'image', owner: l.name });
    if (l.sfx) fixed.push({ src: l.sfx.src, kind: 'audio', owner: l.name });
  }
  for (const a of doc.audio.tracks) fixed.push({ src: a.src, kind: 'audio', owner: a.name });
  for (const f of fixed) {
    if (!f.src.startsWith('asset:')) continue;
    const a = await getAsset(tenantId, f.src.slice(6));
    if (!a || a.kind !== f.kind) throw new ApiError(422, 'invalid_template', `「${f.owner}」引用的${KIND_LABEL[f.kind]}素材不存在`);
  }
  // 二维码：变量替换后仍要放得进二维码
  for (const l of doc.layers) {
    if (l.type !== 'qrcode') continue;
    const content = interpolate(l.content, values);
    if (content && !qrMatrix(content, l.ecl)) throw new ApiError(422, 'invalid_variables', `二维码「${l.name}」的内容过长，超出二维码容量`);
  }
}

export interface CreateOptions {
  idempotencyKey?: string;
  preview?: { doc: TemplateDoc; start: number; duration: number; values: Record<string, string>; sampleAssetId: string };
}

/**
 * 创建渲染任务：
 *  幂等键 → 同一请求重复提交返回同一任务；请求体不同则 409
 *  结果缓存 → 相同输入（模板版本 + 变量 + 底片指纹 + 画质）秒回已有成片
 *  队列上限 → 单租户排队数超过上限返回 429
 */
export async function createRender(tenant: Tenant, body: RenderBodyT, opts: CreateOptions = {}): Promise<{ row: RenderRow; replay: boolean }> {
  const idem = opts.idempotencyKey;
  if (idem !== undefined && !/^[\x21-\x7e]{1,128}$/.test(idem)) throw new ApiError(400, 'invalid_idempotency_key', 'Idempotency-Key 必须是 1~128 个可见 ASCII 字符');
  const requestHash = sha256(canonicalJson(body));

  if (idem) {
    const existing = await q1<RenderRow>('SELECT * FROM renders WHERE tenant_id = $1 AND idempotency_key = $2', [tenant.id, idem]);
    if (existing) {
      if (existing.request_hash !== requestHash) throw new ApiError(409, 'idempotency_conflict', '同一个 Idempotency-Key 已用于内容不同的请求');
      return { row: existing, replay: true };
    }
  }

  let doc: TemplateDoc;
  let version: number | null;
  let values: Record<string, string>;
  let warnings: unknown[] = [];
  const tpl = await getTemplate(tenant.id, body.template_id);
  if (!tpl) throw new ApiError(404, 'template_not_found', '模板不存在');

  if (opts.preview) {
    doc = opts.preview.doc;
    version = null;
    values = opts.preview.values;
  } else {
    version = body.version ?? tpl.latest_version;
    if (!version) throw new ApiError(409, 'template_not_published', '模板还没有发布任何版本');
    const v = await q1<{ doc: TemplateDoc }>('SELECT doc FROM template_versions WHERE template_id = $1 AND version = $2', [tpl.id, version]);
    if (!v) throw new ApiError(404, 'version_not_found', `模板没有版本 ${version}`);
    // 旧版本模板补齐新字段默认值，渲染记录里保存完整结构
    const parsed = parseTemplate(v.doc);
    doc = parsed.ok ? parsed.doc : v.doc;
    const r = resolveInputs(doc, body.variables);
    if (r.errors.length) throw new ApiError(422, 'invalid_variables', r.errors.map((e) => e.message).join('；'), r.errors);
    values = r.values;
    warnings = r.warnings;
  }

  await checkMediaValues(tenant.id, doc, values);
  const srcFp = await sourceFingerprint(tenant.id, body.source);
  if (body.callback_url) await assertPublicUrl(body.callback_url);
  if (body.output.upload_url) await assertPublicUrl(body.output.upload_url);

  const input: RenderInput = {
    source: body.source,
    values,
    quality: body.output.quality,
    upload_url: body.output.upload_url,
    upload_headers: body.output.upload_headers,
    trim: opts.preview ? { start: opts.preview.start, duration: opts.preview.duration } : undefined,
  };
  const inputHash = opts.preview
    ? sha256(`preview:${newId('p')}`)
    : sha256(canonicalJson({ t: tpl.id, v: version, src: srcFp, values, q: input.quality }));

  const queued = await q1<{ n: number }>("SELECT count(*)::int AS n FROM renders WHERE tenant_id = $1 AND status = 'queued'", [tenant.id]);
  if ((queued?.n ?? 0) >= tenant.max_queued) throw new ApiError(429, 'queue_full', `排队任务已达上限 ${tenant.max_queued}，请稍后再试`);

  // 命中缓存：没有推送需求时直接复用已有成片
  let cachedFrom: RenderRow | null = null;
  if (!opts.preview && !input.upload_url) {
    cachedFrom = await q1<RenderRow>(
      `SELECT * FROM renders WHERE input_hash = $1 AND tenant_id = $2 AND status = 'succeeded' AND output_expired = false
         AND output_key IS NOT NULL AND finished_at > now() - make_interval(days => $3) ORDER BY finished_at DESC LIMIT 1`,
      [inputHash, tenant.id, Math.max(1, config.retentionDays - 1)],
    );
    if (cachedFrom && !fs.existsSync(absPath(cachedFrom.output_key!))) cachedFrom = null;
  }

  const id = newId('rnd');
  const common = [id, tenant.id, tpl.id, version, !!opts.preview, doc, input, inputHash, requestHash, idem ?? null];
  let row: RenderRow | null;
  try {
    if (cachedFrom) {
      row = await q1<RenderRow>(
        `INSERT INTO renders (id, tenant_id, template_id, version, preview, doc, input, input_hash, request_hash, idempotency_key,
           status, progress, cached, output_key, output_size, output_meta, warnings, metadata, callback_url, started_at, finished_at)
         VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,'succeeded',1,true,$11,$12,$13,$14,$15,$16,now(),now()) RETURNING *`,
        [...common, cachedFrom.output_key, cachedFrom.output_size, cachedFrom.output_meta, JSON.stringify(warnings), body.metadata ?? null, body.callback_url ?? null],
      );
    } else {
      row = await q1<RenderRow>(
        `INSERT INTO renders (id, tenant_id, template_id, version, preview, doc, input, input_hash, request_hash, idempotency_key,
           status, priority, warnings, metadata, callback_url)
         VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,'queued',$11,$12,$13,$14) RETURNING *`,
        [...common, opts.preview ? 10 : 0, JSON.stringify(warnings), body.metadata ?? null, body.callback_url ?? null],
      );
    }
  } catch (e: any) {
    // 并发提交同一个幂等键：唯一索引冲突，返回先写入的那条
    if (e?.code === '23505' && idem) {
      const existing = await q1<RenderRow>('SELECT * FROM renders WHERE tenant_id = $1 AND idempotency_key = $2', [tenant.id, idem]);
      if (existing) {
        if (existing.request_hash !== requestHash) throw new ApiError(409, 'idempotency_conflict', '同一个 Idempotency-Key 已用于内容不同的请求');
        return { row: existing, replay: true };
      }
    }
    throw e;
  }
  if (cachedFrom) await enqueueWebhook(row!);
  else await pool.query("NOTIFY zhenyin_renders");
  return { row: row!, replay: false };
}

export async function enqueueWebhook(r: RenderRow) {
  if (!r.callback_url) return;
  const event = r.status === 'succeeded' ? 'render.succeeded' : r.status === 'failed' ? 'render.failed' : r.status === 'canceled' ? 'render.canceled' : null;
  if (!event) return;
  const id = newId('evt');
  const payload = { id, type: event, created_at: new Date().toISOString(), data: renderView(r, webhookFileBase()) };
  await q('INSERT INTO webhook_deliveries (id, tenant_id, render_id, url, event, payload) VALUES ($1,$2,$3,$4,$5,$6)', [id, r.tenant_id, r.id, r.callback_url, event, payload]);
}
