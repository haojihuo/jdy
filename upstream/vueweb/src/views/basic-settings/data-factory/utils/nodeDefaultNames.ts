/**
 * 节点默认显示名（名称为空时回显/保存回退）。
 * `union` 为画布「合并」节点类型；`append` 为兼容别名。
 */
export const NODE_DEFAULT_NAME_MAP: Record<string, string> = {
  input: '输入',
  join: '关联',
  multi_join: '多表联查',
  union: '合并',
  append: '合并',
  aggregate: '分组',
  clean: '清洗',
  output: '输出',
  field: '列设置',
  filter: '清洗',
  /** 行级筛选（画布类型 row_filter；与 filter「清洗」区分） */
  row_filter: '筛选',
  dedupe: '去重',
  deduplicate: '去重',
  sort: '排序',
};

export function getDefaultNodeName(type: string): string {
  const k = String(type ?? '').trim();
  return NODE_DEFAULT_NAME_MAP[k] || '未命名节点';
}
