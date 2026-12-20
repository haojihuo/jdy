export interface CanvasFieldRevisionInput {
  id: string;
  label: string;
  type?: string;
  parentId?: string | null;
  component?: string;
  schemaFieldId?: string;
  schemaFieldCode?: string;
  required?: boolean;
  span?: string;
  spanCustomized?: boolean;
  children?: CanvasFieldRevisionInput[];
  specialSettings?: Record<string, unknown>;
}

export interface FlatFieldRevisionSource {
  id: string;
  label: string;
  type?: string;
  parentId?: string | null;
  required?: boolean;
  layoutSpan?: string;
  layoutSpanCustomized?: boolean;
  code?: string;
}

function readOptionsLength(specialSettings?: Record<string, unknown>): number {
  const options = specialSettings?.options;
  return Array.isArray(options) ? options.length : 0;
}

function buildFieldRevisionToken(field: CanvasFieldRevisionInput): string {
  const children = field.children ?? [];
  const childrenKey = children.length ? `{${children.map(buildFieldRevisionToken).join(',')}}` : '';
  const placeholder = String(field.specialSettings?.placeholder ?? '');
  const optionsLen = readOptionsLength(field.specialSettings);
  return [
    field.id,
    field.label,
    field.type ?? '',
    field.parentId ?? '',
    field.component ?? '',
    field.schemaFieldId ?? '',
    field.schemaFieldCode ?? '',
    field.required ? 1 : 0,
    field.span ?? '',
    field.spanCustomized ? 1 : 0,
    placeholder,
    optionsLen,
    children.length,
    childrenKey,
  ].join(':');
}

/** 将扁平 fieldSchema（含 parentId）还原为树，供 revision 正确感知子表 children 变化 */
export function buildRevisionTreeFromFlatFields(
  fieldSchema: FlatFieldRevisionSource[],
): CanvasFieldRevisionInput[] {
  const map = new Map<string, CanvasFieldRevisionInput>();
  fieldSchema.forEach((field) => {
    map.set(field.id, {
      id: field.id,
      label: field.label,
      type: field.type,
      parentId: field.parentId ?? null,
      component: field.type,
      schemaFieldId: field.id,
      schemaFieldCode: field.code || field.id,
      required: field.required,
      span: field.layoutSpan,
      spanCustomized: field.layoutSpanCustomized,
      children: [],
    });
  });

  const roots: CanvasFieldRevisionInput[] = [];
  fieldSchema.forEach((field) => {
    const node = map.get(field.id);
    if (!node) return;
    if (field.parentId && map.has(field.parentId)) {
      map.get(field.parentId)?.children?.push(node);
      return;
    }
    roots.push(node);
  });
  return roots;
}

/** 用于检测画布字段内容变更（含 parentId、子表 children、顺序） */
export function buildCanvasFieldsRevisionKey(fields: CanvasFieldRevisionInput[]): string {
  return fields.map(buildFieldRevisionToken).join('|');
}

export function buildCanvasRevisionKeyFromFlatFields(
  fieldSchema: FlatFieldRevisionSource[],
): string {
  return buildCanvasFieldsRevisionKey(buildRevisionTreeFromFlatFields(fieldSchema));
}

export function buildCanvasSyncResult(
  hasWorkspaceFields: boolean,
  synced: boolean,
): { canvasSynced: boolean; syncFailed: boolean } {
  if (!hasWorkspaceFields) {
    return { canvasSynced: false, syncFailed: false };
  }
  if (synced) {
    return { canvasSynced: true, syncFailed: false };
  }
  return { canvasSynced: false, syncFailed: true };
}
