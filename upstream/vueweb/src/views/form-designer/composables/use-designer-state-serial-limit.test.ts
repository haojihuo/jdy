import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { FieldCatalogItem, FieldSchema } from '../types/schema';
import { useDesignerState } from './use-designer-state';

// ElMessage 依赖 document，SSR 测试环境里只需要断言被调用
vi.mock('element-plus', () => ({
  ElMessage: { warning: vi.fn(), error: vi.fn() },
}));

const { ElMessage } = await import('element-plus');

const { state, appendFromPalette, copyWidget, onRootCanvasAdd, resetDesignerState } =
  useDesignerState();

function makeField(init: { id: string; type: string; children?: FieldSchema[] }): FieldSchema {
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
    children: init.children ?? [],
  } as unknown as FieldSchema;
}

const serialPaletteItem = {
  label: '流水号',
  type: 'serial_number',
  span: '1/3',
} as unknown as FieldCatalogItem;

const SERIAL_MESSAGE = '每个表单最多只能添加一个流水号';

function countSerialFields(): number {
  return state.fields.filter((item) => item.type === 'serial_number').length;
}

describe('流水号全表单唯一限制', () => {
  beforeEach(() => {
    resetDesignerState();
    vi.mocked(ElMessage.warning).mockClear();
  });

  it('表单里没有流水号时，面板点击可以添加', () => {
    appendFromPalette(serialPaletteItem);

    expect(countSerialFields()).toBe(1);
    expect(ElMessage.warning).not.toHaveBeenCalled();
  });

  it('已有流水号时，面板点击被拒绝并提示', () => {
    state.fields = [makeField({ id: 'f_serial', type: 'serial_number' })];

    appendFromPalette(serialPaletteItem);

    expect(countSerialFields()).toBe(1);
    expect(ElMessage.warning).toHaveBeenCalledWith(SERIAL_MESSAGE);
  });

  // 拖拽落位的拦截由 DesignerCanvasShell 负责（见 designer-canvas-shell-drop-limit.test.ts），
  // 这里只确认落位回调仍旧只做选中，不会反过来删父级列表
  it('拖拽落位后只选中新字段，不改动列表', () => {
    state.fields = [
      makeField({ id: 'f_text', type: 'input_text' }),
      makeField({ id: 'f_serial_dropped', type: 'serial_number' }),
    ];

    onRootCanvasAdd({ newIndex: 1 });

    expect(state.fields.map((item) => item.id)).toEqual(['f_text', 'f_serial_dropped']);
    expect(ElMessage.warning).not.toHaveBeenCalled();
  });

  it('复制已有流水号被拒绝', () => {
    state.fields = [makeField({ id: 'f_serial', type: 'serial_number' })];

    copyWidget('f_serial');

    expect(countSerialFields()).toBe(1);
    expect(ElMessage.warning).toHaveBeenCalledWith(SERIAL_MESSAGE);
  });

  it('复制内含流水号的标签页容器被拒绝', () => {
    state.fields = [
      makeField({
        id: 'f_tabs',
        type: 'tabs',
        children: [makeField({ id: 'f_serial', type: 'serial_number' })],
      }),
    ];

    copyWidget('f_tabs');

    expect(state.fields).toHaveLength(1);
    expect(ElMessage.warning).toHaveBeenCalledWith(SERIAL_MESSAGE);
  });

  it('复制普通字段不受影响', () => {
    state.fields = [makeField({ id: 'f_text', type: 'input_text' })];

    copyWidget('f_text');

    expect(state.fields).toHaveLength(2);
    expect(ElMessage.warning).not.toHaveBeenCalled();
  });
});
