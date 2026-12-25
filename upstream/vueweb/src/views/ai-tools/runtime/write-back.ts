import axios from 'axios';
import { extractFormRuleViolations } from '@/service/api/jdy2-form-rules';
import type { AiParamSpec, AiToolCheck } from '@/service/api/ai-tools';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { type AiBinding, type AiBindingWriteMode, convertOutputForField, isEmptyValue, mergeByMode } from '../shared/binding';

/** 批量识别后往单据里写这一步：每一行写成了没有、没写成是为什么 */
export interface WriteResult {
  /** written 写进去了；failed 没有写进去；unsure 没收到结果；check 看不出写没写进去，要人工核对；held 识别完了还没写；kept 不用写 */
  state: 'written' | 'failed' | 'unsure' | 'check' | 'held' | 'kept';
  note: string;
}

/** 单据当时的内容（按字段 id） */
export interface RecordSnapshot {
  root_values: Record<string, unknown>;
  updated_at?: string | null;
}

/** 发出去了但没收到结果的一次写入 */
export interface PendingWrite {
  before: RecordSnapshot;
  sent: Record<string, unknown>;
}

/** 比较用：成员这类只看是不是同一个，换行和首尾空格不算差别 */
function comparable(v: unknown): string {
  if (v === null || v === undefined) return '';
  if (Array.isArray(v)) return JSON.stringify(v.map(comparable));
  if (typeof v === 'object') return String((v as { id?: unknown }).id ?? JSON.stringify(v));
  return String(v).replace(/\r\n/g, '\n').trim();
}

/** 单据从那次写入前到现在一点没变：上次肯定没写进去，可以放心再写 */
export function isUntouched(pending: PendingWrite, now: RecordSnapshot): boolean {
  const { before, sent } = pending;
  if ((before.updated_at ?? '') !== (now.updated_at ?? '')) return false;
  return Object.keys(sent).every((id) => comparable(before.root_values[id]) === comparable(now.root_values[id]));
}

/** 上次要写的内容现在都在单据里：上次其实写进去了 */
export function hasLanded(pending: PendingWrite, now: RecordSnapshot): boolean {
  return Object.entries(pending.sent).every(([id, value]) => comparable(value) === comparable(now.root_values[id]));
}

const APPEND_TEXT = ['input_text', 'textarea', 'rich_text'];

/** 按写入方式和单据现有内容合并；note 有内容 = 这个字段不写 */
function mergeInto(current: unknown, incoming: unknown, to: { mode: AiBindingWriteMode; type: string }): { value?: unknown; note?: string } {
  let add = incoming;
  if (to.mode === 'append' && !isEmptyValue(current)) {
    if (Array.isArray(current) && Array.isArray(incoming)) {
      const have = new Set(current.map(comparable));
      const fresh = incoming.filter((x) => !have.has(comparable(x)));
      if (!fresh.length) return { note: '里已经有了，没有重复加' };
      add = fresh;
    } else if (!APPEND_TEXT.includes(to.type) || typeof current !== 'string' || typeof incoming !== 'string') {
      return { note: '原来有内容，这种字段接不上去，没有改' };
    }
  }
  const merged = mergeByMode(current, add, to.mode);
  return merged.skipped ? { note: '原来有内容，没有覆盖' } : { value: merged.value };
}

/** 一行识别结果要写哪些字段；没写的字段说明为什么 */
export function planRow(
  outputs: Record<string, unknown> | null,
  now: Record<string, unknown>,
  by: { binding: AiBinding; specs: AiParamSpec[]; fields: FieldSchema[]; checks?: Record<string, AiToolCheck> | null },
): { root: Record<string, unknown>; notes: string[] } {
  const root: Record<string, unknown> = {};
  const notes: string[] = [];
  for (const out of by.binding.outputs) {
    const field = by.fields.find((f) => f.id === out.targetFieldId);
    if (field) {
      const spec = by.specs.find((o) => o.key === out.paramKey);
      const name = `「${field.label || field.id}」`;
      if (isDetailField(field, by.fields)) notes.push(`${name}是明细，批量时不能写`);
      else if (field.readonly) notes.push(`${name}是只读字段，不能写`);
      else if (by.checks?.[out.paramKey]?.level === 'review') notes.push(`${name}有疑点（${by.checks[out.paramKey].text || '请核对'}），没有写，请打开记录核对`);
      else if (spec) {
        const conv = convertOutputForField(outputs?.[out.paramKey], spec, field);
        if (conv.blocked) notes.push(`${name}${conv.blocked}`);
        else if (conv.value === null || conv.value === undefined) notes.push(`${name}没有识别到内容`);
        else {
          const current = Object.hasOwn(root, field.id) ? root[field.id] : now[field.id];
          const merged = mergeInto(current, conv.value, { mode: out.mode, type: field.type });
          if (merged.note) notes.push(`${name}${merged.note}`);
          else root[field.id] = merged.value;
        }
      }
    }
  }
  return { root, notes };
}

/** 明细，或者明细里的列 */
export function isDetailField(field: FieldSchema, fields: FieldSchema[]): boolean {
  const { parentId } = field as { parentId?: string | null };
  return field.type === 'subform' || fields.some((f) => f.type === 'subform' && (f.id === parentId || f.children?.some((c) => c.id === field.id)));
}

/** 读到内容以后单据又被别人改过，服务端没有写 */
export function isStale(error: unknown): boolean {
  return axios.isAxiosError(error) && error.response?.status === 409 && error.response.data?.code === 'INSTANCE_STALE';
}

/** 除了服务端明确拒绝（4xx），都可能已经写进去了：断网、超时、服务出错、内容存了但后面的步骤没走完 */
export function isNoResult(error: unknown): boolean {
  const status = axios.isAxiosError(error) ? (error.response?.status ?? 0) : 0;
  return status < 400 || status >= 500;
}

const HAS_CHINESE = /[\u4E00-\u9FFF]/;

/** 服务端偶尔只给字段标识：换成表单上看得到的名称 */
function withFieldNames(text: string, fields: FieldSchema[]): string {
  return fields.reduce((out, f) => {
    const code = String(f.code || '').trim();
    if (!code || !f.label || !out.includes(code)) return out;
    const escaped = code.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return out.replace(new RegExp(`(?<![\\w-])${escaped}(?![\\w-])`, 'g'), `「${f.label}」`);
  }, text);
}

function violationText(error: unknown, fields: FieldSchema[]): string {
  const texts = (extractFormRuleViolations(error) ?? []).map((v) => {
    const label = fields.find((f) => v.field && (f.code === v.field || f.id === v.field))?.label;
    const text = withFieldNames(v.message, fields);
    return label && !text.includes(label) ? `「${label}」${text}` : text;
  });
  return [...new Set(texts)].join('；');
}

const STATUS_NOTE: Record<number, string> = {
  401: '登录已失效，请重新登录后再试',
  403: '你没有修改这张单据的权限',
  404: '这张单据已经被删掉了，或者你看不到它',
};

/** 没写进去的原因，用人话说 */
export function writeFailText(error: unknown, fields: FieldSchema[]): string {
  const rules = violationText(error, fields);
  if (rules) return rules;
  const res = axios.isAxiosError(error) ? error.response : undefined;
  if (axios.isAxiosError(error) && !res) return '网络中断，没有收到结果。请检查网络，再点「重新写入」';
  if (res && STATUS_NOTE[res.status]) return STATUS_NOTE[res.status];
  if (res && res.status >= 500 && res.status !== 502) return '系统暂时没有响应，请稍后点「重新写入」';
  const body = res?.data as { message?: unknown; errors?: Record<string, string[]> } | undefined;
  const raw = Object.values(body?.errors ?? {}).flat()[0] ?? body?.message ?? (error instanceof Error ? error.message : '');
  const text = typeof raw === 'string' ? raw : '';
  return HAS_CHINESE.test(text) ? withFieldNames(text, fields) : '内容没有通过检查，请打开这条记录手工填写';
}
