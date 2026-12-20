export type DisplayPathPreviewColumn = {
  key: string;
  label: string;
};

export type DisplayPathPreviewGroup =
  | { kind: 'root'; column: DisplayPathPreviewColumn }
  | { kind: 'subform'; label: string; columns: DisplayPathPreviewColumn[] };

/** 将 display_path 列表分组，供选择数据组件「显示在表单中」预览与子表表头使用 */
export function buildPreviewGroupsFromDisplayPaths(paths: string[]): DisplayPathPreviewGroup[] {
  const groups: DisplayPathPreviewGroup[] = [];

  for (const path of paths) {
    const trimmed = path.trim();
    if (trimmed) {
      const dotIndex = trimmed.indexOf('.');
      if (dotIndex === -1) {
        groups.push({
          kind: 'root',
          column: { key: trimmed, label: trimmed },
        });
      } else {
        const subformLabel = trimmed.slice(0, dotIndex);
        const childLabel = trimmed.slice(dotIndex + 1);
        const last = groups[groups.length - 1];
        const column: DisplayPathPreviewColumn = { key: trimmed, label: childLabel || trimmed };

        if (last?.kind === 'subform' && last.label === subformLabel) {
          last.columns.push(column);
        } else {
          groups.push({
            kind: 'subform',
            label: subformLabel,
            columns: [column],
          });
        }
      }
    }
  }

  return groups;
}

export function flattenDisplayPathGroups(
  groups: DisplayPathPreviewGroup[],
): DisplayPathPreviewColumn[] {
  const cols: DisplayPathPreviewColumn[] = [];
  for (const group of groups) {
    if (group.kind === 'root') cols.push(group.column);
    else cols.push(...group.columns);
  }
  return cols;
}

/** 读取「显示在表单中」配置的 display_path 列表 */
export function readSelectDataDisplayPaths(
  specialSettings: Record<string, unknown> | undefined,
): string[] {
  const raw = specialSettings?.formDisplayFields;
  if (!Array.isArray(raw)) return [];
  return raw.map((item) => String(item ?? '').trim()).filter((item) => item !== '');
}

export type SelectDataSubformDisplayColumn = {
  /** 子表内唯一列 key：字段 id + display_path */
  key: string;
  label: string;
  path: string;
};

/**
 * 选择数据放在子表内时，每个展示字段占子表一列（表头即展示字段名）。
 * 未配置展示字段时返回空数组，调用方按普通单列渲染。
 */
export function buildSelectDataSubformDisplayColumns(
  fieldId: string,
  specialSettings: Record<string, unknown> | undefined,
): SelectDataSubformDisplayColumn[] {
  const paths = readSelectDataDisplayPaths(specialSettings);
  if (!paths.length) return [];
  return flattenDisplayPathGroups(buildPreviewGroupsFromDisplayPaths(paths)).map((column) => ({
    key: `${fieldId}::${column.key}`,
    label: column.label,
    path: column.key,
  }));
}

/** 单条 storedValue 上的 displaySnapshot */
export function normalizeSelectDataDisplaySnapshot(value: unknown): Record<string, unknown> | null {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return null;
  const obj = value as Record<string, unknown>;
  if (obj.displaySnapshot && typeof obj.displaySnapshot === 'object') {
    return obj.displaySnapshot as Record<string, unknown>;
  }
  if (obj.snapshot && typeof obj.snapshot === 'object') {
    return obj.snapshot as Record<string, unknown>;
  }
  if (obj.mongoInstanceId) {
    return obj.displaySnapshot && typeof obj.displaySnapshot === 'object'
      ? (obj.displaySnapshot as Record<string, unknown>)
      : null;
  }
  return obj;
}

/** 子表行等场景取到的是序列化后的字符串，先还原再取展示字段 */
function parseSelectDataDisplayValue(modelValue: unknown): unknown {
  if (typeof modelValue !== 'string') return modelValue;
  const text = modelValue.trim();
  if (!text.startsWith('{') && !text.startsWith('[')) return null;
  try {
    return JSON.parse(text);
  } catch {
    return null;
  }
}

/** 从 model 值收集全部 displaySnapshot（单选 1 条，多选多条） */
export function collectSelectDataDisplaySnapshots(modelValue: unknown): Record<string, unknown>[] {
  const parsed = parseSelectDataDisplayValue(modelValue);
  if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) return [];
  const obj = parsed as Record<string, unknown>;
  if (obj.multiple === true && Array.isArray(obj.items)) {
    return obj.items
      .map((item) => normalizeSelectDataDisplaySnapshot(item))
      .filter((snap): snap is Record<string, unknown> => snap !== null);
  }
  const single = normalizeSelectDataDisplaySnapshot(parsed);
  return single ? [single] : [];
}

export function hasSelectDataDisplaySelection(modelValue: unknown): boolean {
  return collectSelectDataDisplaySnapshots(modelValue).length > 0;
}

export function resolveSelectDataEmptyText(
  specialSettings: Record<string, unknown> | undefined,
  fallback = '暂无内容',
): string {
  const placeholder = String(specialSettings?.placeholder ?? '').trim();
  return placeholder || fallback;
}

const MULTI_DISPLAY_SEPARATOR = '、';

/** 根字段：多选时将各条 snapshot 同路径值用顿号拼接 */
export function formatSelectDataPathDisplayText(
  snapshots: Record<string, unknown>[],
  path: string,
  emptyText: string,
): string {
  if (!snapshots.length) return emptyText;
  const texts = snapshots
    .map((snap) => {
      const raw = snap[path];
      if (raw === null || raw === undefined || raw === '') return '';
      if (Array.isArray(raw)) return raw.length ? String(raw[0]) : '';
      return String(raw);
    })
    .filter((text) => text !== '');
  return texts.length ? texts.join(MULTI_DISPLAY_SEPARATOR) : emptyText;
}

/** 子表展示：多选时合并各条 snapshot 的子表行 */
export function collectSelectDataSubformDisplayRows(
  snapshots: Record<string, unknown>[],
  group: Extract<DisplayPathPreviewGroup, { kind: 'subform' }>,
  emptyText: string,
): string[][] {
  const allRows: string[][] = [];
  for (const snapshot of snapshots) {
    const subformVal = snapshot[group.label];
    if (Array.isArray(subformVal) && subformVal.length) {
      for (const row of subformVal) {
        if (!row || typeof row !== 'object' || Array.isArray(row)) {
          allRows.push(group.columns.map(() => emptyText));
        } else {
          const record = row as Record<string, unknown>;
          allRows.push(
            group.columns.map((col) => {
              const childKey = col.key.includes('.')
                ? col.key.slice(col.key.indexOf('.') + 1)
                : col.label;
              const raw = record[childKey] ?? record[col.label];
              if (raw === null || raw === undefined || raw === '') return emptyText;
              return String(raw);
            }),
          );
        }
      }
    }
  }
  if (!allRows.length) return [group.columns.map(() => emptyText)];
  return allRows;
}

/**
 * 子表内单个展示字段列的单元格文本。
 * 主表路径直接取值；源表子表路径把多行值合并到一格，避免撑破子表行高。
 */
export function formatSelectDataSubformCellText(
  modelValue: unknown,
  path: string,
  emptyText: string,
): string {
  const snapshots = collectSelectDataDisplaySnapshots(modelValue);
  if (!snapshots.length) return emptyText;

  const dotIndex = path.indexOf('.');
  if (dotIndex === -1) return formatSelectDataPathDisplayText(snapshots, path, emptyText);

  const rows = collectSelectDataSubformDisplayRows(
    snapshots,
    {
      kind: 'subform',
      label: path.slice(0, dotIndex),
      columns: [{ key: path, label: path.slice(dotIndex + 1) || path }],
    },
    emptyText,
  );
  const texts = rows.map((row) => row[0] ?? '').filter((text) => text !== '' && text !== emptyText);
  return texts.length ? texts.join(MULTI_DISPLAY_SEPARATOR) : emptyText;
}
