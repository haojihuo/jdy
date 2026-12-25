/** 审批人保存时只发改过的字段：没动过的旧值发回去，会把别人刚改的、系统刚回写的盖掉 */
export interface EditPayload {
  root_values: Record<string, unknown>;
  subform_values: Record<string, Array<Record<string, unknown>>>;
}

/** 控件挂载时会把「没有」补成空字符串或空数组，这几种算同一个值；0 和 false 不是空 */
function comparable(value: unknown): unknown {
  if (value === undefined || value === null || value === '') return null;
  if (Array.isArray(value)) return value.length ? value.map(comparable) : null;
  if (typeof value !== 'object') return value;
  // 日期对象：和存成文字的样子比
  if (value instanceof Date) return value.toJSON();
  const entries = Object.entries(value)
    .map(([key, item]) => [key, comparable(item)] as const)
    .filter(([, item]) => item !== null)
    .sort(([a], [b]) => (a < b ? -1 : 1));
  return entries.length ? Object.fromEntries(entries) : null;
}

function sameValue(a: unknown, b: unknown): boolean {
  return JSON.stringify(comparable(a)) === JSON.stringify(comparable(b));
}

/** 明细按行比：多一行空行也是改动 */
function sameRows(a: unknown, b: unknown): boolean {
  const before = Array.isArray(a) ? a : [];
  const after = Array.isArray(b) ? b : [];
  return before.length === after.length && before.every((row, i) => sameValue(row, after[i]));
}

/** 改动前后的载荷比一比：主表只留改过的字段（清空也算），明细改过才留整张；一处没改返回 null */
export function pickChangedPayload(before: EditPayload | null, after: EditPayload): EditPayload | null {
  if (!before) return after;
  const root = Object.entries(after.root_values).filter(
    ([code, value]) => !sameValue(before.root_values[code], value),
  );
  const subforms = Object.entries(after.subform_values).filter(
    ([id, rows]) => !sameRows(before.subform_values[id], rows),
  );
  if (!root.length && !subforms.length) return null;
  return { root_values: Object.fromEntries(root), subform_values: Object.fromEntries(subforms) };
}

/** 改过的字段在打开时是什么值，原样带给服务端逐个比：别人先改过同一个字段就拦下，不会盖掉 */
export function pickBaseValues(loaded: EditPayload | null, changed: EditPayload) {
  if (!loaded) return {};
  const pick = <T>(from: Record<string, T>, keys: string[]) =>
    Object.fromEntries(keys.map((key) => [key, from[key] ?? null]));
  return {
    base_values: pick(loaded.root_values, Object.keys(changed.root_values)),
    base_subform_values: pick(loaded.subform_values, Object.keys(changed.subform_values)),
  };
}

/** 记下打开时接口给的值。存一份副本：表单和它共用同一个数组的话，填表时会把它也改掉 */
export function keepLoaded(root: unknown, subforms: unknown): EditPayload {
  return JSON.parse(JSON.stringify({ root_values: root ?? {}, subform_values: subforms ?? {} })) as EditPayload;
}

/**
 * 存成功以后：只更新刚发出去的字段，返回里有它的值就用返回的，没有就用发出去的。
 * 其余字段不能拿返回的值顶上：那可能是别人刚改的，页面上还是旧的，顶上了下次就拦不住了。
 */
export function advanceLoaded(
  loaded: EditPayload | null,
  sent: EditPayload,
  saved?: Partial<EditPayload> | null,
): EditPayload {
  const take = <T>(from: Record<string, T>, back?: Record<string, T>) =>
    Object.fromEntries(Object.entries(from).map(([key, value]) => [key, back && key in back ? back[key] : value]));
  return keepLoaded(
    { ...loaded?.root_values, ...take(sent.root_values, saved?.root_values) },
    { ...loaded?.subform_values, ...take(sent.subform_values, saved?.subform_values) },
  );
}
