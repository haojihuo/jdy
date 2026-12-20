/**
 * 平台模板缺字段：区分可一键补（简单）vs 需设计器手动（复杂/冲突）
 */
import type { FieldType, PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { FIELD_TYPE_LABEL_MAP } from '@/views/form-designer/types/schema';
import type { BoundFieldRef } from './field-mismatch';

/** L2 可自动创建的简单类型（默认配置即可） */
export const SIMPLE_FIELD_TYPES = new Set<FieldType>([
  'input_text',
  'textarea',
  'number',
  'date_time',
  'date_range',
  'select',
  'multi_select',
  'radio',
  'checkbox',
  'subform',
]);

const MANUAL_REASON: Partial<Record<FieldType, string>> = {
  serial_number: '流水号需在设计器配置编号规则，不能自动生成',
  member_picker: '成员字段涉及组织范围，请在设计器手动添加',
  member_multi: '成员多选需在设计器配置，请手动添加',
  department_picker: '部门字段涉及组织范围，请在设计器手动添加',
  department_multi: '部门多选需在设计器配置，请手动添加',
  select_data: '选择数据需配置数据源与映射，请在设计器处理',
  query: '查询/关联字段需配置条件与数据源，请在设计器处理',
  attachment: '附件字段存储配置较多，请在设计器手动添加',
  image_upload: '图片字段展示配置较多，请在设计器手动添加',
  rich_text: '富文本配置复杂，请在设计器手动添加',
  divider: '分割线一般为布局控件，请在设计器按需添加',
  tabs: '多标签页结构复杂，请在设计器手动配置',
};

export interface AddableFieldItem {
  /** 勾选/写入用唯一键 */
  key: string;
  kind: 'main' | 'subform' | 'child';
  fieldCode: string;
  fieldLabel: string;
  fieldType: FieldType;
  typeLabel: string;
  /** 子表列所属子表 code/id */
  subformFieldId?: string;
  subformLabel?: string;
  display: string;
  checked: boolean;
}

export interface ManualFieldItem {
  key: string;
  display: string;
  fieldCode: string;
  fieldType?: string;
  reason: string;
}

export interface ClassifyAddableResult {
  addable: AddableFieldItem[];
  manual: ManualFieldItem[];
}

function asFieldType(raw?: string): FieldType | null {
  const t = String(raw || '').trim() as FieldType;
  if (!t) return null;
  if (t in FIELD_TYPE_LABEL_MAP) return t;
  return null;
}

function findMainByCode(
  fields: PersistedFieldSchema[],
  code: string,
): PersistedFieldSchema | undefined {
  return fields.find((f) => !f.parentId && (f.code === code || f.id === code));
}

function findSubformParent(
  fields: PersistedFieldSchema[],
  subformFieldId: string,
): PersistedFieldSchema | undefined {
  return fields.find(
    (f) =>
      !f.parentId && f.type === 'subform' && (f.id === subformFieldId || f.code === subformFieldId),
  );
}

function findChild(
  fields: PersistedFieldSchema[],
  parent: PersistedFieldSchema,
  code: string,
): PersistedFieldSchema | undefined {
  return fields.find((f) => f.parentId === parent.id && (f.code === code || f.id === code));
}

function typeLabelOf(type: FieldType): string {
  return FIELD_TYPE_LABEL_MAP[type] || type;
}

/**
 * 将缺失绑定分类为可补 / 需手动。
 * - 未标注类型：按单行文本（简单）处理，便于打通预览
 * - 同 code 已存在但类型不同：冲突，不覆盖
 * - 缺子表列且无子表容器：先给出「子表」可选项
 */
export function classifyAddableFields(
  missing: BoundFieldRef[],
  fields: PersistedFieldSchema[],
  opts?: { subformLabels?: Record<string, string> },
): ClassifyAddableResult {
  const addable: AddableFieldItem[] = [];
  const manual: ManualFieldItem[] = [];
  const addableKeys = new Set<string>();
  const manualKeys = new Set<string>();

  const pushAddable = (item: AddableFieldItem) => {
    if (addableKeys.has(item.key)) return;
    addableKeys.add(item.key);
    addable.push(item);
  };
  const pushManual = (item: ManualFieldItem) => {
    if (manualKeys.has(item.key)) return;
    manualKeys.add(item.key);
    manual.push(item);
  };

  // 先登记需要补的子表容器
  const neededSubforms = new Map<string, { label: string }>();
  for (const ref of missing) {
    if (!ref.subformFieldId) continue;
    const parent = findSubformParent(fields, ref.subformFieldId);
    if (parent) continue;
    const conflict = findMainByCode(fields, ref.subformFieldId);
    if (conflict && conflict.type !== 'subform') {
      pushManual({
        key: `conflict-sf:${ref.subformFieldId}`,
        display: ref.subformFieldId,
        fieldCode: ref.subformFieldId,
        fieldType: conflict.type,
        reason: `栏目已有同编码字段「${conflict.label}」（${typeLabelOf(conflict.type)}），与所需子表冲突，请手动处理`,
      });
      continue;
    }
    const label =
      opts?.subformLabels?.[ref.subformFieldId] || ref.display.split('.')[0] || ref.subformFieldId;
    neededSubforms.set(ref.subformFieldId, { label });
  }

  for (const [sfId, info] of neededSubforms) {
    pushAddable({
      key: `sf:${sfId}`,
      kind: 'subform',
      fieldCode: sfId,
      fieldLabel: info.label,
      fieldType: 'subform',
      typeLabel: typeLabelOf('subform'),
      display: `${info.label}（子表）`,
      checked: true,
    });
  }

  for (const ref of missing) {
    const typed = asFieldType(ref.fieldType);
    const intended: FieldType = typed || 'input_text';

    if (ref.subformFieldId) {
      const parent = findSubformParent(fields, ref.subformFieldId);
      const parentConflict = findMainByCode(fields, ref.subformFieldId);
      if (parentConflict && parentConflict.type !== 'subform') {
        // 已记入 manual
        continue;
      }
      if (parent) {
        const existingChild = findChild(fields, parent, ref.fieldCode);
        if (existingChild && existingChild.type !== intended) {
          pushManual({
            key: `conflict:${ref.key}`,
            display: ref.display,
            fieldCode: ref.fieldCode,
            fieldType: existingChild.type,
            reason: `子表内已有同编码「${existingChild.label}」（${typeLabelOf(existingChild.type)}），与模板类型不一致，不覆盖`,
          });
          continue;
        }
      }

      if (!SIMPLE_FIELD_TYPES.has(intended) || intended === 'subform') {
        pushManual({
          key: ref.key,
          display: ref.display,
          fieldCode: ref.fieldCode,
          fieldType: intended,
          reason: MANUAL_REASON[intended] || `类型「${typeLabelOf(intended)}」需在设计器手动配置`,
        });
        continue;
      }

      pushAddable({
        key: ref.key,
        kind: 'child',
        fieldCode: ref.fieldCode,
        fieldLabel: ref.fieldLabel,
        fieldType: intended,
        typeLabel: typeLabelOf(intended),
        subformFieldId: ref.subformFieldId,
        subformLabel:
          opts?.subformLabels?.[ref.subformFieldId] ||
          parent?.label ||
          neededSubforms.get(ref.subformFieldId)?.label,
        display: ref.display,
        checked: true,
      });
      continue;
    }

    // 主表字段
    const existing = findMainByCode(fields, ref.fieldCode);
    if (existing) {
      if (existing.type !== intended) {
        pushManual({
          key: `conflict:${ref.key}`,
          display: ref.display,
          fieldCode: ref.fieldCode,
          fieldType: existing.type,
          reason: `已有同编码「${existing.label}」（${typeLabelOf(existing.type)}），与模板类型不一致，不覆盖`,
        });
      }
      // 同类型已存在则不应出现在 missing；忽略
      continue;
    }

    if (!SIMPLE_FIELD_TYPES.has(intended) || intended === 'subform') {
      pushManual({
        key: ref.key,
        display: ref.display,
        fieldCode: ref.fieldCode,
        fieldType: intended,
        reason: MANUAL_REASON[intended] || `类型「${typeLabelOf(intended)}」需在设计器手动配置`,
      });
      continue;
    }

    pushAddable({
      key: ref.key,
      kind: 'main',
      fieldCode: ref.fieldCode,
      fieldLabel: ref.fieldLabel,
      fieldType: intended,
      typeLabel: typeLabelOf(intended),
      display: ref.display,
      checked: true,
    });
  }

  // 子表列依赖未勾选的子表时，仍保留在列表；写入阶段会校验父表
  return { addable, manual };
}

export function collectSubformLabelsFromTemplate(
  tables: Array<{ subformFieldId?: string; subformLabel?: string }>,
): Record<string, string> {
  const map: Record<string, string> = {};
  for (const t of tables) {
    if (t.subformFieldId && t.subformLabel) map[t.subformFieldId] = t.subformLabel;
  }
  return map;
}
