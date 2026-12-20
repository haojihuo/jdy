import { describe, expect, it } from 'vitest';
import {
  SUBFORM_SELECT_DATA_TRIGGER_WIDTH_PX,
  subformColumnWidthPx,
  subformColumnWidthPxForField,
  subformSelectDataDisplayColumnWidthPx,
} from './subform-column-width';

describe('subformColumnWidthPxForField', () => {
  it('普通字段沿用预设宽度', () => {
    expect(subformColumnWidthPxForField({ id: 'f1', type: 'input_text' })).toBe(
      subformColumnWidthPx('standard'),
    );
    expect(
      subformColumnWidthPxForField({ id: 'f1', type: 'input_text', subformWidth: 'half' }),
    ).toBe(subformColumnWidthPx('half'));
  });

  it('选择数据未配置展示字段时沿用预设宽度', () => {
    expect(
      subformColumnWidthPxForField({
        id: 'sd1',
        type: 'select_data',
        subformWidth: 'standard',
        specialSettings: { formDisplayFields: [] },
      }),
    ).toBe(subformColumnWidthPx('standard'));
  });

  it('选择数据整列宽度等于各展示列之和加按钮宽度', () => {
    const width = subformColumnWidthPxForField({
      id: 'sd1',
      type: 'select_data',
      subformWidth: 'standard',
      specialSettings: { formDisplayFields: ['商品名称', '产品编码'] },
    });

    expect(width).toBe(subformColumnWidthPx('standard') * 2 + SUBFORM_SELECT_DATA_TRIGGER_WIDTH_PX);
  });

  it('空白展示字段不计入列数', () => {
    const width = subformColumnWidthPxForField({
      id: 'sd1',
      type: 'select_data',
      subformWidth: 'standard',
      specialSettings: { formDisplayFields: ['商品名称', '   '] },
    });

    expect(width).toBe(subformColumnWidthPx('standard') + SUBFORM_SELECT_DATA_TRIGGER_WIDTH_PX);
  });
});

describe('subformSelectDataDisplayColumnWidthPx', () => {
  it('首列额外留出触发按钮宽度，其余列为预设宽度', () => {
    const field = { id: 'sd1', type: 'select_data', subformWidth: 'standard' };

    expect(subformSelectDataDisplayColumnWidthPx(field, true)).toBe(
      subformColumnWidthPx('standard') + SUBFORM_SELECT_DATA_TRIGGER_WIDTH_PX,
    );
    expect(subformSelectDataDisplayColumnWidthPx(field, false)).toBe(
      subformColumnWidthPx('standard'),
    );
  });
});
