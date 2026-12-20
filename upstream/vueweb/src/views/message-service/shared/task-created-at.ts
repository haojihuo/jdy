/** 任务创建时间：列表排序/展示（crontab 无正式创建时间列时的前端约定） */

import { useAuthStore } from '@/store/modules/auth';

const META_MARK = '::__meta=';

export function formatNowForTaskCreatedAt(): string {
  const d = new Date();
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
}

/** 创建任务时写入 sendtype meta 的操作人（当前登录用户名） */
export function resolveCurrentOperatorName(): string {
  try {
    const name = useAuthStore().userInfo.userName?.trim();
    if (name) return name;
  } catch {
    // Pinia 未就绪时回退
  }
  return '';
}

function normalizeCreatedAtDisplay(raw: string): string {
  const text = String(raw || '').trim();
  if (!text) return '';
  // 兼容 ISO：2026-09-16T11:00:00.000Z → 本地可读
  const parsed = Date.parse(text.includes('T') ? text : text.replace(/-/g, '/'));
  if (!Number.isFinite(parsed)) return text;
  const d = new Date(parsed);
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
}

function parseSendtypeMeta(sendtype: string): Record<string, unknown> | null {
  const raw = String(sendtype || '');
  const idx = raw.indexOf(META_MARK);
  if (idx < 0) return null;
  try {
    return JSON.parse(decodeURIComponent(raw.slice(idx + META_MARK.length))) as Record<
      string,
      unknown
    >;
  } catch {
    return null;
  }
}

function pickCreatedAtFromSendtype(sendtype: string): string {
  const meta = parseSendtypeMeta(sendtype);
  if (!meta) return '';
  return normalizeCreatedAtDisplay(String(meta.createdAt ?? meta.created_at ?? '').trim());
}

function pickOperatorFromSendtype(sendtype: string): string {
  const meta = parseSendtypeMeta(sendtype);
  if (!meta) return '';
  return String(meta.operator ?? meta.operatorName ?? meta.createdBy ?? '').trim();
}

/** 从任务 DTO / sendtype 快照取创建时间；都没有则空串（排序回退 id） */
export function pickTaskCreatedAt(dto: {
  id?: string | number;
  sendtype?: string;
  [key: string]: unknown;
}): string {
  const keys = [
    'createtime',
    'create_time',
    'created_at',
    'createdAt',
    'addtime',
    'add_time',
  ] as const;
  for (const key of keys) {
    const value = normalizeCreatedAtDisplay(String(dto[key] ?? '').trim());
    if (value) return value;
  }
  return pickCreatedAtFromSendtype(String(dto.sendtype || ''));
}

/** 从任务 DTO / sendtype 快照取操作人；旧任务无快照则空串 */
export function pickTaskOperator(dto: { sendtype?: string; [key: string]: unknown }): string {
  const keys = [
    'operator',
    'operatorName',
    'admins',
    'adminname',
    'adminName',
    'createdBy',
  ] as const;
  for (const key of keys) {
    const value = String(dto[key] ?? '').trim();
    if (value) return value;
  }
  return pickOperatorFromSendtype(String(dto.sendtype || ''));
}

function createdAtTimestamp(value?: string): number {
  const text = String(value || '').trim();
  if (!text) return Number.NaN;
  return Date.parse(text.includes('T') ? text : text.replace(/-/g, '/'));
}

function compareTaskId(a: string, b: string): number {
  const na = Number(a);
  const nb = Number(b);
  if (Number.isFinite(na) && Number.isFinite(nb) && na !== nb) return na - nb;
  return String(a).localeCompare(String(b), undefined, { numeric: true });
}

/** 升序：创建时间早 → 晚；无时间则按任务 id（自增近似创建序） */
export function compareTasksByCreatedAtAsc(
  a: { id: string; createdAt?: string },
  b: { id: string; createdAt?: string },
): number {
  const ta = createdAtTimestamp(a.createdAt);
  const tb = createdAtTimestamp(b.createdAt);
  const aOk = Number.isFinite(ta);
  const bOk = Number.isFinite(tb);
  if (aOk && bOk && ta !== tb) return ta - tb;
  if (aOk !== bOk) return aOk ? 1 : -1;
  return compareTaskId(String(a.id), String(b.id));
}

export function sortTasksNewestFirst<T extends { id: string; createdAt?: string }>(
  items: T[],
): T[] {
  return [...items].sort((a, b) => compareTasksByCreatedAtAsc(b, a));
}
