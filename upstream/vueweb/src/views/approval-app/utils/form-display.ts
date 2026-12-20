import { getFormDefinitionSchema } from '@/service/api/form-designer';
import { fetchAccessibleSystemApps } from '@/service/api/system-app';
import { fetchSystemColumnList } from '@/service/api/system-column';
import {
  type FormSchema,
  type PersistedFieldSchema,
  defaultFormSchema,
} from '@/views/form-designer/types/schema';
import { formatDialogValueForTable } from '@/views/cube/system-manage/runtime/dialog-values';

export type ApprovalFormFieldMeta = {
  key: string;
  label: string;
  type: string;
};

export type ApprovalFormEntry = {
  key: string;
  label: string;
  value: string;
};

const schemaCache = new Map<string, PersistedFieldSchema[]>();
const formSchemaCache = new Map<string, FormSchema | null>();
const definitionIdCache = new Map<string, number>();
/** systemId → (columnId → name) */
const columnNameBySystem = new Map<number, Map<number, string>>();
const columnNameLoading = new Map<number, Promise<Map<number, string>>>();
/** systemId → system name */
let systemNameMap: Map<number, string> | null = null;
let systemNameLoading: Promise<Map<number, string>> | null = null;

function cacheKey(systemId: number, columnId: number): string {
  return `${systemId}:${columnId}`;
}

type FlowSnapshotNode = {
  id?: unknown;
  type?: unknown;
  fields?: unknown;
  branches?: unknown;
  buttons?: unknown;
  signature?: unknown;
};

/** 审批节点上的手写签名配置；必填对本节点的所有操作生效 */
export interface SignatureConfig {
  enabled: boolean;
  required: boolean;
}

/** 审批节点上「退回」按钮的配置 */
export interface RollbackButtonConfig {
  enabled: boolean;
  label: string;
  /** 退回意见是否必填 */
  commentRequired: boolean;
  /** 退回给发起人后重新提交的走向；actor 表示退回时由操作人当场选 */
  resumeMode: 'restart' | 'current' | 'actor';
}

/** 条件分支节点各分支下的子节点链 */
function branchChildren(node: FlowSnapshotNode): unknown[] {
  if (!Array.isArray(node.branches)) return [];

  return node.branches.flatMap((branch) => {
    const children = (branch as { children?: unknown } | null)?.children;
    return Array.isArray(children) ? children : [];
  });
}

/** 在流程快照里按 id 找节点，条件分支的子链一并查找 */
function findSnapshotNode(nodes: unknown, nodeId: string): FlowSnapshotNode | null {
  const queue: unknown[] = Array.isArray(nodes) ? [...nodes] : [];

  while (queue.length > 0) {
    const raw = queue.shift();
    const node = raw && typeof raw === 'object' ? (raw as FlowSnapshotNode) : null;
    if (node) {
      if (String(node.id ?? '') === nodeId) return node;
      queue.push(...branchChildren(node));
    }
  }

  return null;
}

/**
 * 取该审批节点上「退回」按钮的配置。
 *
 * 老流程的快照里没有 rollback 这一项，此时按未启用处理——不能凭空给审批人多出一个退回入口，
 * 后端那边也是同一套判定。
 */
export function readRollbackConfig(
  flowSnapshot: { nodes?: unknown[] } | null | undefined,
  nodeId: string | null | undefined,
): RollbackButtonConfig {
  const off: RollbackButtonConfig = {
    enabled: false,
    label: '退回',
    commentRequired: true,
    resumeMode: 'restart',
  };

  const id = String(nodeId || '').trim();
  if (!id) return off;

  const node = findSnapshotNode(flowSnapshot?.nodes, id);
  if (!node || !Array.isArray(node.buttons)) return off;

  const raw = node.buttons.find(
    (b) => b && typeof b === 'object' && (b as { key?: unknown }).key === 'rollback',
  ) as Record<string, unknown> | undefined;
  if (!raw || raw.enabled !== true) return off;

  const mode = String(raw.resumeMode ?? 'restart');

  return {
    enabled: true,
    label: String(raw.label || '') || '退回',
    commentRequired: raw.commentRequired !== false,
    resumeMode: mode === 'current' || mode === 'actor' ? mode : 'restart',
  };
}

/** 老流程的快照里没有 signature，按未开启处理；判定口径与后端一致 */
export function readSignatureConfig(
  flowSnapshot: { nodes?: unknown[] } | null | undefined,
  nodeId: string | null | undefined,
): SignatureConfig {
  const id = String(nodeId || '').trim();
  const node = id ? findSnapshotNode(flowSnapshot?.nodes, id) : null;
  const raw =
    node?.signature && typeof node.signature === 'object'
      ? (node.signature as { enabled?: unknown; required?: unknown })
      : null;
  const enabled = raw?.enabled === true;

  return { enabled, required: enabled && raw?.required === true };
}

/**
 * 取该审批节点配置为「隐藏」的字段 id。
 *
 * 流程保存时只落非默认项（默认可见），所以快照里的 fields 基本就是被隐藏的那些。
 */
export function collectHiddenFieldIds(
  flowSnapshot: { nodes?: unknown[] } | null | undefined,
  nodeId: string | null | undefined,
): Set<string> {
  const hidden = new Set<string>();
  const id = String(nodeId || '').trim();
  if (!id) return hidden;

  const node = findSnapshotNode(flowSnapshot?.nodes, id);
  if (!node || !Array.isArray(node.fields)) return hidden;

  for (const raw of node.fields) {
    if (raw && typeof raw === 'object') {
      const perm = raw as { fieldId?: unknown; visibility?: unknown };
      const fieldId = String(perm.fieldId ?? '').trim();
      if (fieldId && perm.visibility === 'hidden') hidden.add(fieldId);
    }
  }

  return hidden;
}

function normalizeFormSchema(raw: unknown): FormSchema | null {
  if (!raw || typeof raw !== 'object') return null;
  const schema = raw as Partial<FormSchema>;
  if (!Array.isArray(schema.fieldSchema)) return null;
  return {
    formSchema: {
      ...defaultFormSchema.formSchema,
      ...(schema.formSchema || {}),
    },
    fieldSchema: schema.fieldSchema,
    runtimeState: schema.runtimeState || { ...defaultFormSchema.runtimeState },
  };
}

/**
 * 拉取并缓存完整表单 schema（供 FormRuntime 查看态渲染）。
 *
 * 传入 definitionId 时取的是那一版结构，用于按提交时的样子回放历史单据；
 * 不传则取该栏目最新版。两者分开缓存，历史版本不会污染最新版。
 */
export async function loadApprovalFormSchema(
  systemId: number,
  columnId: number,
  definitionId = 0,
): Promise<FormSchema | null> {
  if (systemId <= 0 || columnId <= 0) return null;
  const pinned = definitionId > 0;
  const key = pinned ? `def:${definitionId}` : cacheKey(systemId, columnId);
  if (formSchemaCache.has(key)) return formSchemaCache.get(key) || null;
  try {
    // 定版查询里 system_id 只用于隔离请求头，不参与查询模式判定
    const res = await getFormDefinitionSchema(
      pinned
        ? { definition_id: definitionId, system_id: systemId }
        : { system_id: systemId, column_id: columnId },
    );
    const schema = normalizeFormSchema(res.schema);
    formSchemaCache.set(key, schema);
    schemaCache.set(key, schema?.fieldSchema || []);
    if (!pinned) {
      const defId = Number(res.definition?.id || 0);
      if (defId > 0) definitionIdCache.set(cacheKey(systemId, columnId), defId);
    }
    return schema;
  } catch {
    // 版本被清理等原因取不到时回退最新版，至少能渲染出内容
    if (pinned) return loadApprovalFormSchema(systemId, columnId);
    formSchemaCache.set(key, null);
    schemaCache.set(key, []);
    return null;
  }
}

export function getCachedApprovalDefinitionId(systemId: number, columnId: number): number {
  return definitionIdCache.get(cacheKey(systemId, columnId)) || 0;
}

/** 拉取并缓存栏目表单字段 schema（按 code 对齐 form_data） */
export async function loadApprovalFieldSchema(
  systemId: number,
  columnId: number,
): Promise<PersistedFieldSchema[]> {
  if (systemId <= 0 || columnId <= 0) return [];
  const key = cacheKey(systemId, columnId);
  const hit = schemaCache.get(key);
  if (hit) return hit;
  const schema = await loadApprovalFormSchema(systemId, columnId);
  return schema?.fieldSchema || [];
}

export async function loadApprovalFieldSchemas(
  pairs: Array<{ systemId: number; columnId: number }>,
): Promise<Map<string, PersistedFieldSchema[]>> {
  const unique = new Map<string, { systemId: number; columnId: number }>();
  for (const p of pairs) {
    if (p.systemId > 0 && p.columnId > 0) {
      unique.set(cacheKey(p.systemId, p.columnId), p);
    }
  }
  await Promise.all(
    [...unique.values()].map((p) => loadApprovalFieldSchema(p.systemId, p.columnId)),
  );
  const out = new Map<string, PersistedFieldSchema[]>();
  for (const [k] of unique) {
    out.set(k, schemaCache.get(k) || []);
  }
  return out;
}

export function fieldMetaFromSchema(fields: PersistedFieldSchema[]): ApprovalFormFieldMeta[] {
  const skip = new Set(['divider', 'tabs', 'subform']);
  return fields
    .filter((f) => f && f.code && !skip.has(String(f.type)))
    .map((f) => ({
      key: String(f.code),
      label: String(f.label || f.code),
      type: String(f.type || ''),
    }));
}

function stripRichText(value: unknown): string {
  const raw = String(value ?? '').trim();
  if (!raw) return '';
  return raw
    .replace(/&nbsp;/gi, ' ')
    .replace(/&#160;/gi, ' ')
    .replace(/\u00A0/g, ' ')
    .replace(/<br\s*\/?>/gi, ' ')
    .replace(/<[^>]+>/g, '')
    .replace(/\u200B/g, '')
    .replace(/\s+/g, ' ')
    .trim();
}

function serializeUpload(raw: unknown): string {
  if (!Array.isArray(raw) || raw.length === 0) return '';
  return `共 ${raw.length} 个文件`;
}

/** 把 form_data 值格式化为可读文本 */
export function formatApprovalFieldValue(type: string, value: unknown): string {
  if (value === null || value === undefined || value === '') return '-';
  if (type === 'rich_text') {
    return stripRichText(value) || '-';
  }
  if (type === 'tabs' || type === 'divider') return '-';
  const text = formatDialogValueForTable(type || 'input_text', value, serializeUpload);
  const s = String(text ?? '').trim();
  return s || '-';
}

function firstFieldValueByType(
  data: Record<string, unknown>,
  fields: ApprovalFormFieldMeta[],
  type: string,
): string {
  const hit = fields.find((f) => f.type === type && String(data[f.key] ?? '').trim());
  return hit ? String(data[hit.key] ?? '').trim() : '';
}

function firstPlainTextValue(data: Record<string, unknown>): string {
  const entry = Object.entries(data).find(([k, raw]) => {
    if (k.startsWith('_') || typeof raw !== 'string') return false;
    const v = raw.trim();
    if (!v || v.length > 64) return false;
    if (v.startsWith('<') || v.startsWith('{') || v.startsWith('[')) return false;
    if (/^[a-f0-9]{24}$/i.test(v)) return false;
    return true;
  });
  return entry ? String(entry[1]).trim() : '';
}

/**
 * 审批列表标题：优先流水号 → 单行文本 → 表单标题+短编号 → 实例号
 */
export function resolveApprovalDisplayTitle(input: {
  formData?: Record<string, unknown> | null;
  fields?: ApprovalFormFieldMeta[];
  formTitle?: string | null;
  instanceId?: number | string | null;
  formInstanceId?: string | null;
}): string {
  const data = input.formData || {};
  const fields = input.fields || [];

  const serial = firstFieldValueByType(data, fields, 'serial_number');
  if (serial) return serial;

  const text = firstFieldValueByType(data, fields, 'input_text');
  if (text) return text;

  if (fields.length === 0) {
    const plain = firstPlainTextValue(data);
    if (plain) return plain;
  }

  const formTitle = String(input.formTitle || '').trim();
  if (formTitle && input.instanceId) return `${formTitle} #${input.instanceId}`;
  if (input.instanceId) return `审批 #${input.instanceId}`;
  if (formTitle) return formTitle;
  return input.formInstanceId || '未命名审批';
}

/** 详情页字段列表：按 schema 顺序，带中文标签与格式化值 */
export function buildApprovalFormEntries(
  formData: Record<string, unknown> | null | undefined,
  fields: PersistedFieldSchema[],
): ApprovalFormEntry[] {
  const data = formData || {};
  const metas = fieldMetaFromSchema(fields);
  if (metas.length > 0) {
    return metas.map((f) => ({
      key: f.key,
      label: f.label,
      value: formatApprovalFieldValue(f.type, data[f.key]),
    }));
  }
  return Object.entries(data)
    .filter(([k]) => !k.startsWith('_'))
    .map(([key, value]) => ({
      key,
      label: key,
      value: formatApprovalFieldValue('', value),
    }));
}

export function schemaCacheKey(systemId: number, columnId: number): string {
  return cacheKey(systemId, columnId);
}

async function ensureSystemColumnNames(systemId: number): Promise<Map<number, string>> {
  const hit = columnNameBySystem.get(systemId);
  if (hit) return hit;
  const pending = columnNameLoading.get(systemId);
  if (pending) return pending;

  const job = fetchSystemColumnList(systemId)
    .then((list) => {
      const map = new Map<number, string>();
      for (const col of list || []) {
        const id = Number(col.id);
        const name = String(col.name || '').trim();
        if (Number.isFinite(id) && id > 0 && name) map.set(id, name);
      }
      columnNameBySystem.set(systemId, map);
      return map;
    })
    .catch(() => {
      const empty = new Map<number, string>();
      columnNameBySystem.set(systemId, empty);
      return empty;
    })
    .finally(() => {
      columnNameLoading.delete(systemId);
    });

  columnNameLoading.set(systemId, job);
  return job;
}

/** 批量解析栏目名：key = `${systemId}:${columnId}` */
export async function loadApprovalColumnNames(
  pairs: Array<{ systemId: number; columnId: number }>,
): Promise<Map<string, string>> {
  const systemIds = [
    ...new Set(pairs.map((p) => Number(p.systemId)).filter((id) => Number.isFinite(id) && id > 0)),
  ];
  await Promise.all(systemIds.map((id) => ensureSystemColumnNames(id)));

  const out = new Map<string, string>();
  for (const p of pairs) {
    const systemId = Number(p.systemId);
    const columnId = Number(p.columnId);
    if (systemId > 0 && columnId > 0) {
      const name = columnNameBySystem.get(systemId)?.get(columnId);
      if (name) out.set(cacheKey(systemId, columnId), name);
    }
  }
  return out;
}

/** 列表标题：栏目名（主）+ 节点名（辅） */
export function resolveApprovalListHeading(input: {
  columnName?: string | null;
  nodeName?: string | null;
  fallbackTitle?: string | null;
}): { title: string; nodeName: string } {
  const columnName = String(input.columnName || '').trim();
  const nodeName = String(input.nodeName || '').trim();
  const fallback = String(input.fallbackTitle || '').trim();
  return {
    title: columnName || fallback || '未命名栏目',
    nodeName,
  };
}

/**
 * 流程版本号展示为 V1/V2；实例发起时的版本已被删除或历史数据未记录版本时返回空串。
 */
export function formatApprovalFlowVersion(version: number | null | undefined): string {
  const n = Number(version);
  if (!Number.isFinite(n) || n <= 0) return '';
  return `V${n}`;
}

/** 拉取可访问系统名册：systemId → 系统名称 */
export async function loadApprovalSystemNames(): Promise<Map<number, string>> {
  if (systemNameMap) return systemNameMap;
  if (systemNameLoading) return systemNameLoading;

  systemNameLoading = fetchAccessibleSystemApps()
    .then((list) => {
      const map = new Map<number, string>();
      for (const s of list || []) {
        const id = Number(s.id);
        const name = String(s.name || '').trim();
        if (Number.isFinite(id) && id > 0 && name) map.set(id, name);
      }
      systemNameMap = map;
      return map;
    })
    .catch(() => {
      const empty = new Map<number, string>();
      systemNameMap = empty;
      return empty;
    })
    .finally(() => {
      systemNameLoading = null;
    });

  return systemNameLoading;
}

export function formatApprovalSystemName(
  map: Map<number, string> | null | undefined,
  systemId: number | null | undefined,
): string {
  const id = Number(systemId);
  if (!Number.isFinite(id) || id <= 0) return '-';
  return map?.get(id) || systemNameMap?.get(id) || `系统#${id}`;
}
