import type { JsonSchema } from '@/service/api/website';

/**
 * 企业官网 S3：按区块 schema.json（S2 产出）自动生成参数表单 —— 纯函数部分（有单测 schema-utils.test.ts）。
 *
 * 支持的 JSON Schema 子集与控件推断（交接单 S3.md §2 有同一张表，S2 写 schema 时照着用）：
 *   type string              → 单行输入；maxLength > 120 或 format/x-widget = textarea → 多行
 *     format / x-widget = richtext  → 富文本（白名单标签，服务端再过滤）
 *     format / x-widget = image     → 图片上传（站点素材接口，存 asset:<id>）
 *     format / x-widget = media|file → 文件上传（pdf / doc / xls / mp4，存 asset:<id>）
 *     format / x-widget = color     → 取色
 *     format = link | site-link | uri | url、x-widget = link → 链接（page:<key>[#区块]、#区块、http(s)、tel:、mailto:）
 *     x-widget = page 或属性名为 page → 选本站页面
 *     format = date / email / tel   → 对应输入
 *     enum（+ enumNames / x-enum-titles）或 oneOf[{const,title}] → 下拉（≤4 项用单选按钮）
 *   type number / integer    → 数字；x-widget = slider 且有 minimum/maximum → 滑块
 *   type boolean             → 开关
 *   type object              → 分组（properties 顺序 = 显示顺序；x-order 可覆盖）
 *   type array               → items 是 object：可增删、拖动排序的卡片列表（minItems/maxItems）；
 *                              items 是 string：标签式列表；items format=image：多图
 *   $ref                     → 只认本文件内 #/definitions/x、#/$defs/x（S1 不支持 $ref，这里只是兼容）
 *   x-hidden: true           → 不显示（保留原值）
 *   x-placeholder / x-help   → 占位 / 说明（缺省用 description）
 */

export type FieldWidget =
  | 'text'
  | 'textarea'
  | 'richtext'
  | 'image'
  | 'images'
  | 'file'
  | 'color'
  | 'link'
  | 'page'
  | 'date'
  | 'email'
  | 'tel'
  | 'number'
  | 'slider'
  | 'switch'
  | 'select'
  | 'radio'
  | 'tags'
  | 'object'
  | 'list'
  | 'unknown';

export interface EnumOption {
  value: string | number | boolean;
  label: string;
}

export interface FieldError {
  path: string;
  message: string;
}

const MAX_REF_DEPTH = 12;

function isObj(v: unknown): v is Record<string, unknown> {
  return Boolean(v) && typeof v === 'object' && !Array.isArray(v);
}

/** 主类型（type 是数组时取第一个非 null） */
export function schemaType(schema: JsonSchema | undefined): string {
  if (!schema) return '';
  const t = schema.type;
  if (Array.isArray(t)) return String(t.find((x) => x !== 'null') ?? '');
  if (typeof t === 'string') return t;
  if (schema.properties) return 'object';
  if (schema.items) return 'array';
  if (schema.enum && schema.enum.length > 0) return typeof schema.enum[0] === 'number' ? 'number' : 'string';
  return '';
}

/** 解开 $ref（只认根文档里的 definitions / $defs），带深度上限防环 */
export function resolveSchema(schema: JsonSchema | undefined, root: JsonSchema | undefined, depth = 0): JsonSchema {
  if (!schema) return {};
  if (!schema.$ref || depth > MAX_REF_DEPTH) return schema;
  const m = /^#\/(definitions|\$defs)\/(.+)$/.exec(schema.$ref);
  if (!m || !root) return schema;
  const bag = m[1] === 'definitions' ? root.definitions : root.$defs;
  const target = bag?.[decodeURIComponent(m[2])];
  if (!target) return schema;
  const { $ref: _ref, ...rest } = schema;
  return { ...resolveSchema(target, root, depth + 1), ...rest };
}

function ext(schema: JsonSchema, key: string): unknown {
  return (schema as Record<string, unknown>)[key];
}

export function schemaWidgetHint(schema: JsonSchema): string {
  const w = ext(schema, 'x-widget') ?? ext(schema, 'x-ui') ?? ext(schema, 'ui:widget');
  return typeof w === 'string' ? w.toLowerCase() : '';
}

export function enumOptions(schema: JsonSchema): EnumOption[] {
  if (Array.isArray(schema.enum)) {
    const names = (ext(schema, 'x-enum-titles') ?? ext(schema, 'x-enumNames') ?? schema.enumNames) as unknown;
    const labels = Array.isArray(names) ? names : [];
    return schema.enum
      .filter((v): v is string | number | boolean => ['string', 'number', 'boolean'].includes(typeof v))
      .map((v, i) => ({ value: v, label: typeof labels[i] === 'string' ? (labels[i] as string) : String(v) }));
  }
  const alts = schema.oneOf ?? schema.anyOf;
  if (Array.isArray(alts) && alts.length > 0 && alts.every((a) => a && 'const' in a)) {
    return alts
      .filter((a) => ['string', 'number', 'boolean'].includes(typeof a.const))
      .map((a) => ({ value: a.const as string | number | boolean, label: a.title || String(a.const) }));
  }
  return [];
}

/** 一个字段该用什么控件 */
export function fieldWidget(schema: JsonSchema, name = ''): FieldWidget {
  const hint = schemaWidgetHint(schema);
  const format = (schema.format || '').toLowerCase();
  const type = schemaType(schema);

  if (enumOptions(schema).length > 0) {
    if (hint === 'radio' || hint === 'select') return hint;
    return enumOptions(schema).length <= 4 ? 'radio' : 'select';
  }
  if (type === 'object') return 'object';
  if (type === 'array') {
    const items = schema.items || {};
    const itemType = schemaType(items);
    if (itemType === 'object' || items.$ref) return 'list';
    const itemHint = schemaWidgetHint(items) || (items.format || '').toLowerCase();
    if (itemHint === 'image' || hint === 'images') return 'images';
    if (itemType === 'string' || itemType === 'number' || itemType === 'integer') return 'tags';
    return 'unknown';
  }
  if (type === 'boolean') return 'switch';
  if (type === 'number' || type === 'integer') {
    return hint === 'slider' && typeof schema.minimum === 'number' && typeof schema.maximum === 'number' ? 'slider' : 'number';
  }
  if (type === 'string' || type === '') {
    const byHint: Record<string, FieldWidget> = {
      textarea: 'textarea',
      richtext: 'richtext',
      html: 'richtext',
      image: 'image',
      media: 'file',
      file: 'file',
      color: 'color',
      link: 'link',
      'site-link': 'link',
      url: 'link',
      uri: 'link',
      page: 'page',
      date: 'date',
      email: 'email',
      tel: 'tel',
      phone: 'tel',
    };
    if (hint && byHint[hint]) return byHint[hint];
    if (format && byHint[format]) return byHint[format];
    if (name === 'page') return 'page';
    if (typeof schema.maxLength === 'number' && schema.maxLength > 120) return 'textarea';
    return type === 'string' ? 'text' : 'unknown';
  }
  return 'unknown';
}

/** 字段显示顺序：x-order（字符串数组）优先，其余按声明顺序 */
export function orderedKeys(schema: JsonSchema): string[] {
  const props = schema.properties ? Object.keys(schema.properties) : [];
  const order = ext(schema, 'x-order');
  if (!Array.isArray(order)) return props.filter((k) => !isHidden(schema.properties?.[k]));
  const first = order.filter((k): k is string => typeof k === 'string' && props.includes(k));
  const rest = props.filter((k) => !first.includes(k));
  return [...first, ...rest].filter((k) => !isHidden(schema.properties?.[k]));
}

export function isHidden(schema: JsonSchema | undefined): boolean {
  return Boolean(schema && ext(schema, 'x-hidden') === true);
}

export function fieldLabel(schema: JsonSchema, name: string): string {
  return (schema.title || '').trim() || name;
}

export function fieldHelp(schema: JsonSchema): string {
  const h = ext(schema, 'x-help');
  if (typeof h === 'string' && h) return h;
  return (schema.description || '').trim();
}

export function fieldPlaceholder(schema: JsonSchema): string {
  const p = ext(schema, 'x-placeholder');
  return typeof p === 'string' ? p : '';
}

function clone<T>(v: T): T {
  return v === undefined ? v : (JSON.parse(JSON.stringify(v)) as T);
}

/** 字段的缺省值（default > 按类型的空值；object 递归，array 补到 minItems） */
export function defaultValue(schema: JsonSchema | undefined, root?: JsonSchema): unknown {
  const s = resolveSchema(schema, root ?? schema);
  if (s.default !== undefined) return clone(s.default);
  if (s.const !== undefined) return clone(s.const);
  const opts = enumOptions(s);
  const type = schemaType(s);
  if (opts.length > 0) return opts[0].value;
  switch (type) {
    case 'object': {
      const out: Record<string, unknown> = {};
      Object.entries(s.properties || {}).forEach(([k, child]) => {
        out[k] = defaultValue(child, root ?? schema);
      });
      return out;
    }
    case 'array': {
      const n = Math.max(0, s.minItems ?? 0);
      return Array.from({ length: n }, () => defaultValue(s.items, root ?? schema));
    }
    case 'boolean':
      return false;
    case 'number':
    case 'integer':
      return typeof s.minimum === 'number' ? s.minimum : 0;
    case 'string':
      return '';
    default:
      return null;
  }
}

/**
 * 把已有参数补齐到 schema 的形状（缺的字段给缺省值，未知字段原样保留 —— 服务端会拒，前端不偷偷删）。
 */
export function fillDefaults(schema: JsonSchema, value: unknown, root?: JsonSchema): unknown {
  const s = resolveSchema(schema, root ?? schema);
  const type = schemaType(s);
  if (type === 'object') {
    const base = isObj(value) ? { ...value } : {};
    Object.entries(s.properties || {}).forEach(([k, child]) => {
      base[k] = k in base ? fillDefaults(child, base[k], root ?? schema) : defaultValue(child, root ?? schema);
    });
    return base;
  }
  if (type === 'array') {
    if (!Array.isArray(value)) return defaultValue(s, root ?? schema);
    return value.map((item) => fillDefaults(s.items || {}, item, root ?? schema));
  }
  return value === undefined ? defaultValue(s, root ?? schema) : value;
}

/**
 * 链接是否允许（S1-接口 §2.1 format=link，服务端为准）：page:<key>、page:<key>#<区块id>、#<区块id>、http(s)://…、
 * tel:、mailto:。javascript:、data:、//x、/x 裸路径一律不行。
 */
export function isSafeLink(v: string): boolean {
  const s = v.trim();
  if (s === '') return true;
  if (/^https?:\/\/[^\s<>"'\\]+$/i.test(s)) return true;
  if (/^#[a-z0-9][a-z0-9_-]{0,23}$/i.test(s)) return true;
  if (/^page:[a-z][a-z0-9-]{0,31}(#[a-z0-9][a-z0-9_-]{0,23})?$/.test(s)) return true;
  if (/^tel:[0-9+\-() ]{3,30}$/i.test(s)) return true;
  if (/^mailto:[^\s<>"'@]+@[^\s<>"'@]+$/i.test(s)) return true;
  return false;
}

/** 图片 / 文件引用（S1-接口 §2.1 format=image）：asset:<素材id>、lib:<平台素材id>、static:<路径>、https://… */
export function isSafeImage(v: string): boolean {
  const s = v.trim();
  if (s === '') return true;
  if (/^asset:[A-Za-z0-9_-]{1,64}$/.test(s)) return true;
  if (/^lib:[a-z0-9][a-z0-9-]{1,62}$/.test(s)) return true;
  if (/^static:[A-Za-z0-9_\-./]{1,300}$/.test(s) && !s.includes('..')) return true;
  return /^https:\/\/[^\s<>"'\\]+$/i.test(s);
}

/** 站内路径（S1 Formats::sitePath）：/xxx[#锚点]；不带 //、..、引号空白 */
export function isSitePath(v: string): boolean {
  const s = v.trim();
  return s.length <= 500 && /^\/[A-Za-z0-9_\-/.%]*(#[A-Za-z0-9_-]{1,64})?$/.test(s) && !s.startsWith('//') && !s.includes('..');
}

/** format = site-link（S2 区块，FD7 对齐 S1 Formats::check）：link 的全部写法 + 站内路径 /xxx + asset:<id>（下载文件） */
export function isSafeSiteLink(v: string): boolean {
  const s = v.trim();
  return isSafeLink(s) || isSitePath(s) || /^asset:[1-9][0-9]{0,17}$/.test(s);
}

/** format = media（S2 区块，对齐 S1）：图片的全部写法 + 站内路径 + static:…mp4/webm */
export function isSafeMedia(v: string): boolean {
  const s = v.trim();
  if (s.startsWith('lib:')) return false; // 平台素材只有图片，视频 / 文件参数不认
  if (isSafeImage(s) || isSitePath(s)) return true;
  return /^static:(themes|sections)\/[a-z0-9][a-z0-9_-]{0,40}\/[A-Za-z0-9_\-/]{1,160}\.(mp4|webm)$/.test(s) && !s.includes('/.');
}

export function isColor(v: string): boolean {
  return /^#([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i.test(v.trim());
}

function charLen(s: string): number {
  return Array.from(s).length;
}

/** 富文本去标签后的纯文本长度（maxLength 对富文本按可见字数算） */
export function plainTextLength(html: string): number {
  return charLen(html.replace(/<[^>]*>/g, '').replace(/&[a-z#0-9]+;/gi, ' '));
}

/** 前端预校验（服务端 H7 校验器为准；这里只为了在保存前把明显错误标在字段上） */
export function validateValue(schema: JsonSchema, value: unknown, path = '', root?: JsonSchema, name = ''): FieldError[] {
  const s = resolveSchema(schema, root ?? schema);
  const r = root ?? schema;
  const errors: FieldError[] = [];
  const label = fieldLabel(s, name || path || '参数');
  const type = schemaType(s);
  const widget = fieldWidget(s, name);
  const push = (message: string) => errors.push({ path, message });

  if (value === null || value === undefined || value === '') {
    return errors;
  }
  const opts = enumOptions(s);
  if (opts.length > 0 && !opts.some((o) => o.value === value)) {
    push(`${label}：不是可选值`);
    return errors;
  }
  if (type === 'object') {
    if (!isObj(value)) return [{ path, message: `${label}：格式不对` }];
    (s.required || []).forEach((k) => {
      const v = value[k];
      if (v === undefined || v === null || v === '' || (Array.isArray(v) && v.length === 0)) {
        const child = resolveSchema(s.properties?.[k], r);
        errors.push({ path: path ? `${path}.${k}` : k, message: `${fieldLabel(child, k)}：必填` });
      }
    });
    Object.entries(s.properties || {}).forEach(([k, child]) => {
      errors.push(...validateValue(child, value[k], path ? `${path}.${k}` : k, r, k));
    });
    return errors;
  }
  if (type === 'array') {
    if (!Array.isArray(value)) return [{ path, message: `${label}：格式不对` }];
    if (typeof s.minItems === 'number' && value.length < s.minItems) push(`${label}：至少 ${s.minItems} 项`);
    if (typeof s.maxItems === 'number' && value.length > s.maxItems) push(`${label}：最多 ${s.maxItems} 项`);
    value.forEach((item, i) => errors.push(...validateValue(s.items || {}, item, `${path}.${i}`, r, name)));
    return errors;
  }
  if (type === 'string') {
    if (typeof value !== 'string') return [{ path, message: `${label}：应为文字` }];
    const len = widget === 'richtext' ? plainTextLength(value) : charLen(value);
    if (typeof s.maxLength === 'number' && len > s.maxLength) push(`${label}：最多 ${s.maxLength} 字（现在 ${len}）`);
    if (typeof s.minLength === 'number' && len < s.minLength) push(`${label}：至少 ${s.minLength} 字`);
    const fmt = (schemaWidgetHint(s) || s.format || '').toLowerCase();
    if (widget === 'link' && fmt === 'site-link') {
      if (!isSafeSiteLink(value)) push(`${label}：只能填 http(s) 链接、站内页面、/开头的站内路径或已上传的文件`);
    } else if (widget === 'link' && !isSafeLink(value)) push(`${label}：只能填 http(s) 链接或站内页面`);
    if (widget === 'file' && fmt === 'media') {
      if (!isSafeMedia(value)) push(`${label}：地址不对，请重新上传`);
    } else if ((widget === 'image' || widget === 'file') && !isSafeImage(value)) push(`${label}：地址不对，请重新上传`);
    if (widget === 'color' && !isColor(value)) push(`${label}：颜色格式应为 #RRGGBB`);
    if (widget === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) push(`${label}：邮箱格式不对`);
    if (widget === 'richtext' && /<\s*(script|iframe|object|embed|style)\b|\son\w+\s*=|javascript:/i.test(value)) {
      push(`${label}：不能包含脚本或内嵌页面`);
    }
    if (s.pattern) {
      try {
        if (!new RegExp(s.pattern).test(value)) push(`${label}：格式不对`);
      } catch {
        // schema 里的正则写坏了：交给服务端
      }
    }
    return errors;
  }
  if (type === 'number' || type === 'integer') {
    if (typeof value !== 'number' || Number.isNaN(value)) return [{ path, message: `${label}：应为数字` }];
    if (type === 'integer' && !Number.isInteger(value)) push(`${label}：应为整数`);
    if (typeof s.minimum === 'number' && value < s.minimum) push(`${label}：不能小于 ${s.minimum}`);
    if (typeof s.maximum === 'number' && value > s.maximum) push(`${label}：不能大于 ${s.maximum}`);
    return errors;
  }
  if (type === 'boolean' && typeof value !== 'boolean') push(`${label}：应为是 / 否`);
  return errors;
}

/** 数组项卡片的标题：取第一个非空的 title/name/text/label/year 字段 */
export function itemSummary(item: unknown, index: number): string {
  if (isObj(item)) {
    for (const k of ['title', 'name', 'text', 'label', 'year', 'number', 'value']) {
      const v = item[k];
      if ((typeof v === 'string' && v.trim()) || typeof v === 'number') {
        const s = String(v).replace(/<[^>]*>/g, '').trim();
        return s.length > 24 ? `${s.slice(0, 24)}…` : s;
      }
    }
  }
  if (typeof item === 'string' && item.trim()) return item.length > 24 ? `${item.slice(0, 24)}…` : item;
  return `第 ${index + 1} 项`;
}

/** 两份参数里有哪些「文字」变了（AI 改写确认框用） */
export function textChanges(before: unknown, after: unknown, path = ''): { path: string; before: string; after: string }[] {
  const out: { path: string; before: string; after: string }[] = [];
  if (typeof after === 'string') {
    const b = typeof before === 'string' ? before : '';
    if (b !== after) out.push({ path, before: b, after });
    return out;
  }
  if (Array.isArray(after)) {
    after.forEach((v, i) => out.push(...textChanges(Array.isArray(before) ? before[i] : undefined, v, `${path}.${i}`)));
    return out;
  }
  if (isObj(after)) {
    Object.entries(after).forEach(([k, v]) =>
      out.push(...textChanges(isObj(before) ? before[k] : undefined, v, path ? `${path}.${k}` : k)),
    );
  }
  return out;
}
