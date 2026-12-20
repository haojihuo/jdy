import { describe, expect, it } from 'vitest';
import type { FieldSchema } from '../types/schema';
import { buildCanvasRevisionKeyFromFlatFields } from '../utils/canvas-fields-revision';
import { resolveDroppedSingletonRejection } from '../utils/field-placement-rules';

function makeField(init: { id: string; type: string }): FieldSchema {
  return {
    id: init.id,
    label: init.id,
    type: init.type,
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {},
    children: [],
  } as unknown as FieldSchema;
}

function revisionKeyOf(fields: FieldSchema[]): string {
  return buildCanvasRevisionKeyFromFlatFields(
    fields.map((field) => ({
      id: field.id,
      label: field.label,
      type: field.type,
      parentId: null,
      required: field.required,
      layoutSpan: field.span,
      layoutSpanCustomized: field.spanCustomized,
      code: field.id,
    })),
  );
}

/** 复刻 DesignerCanvasShell 的 @add 处理：先按单例规则判定，超限则从本地列表撤回并回传父级 */
function handleRootCanvasAdd(
  localFields: FieldSchema[],
  newIndex?: number,
): { localFields: FieldSchema[]; emittedFields: FieldSchema[]; warning: string | null } {
  const rejection = resolveDroppedSingletonRejection(localFields, newIndex);
  if (rejection) {
    const next = localFields.filter((field) => field.id !== rejection.fieldId);
    return { localFields: next, emittedFields: [...next], warning: rejection.message };
  }
  return { localFields, emittedFields: [...localFields], warning: null };
}

const SERIAL_MESSAGE = '每个表单最多只能添加一个流水号';

describe('根画布落位的流水号限制', () => {
  it('第二个流水号落位后从本地列表撤回，回传父级的列表也不含它', () => {
    // 拖拽是先落位再回调，故进入处理函数时本地列表已经有两个流水号
    const dropped = handleRootCanvasAdd(
      [
        makeField({ id: 'f_serial', type: 'serial_number' }),
        makeField({ id: 'f_serial_dropped', type: 'serial_number' }),
      ],
      1,
    );

    expect(dropped.localFields.map((field) => field.id)).toEqual(['f_serial']);
    expect(dropped.emittedFields.map((field) => field.id)).toEqual(['f_serial']);
    expect(dropped.warning).toBe(SERIAL_MESSAGE);
  });

  it('唯一一个流水号落位时原样放行', () => {
    const dropped = handleRootCanvasAdd(
      [
        makeField({ id: 'f_text', type: 'input_text' }),
        makeField({ id: 'f_serial_dropped', type: 'serial_number' }),
      ],
      1,
    );

    expect(dropped.localFields.map((field) => field.id)).toEqual(['f_text', 'f_serial_dropped']);
    expect(dropped.warning).toBeNull();
  });

  it('撤回必须作用在本地列表：加一个又删一个后 revision key 与落位前完全相同', () => {
    // 画布靠 props 的 revision key 变化才会把本地列表重新同步；
    // 只在父级 state.fields 上删除时 key 回到原值，watch 不触发，本地列表会永久多留一个字段
    const before = [makeField({ id: 'f_serial', type: 'serial_number' })];
    const afterParentSideRemoval = [makeField({ id: 'f_serial', type: 'serial_number' })];

    expect(revisionKeyOf(afterParentSideRemoval)).toBe(revisionKeyOf(before));
  });
});
