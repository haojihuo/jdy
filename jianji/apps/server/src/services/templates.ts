import { ENGINE_VERSION, lintTemplate, parseTemplate, variableSchema, type TemplateDoc } from '@zhenyin/engine';
import { config } from '../config';
import { q, q1, tx } from '../db';
import { ApiError, newId, randomToken, sha256 } from '../util';
import { checkReturnUrl } from './return-url';

export interface TemplateRow {
  id: string;
  tenant_id: string;
  name: string;
  draft_doc: TemplateDoc;
  draft_rev: number;
  latest_version: number | null;
  sample_asset_id: string | null;
  created_at: Date;
  updated_at: Date;
  deleted_at: Date | null;
}

export async function getTemplate(tenantId: string, id: string): Promise<TemplateRow | null> {
  if (!/^[A-Za-z0-9_-]{1,64}$/.test(id)) return null;
  return q1<TemplateRow>('SELECT * FROM templates WHERE id = $1 AND tenant_id = $2 AND deleted_at IS NULL', [id, tenantId]);
}

/** 列表用：一条联表查询带出最新版本的变量说明，避免每个模板再查一次（N+1） */
export type TemplateRowWithVersion = TemplateRow & { v_var_schema?: unknown; v_published_at?: Date | null };
export const TEMPLATE_LIST_SQL = `SELECT t.*, v.var_schema AS v_var_schema, v.published_at AS v_published_at
  FROM templates t LEFT JOIN template_versions v ON v.template_id = t.id AND v.version = t.latest_version`;

export async function templateView(t: TemplateRowWithVersion) {
  const preloaded = 'v_var_schema' in t;
  const v = preloaded
    ? t.latest_version ? { var_schema: t.v_var_schema, published_at: t.v_published_at as Date } : null
    : t.latest_version
      ? await q1<{ var_schema: unknown; published_at: Date }>('SELECT var_schema, published_at FROM template_versions WHERE template_id = $1 AND version = $2', [t.id, t.latest_version])
      : null;
  return {
    id: t.id,
    name: t.name,
    aspect: t.draft_doc.canvas.aspect,
    latest_version: t.latest_version,
    published_at: v?.published_at ?? null,
    variables: v?.var_schema ?? null,
    draft_rev: t.draft_rev,
    created_at: t.created_at,
    updated_at: t.updated_at,
  };
}

export async function createEditorLink(templateId: string, tenantId: string, ttl?: number, mode: 'edit' | 'view' = 'edit', returnUrl?: string) {
  const seconds = Math.min(Math.max(60, ttl ?? config.editorLinkTtl), config.editorLinkTtlMax);
  // 发布后跳回调用方：只接受白名单 origin（EDITOR_RETURN_ORIGINS）
  const ret = returnUrl ? checkReturnUrl(returnUrl, config.editorReturnOrigins) : null;
  const token = randomToken(24);
  const expires = new Date(Date.now() + seconds * 1000);
  await q('INSERT INTO editor_links (id, template_id, tenant_id, link_hash, mode, expires_at, return_url) VALUES ($1,$2,$3,$4,$5,$6,$7)', [
    newId('edl'),
    templateId,
    tenantId,
    sha256(token),
    mode,
    expires,
    ret,
  ]);
  return { url: `${config.publicBaseUrl}/e/${token}`, expires_at: expires.toISOString(), mode, return_url: ret };
}

/** 乐观锁保存草稿：rev 不一致返回 409 */
export async function saveDraft(templateId: string, doc: unknown, rev: number, name?: string) {
  const parsed = parseTemplate(doc);
  if (!parsed.ok) throw new ApiError(422, 'invalid_template', '模板结构不合法', parsed.issues);
  const row = await q1<{ draft_rev: number; updated_at: Date }>(
    `UPDATE templates SET draft_doc = $1, draft_rev = draft_rev + 1, updated_at = now(), name = COALESCE($4, name)
     WHERE id = $2 AND draft_rev = $3 AND deleted_at IS NULL RETURNING draft_rev, updated_at`,
    [parsed.doc, templateId, rev, name ?? null],
  );
  if (!row) {
    const cur = await q1<{ draft_rev: number; updated_at: Date }>('SELECT draft_rev, updated_at FROM templates WHERE id = $1', [templateId]);
    throw new ApiError(409, 'draft_conflict', '草稿已在其他地方被修改', { current_rev: cur?.draft_rev, updated_at: cur?.updated_at });
  }
  return { rev: row.draft_rev, updated_at: row.updated_at };
}

/** 发布：锁住模板行，版本号严格递增；只发布与 rev 一致的草稿 */
export async function publish(templateId: string, rev: number) {
  return tx(async (c) => {
    const t = (await c.query('SELECT * FROM templates WHERE id = $1 AND deleted_at IS NULL FOR UPDATE', [templateId])).rows[0] as TemplateRow | undefined;
    if (!t) throw new ApiError(404, 'not_found', '模板不存在');
    if (t.draft_rev !== rev) throw new ApiError(409, 'draft_conflict', '草稿已更新，请保存后再发布', { current_rev: t.draft_rev });
    const parsed = parseTemplate(t.draft_doc);
    if (!parsed.ok) throw new ApiError(422, 'invalid_template', '模板结构不合法', parsed.issues);
    const lint = lintTemplate(parsed.doc);
    if (lint.errors.length) throw new ApiError(422, 'template_errors', '模板有错误，无法发布', lint.errors);
    const version = (t.latest_version ?? 0) + 1;
    await c.query('INSERT INTO template_versions (template_id, version, doc, var_schema, engine_version) VALUES ($1,$2,$3,$4,$5)', [
      templateId,
      version,
      parsed.doc,
      JSON.stringify(variableSchema(parsed.doc)),
      ENGINE_VERSION,
    ]);
    await c.query('UPDATE templates SET latest_version = $1, updated_at = now() WHERE id = $2', [version, templateId]);
    return { version, warnings: lint.warnings };
  });
}
