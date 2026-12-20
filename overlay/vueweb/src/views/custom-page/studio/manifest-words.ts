import type {
  CustomPageDataScope,
  CustomPageManifest,
  CustomPageManifestSource,
  CustomPageSource,
  CustomPageSourceField,
} from '@/service/api/custom-page';

/**
 * 把数据清单说成人话：这个页面读哪张表单 / 哪个数据流、哪些字段、带什么条件、是不是只给本人看。
 * 「清单」页和发布前的授权清单用的是同一份。
 *
 * 字段叫什么从两处找：服务端查过清单以后回的数据源（只有清单里列出来的字段），
 * 和「这张表单有哪些字段」的目录（条件里用到、但没列出来的字段要靠它）。都找不到就显示字段的编号。
 */

export interface SourceWords {
  key: string;
  kind: 'form' | 'flow' | 'unknown';
  /** 表单 / 数据流的名字；认不出来是空的 */
  label: string;
  /** 「表单《隐患上报与治理》」 */
  fromText: string;
  fields: Array<{ name: string; label: string; type: string }>;
  /** 固定条件，一条一句：「风险等级 是 较大、重大 之一」 */
  conditions: string[];
  /** 条件里有没有「打开页面的人自己」 */
  personal: boolean;
  /** 「只看 整改人 是自己 的记录」；不是只看自己的时候说明没有另加条件 */
  scopeText: string;
  /** 页面能传的参数，一条一句 */
  params: string[];
  sortText: string;
  pageSize: number;
  /** 成员字段的名字（上报人、整改人…） */
  memberFields: string[];
  /** 按全部数据公开的数据流，里面又有成员信息：汇总过的结果所有能打开页面的人都看得到 */
  risky: boolean;
}

type FieldLabels = Map<string, CustomPageSourceField>;

const ME_WORDS: Record<string, string> = {
  $me: '打开页面的人自己',
  '$me.dept': '打开页面的人所在的部门',
  '$me.name': '打开页面的人的姓名',
  '$me.dept_name': '打开页面的人的部门名称',
};

const OP_WORDS: Record<string, string> = {
  eq: '是',
  ne: '不是',
  like: '里含有',
  gt: '大于',
  gte: '不小于',
  lt: '小于',
  lte: '不大于',
};

function isMe(value: unknown): value is string {
  return typeof value === 'string' && Object.hasOwn(ME_WORDS, value);
}

function valueText(value: unknown): string {
  if (isMe(value)) return ME_WORDS[value];
  if (value === null || value === undefined) return '（空）';
  if (typeof value === 'string') return value === '' ? '（空）' : `「${value}」`;
  if (typeof value === 'number' || typeof value === 'boolean') return String(value);
  return JSON.stringify(value);
}

function labelOf(name: unknown, labels: FieldLabels): string {
  const key = typeof name === 'string' ? name : '';
  const found = labels.get(key);
  return found?.label ? `「${found.label}」` : `「${key || '?'}」`;
}

function conditionText(cond: Record<string, unknown>, labels: FieldLabels): { text: string; personal: boolean } {
  const field = labelOf(cond.field, labels);
  if (cond.empty === true) return { text: `${field} 是空的`, personal: false };
  if (cond.not_empty === true) return { text: `${field} 填了的`, personal: false };
  if (Array.isArray(cond.in)) {
    return { text: `${field} 是 ${cond.in.map((v) => valueText(v)).join('、')} 之一`, personal: false };
  }
  for (const op of Object.keys(OP_WORDS)) {
    if (Object.hasOwn(cond, op)) {
      const value = cond[op];
      return { text: `${field} ${OP_WORDS[op]} ${valueText(value)}`, personal: isMe(value) };
    }
  }
  return { text: `${field}（认不出来的条件）`, personal: false };
}

function paramText(name: string, spec: unknown, labels: FieldLabels): string {
  if (name === 'sort' && Array.isArray(spec)) {
    return `可以按 ${spec.map((f) => labelOf(f, labels)).join('、')} 排序`;
  }
  if (spec && typeof spec === 'object' && !Array.isArray(spec)) {
    const o = spec as Record<string, unknown>;
    if (Object.hasOwn(o, 'like')) {
      const list = Array.isArray(o.like) ? o.like : [o.like];
      return `可以按 ${list.map((f) => labelOf(f, labels)).join('、')} 搜关键字（参数 ${name}）`;
    }
    if (Object.hasOwn(o, 'eq')) return `可以按 ${labelOf(o.eq, labels)} 筛选（参数 ${name}）`;
  }
  return `参数 ${name}`;
}

function fromOf(source: CustomPageManifestSource): { kind: 'form' | 'flow' | 'unknown'; id: number } {
  const from = source.from;
  if (from && Array.isArray(from.form)) return { kind: 'form', id: Number(from.form[1]) || 0 };
  if (from && from.flow !== undefined) {
    const flow = Array.isArray(from.flow) ? from.flow[from.flow.length - 1] : from.flow;
    return { kind: 'flow', id: Number(flow) || 0 };
  }
  return { kind: 'unknown', id: 0 };
}

/** 清单里的每个表单数据源读的是哪个栏目（用来取字段目录）。 */
export function formColumnsOf(manifest: CustomPageManifest | null | undefined): number[] {
  const out = new Set<number>();
  for (const source of manifest?.sources ?? []) {
    const from = fromOf(source);
    if (from.kind === 'form' && from.id > 0) out.add(from.id);
  }
  return [...out];
}

const KIND_NOUNS: Record<string, string> = { form: '表单', flow: '数据流', unknown: '数据源' };

/** 字段叫什么：先用表单的字段目录，再用服务端查过清单以后回的（后者更准，盖住前者） */
function labelsOf(
  from: { kind: string; id: number },
  known: CustomPageSource | null,
  catalog: Map<number, CustomPageSourceField[]>,
): FieldLabels {
  const labels: FieldLabels = new Map();
  if (from.kind === 'form') for (const f of catalog.get(from.id) ?? []) labels.set(f.name, f);
  for (const f of known?.fields ?? []) labels.set(f.name, f);
  return labels;
}

function fieldsOf(source: CustomPageManifestSource, known: CustomPageSource | null, labels: FieldLabels) {
  const listed = Array.isArray(source.fields) && source.fields.length > 0;
  const names = listed ? (source.fields as string[]) : (known?.fields ?? []).map((f) => f.name);
  return names.map((name) => {
    const f = labels.get(String(name));
    return { name: String(name), label: f?.label || String(name), type: f?.type || '' };
  });
}

/** 固定条件说成话；带「打开页面的人自己」的那几条单独记下来 */
function conditionsOf(source: CustomPageManifestSource, labels: FieldLabels) {
  const all: string[] = [];
  const personal: string[] = [];
  const list = Array.isArray(source.where) ? source.where : [];
  for (const cond of list.filter((item) => item && typeof item === 'object')) {
    const said = conditionText(cond, labels);
    all.push(said.text);
    if (said.personal) personal.push(said.text);
  }
  return { all, personal };
}

function paramsOf(source: CustomPageManifestSource, labels: FieldLabels): string[] {
  if (!source.params || typeof source.params !== 'object') return [];
  return Object.entries(source.params).map(([name, spec]) => paramText(name, spec, labels));
}

function scopeOf(kind: string, conditions: { all: string[]; personal: string[] }, usesMe: boolean): string {
  if (conditions.personal.length) return `只看 ${conditions.personal.join('、并且 ')} 的记录`;
  if (usesMe) return '只看和自己有关的记录';
  if (conditions.all.length) return `符合条件的记录（${conditions.all.length} 个条件）`;
  return kind === 'flow' ? '整张结果，没有另加条件' : '自己有权限看的记录，没有另加条件';
}

function sortOf(source: CustomPageManifestSource, labels: FieldLabels): string {
  const sort = source.sort;
  if (!sort || typeof sort !== 'object' || !sort.field) return '';
  return `按 ${labelOf(sort.field, labels)} ${sort.dir === 'asc' ? '从小到大' : '从大到小'}`;
}

function describeSource(
  source: CustomPageManifestSource,
  resolved: CustomPageSource[],
  catalog: Map<number, CustomPageSourceField[]>,
  whole: boolean,
): SourceWords {
  const key = String(source.key ?? '');
  const from = fromOf(source);
  const known = resolved.find((item) => item.key === key) ?? null;
  const kind = known?.kind ?? from.kind;
  const labels = labelsOf(from, known, catalog);
  const fields = fieldsOf(source, known, labels);
  const conditions = conditionsOf(source, labels);
  const personal = conditions.personal.length > 0 || known?.uses_me === true;
  const label = known?.label || '';
  const noun = KIND_NOUNS[kind] ?? '数据源';
  const where = from.id > 0 ? `编号 ${from.id}` : '还没认出来';
  const memberFields = fields.filter((f) => f.type === 'member').map((f) => f.label);

  return {
    key,
    kind,
    label,
    fromText: label ? `${noun}《${label}》` : `${noun}（${where}）`,
    fields,
    conditions: conditions.all,
    personal,
    scopeText: scopeOf(kind, conditions, personal),
    params: paramsOf(source, labels),
    sortText: sortOf(source, labels),
    pageSize: Number(source.page_size) || known?.page_size || 20,
    memberFields,
    risky: whole && kind === 'flow' && !personal && memberFields.length > 0,
  };
}

/** 这一版的总条数按谁的范围算。没有设置的是以前做的页面，按全部数据 */
export function scopeOfManifest(manifest: CustomPageManifest | null | undefined): CustomPageDataScope {
  return manifest?.data_scope === 'viewer' ? 'viewer' : 'all';
}

export function describeManifest(
  manifest: CustomPageManifest | null | undefined,
  resolved: CustomPageSource[],
  catalog: Map<number, CustomPageSourceField[]>,
): SourceWords[] {
  return (manifest?.sources ?? [])
    .filter((source) => source && typeof source === 'object')
    .map((source) => describeSource(source, resolved, catalog, scopeOfManifest(manifest) === 'all'));
}

const TYPE_WORDS: Record<string, string> = {
  text: '文字',
  number: '数字',
  date: '日期',
  member: '成员',
  department: '部门',
  file: '图片 / 附件',
};

export function fieldTypeText(type: string): string {
  return TYPE_WORDS[type] ?? '';
}
