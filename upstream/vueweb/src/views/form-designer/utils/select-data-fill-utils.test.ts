import { describe, expect, it } from 'vitest';
import {
  canFillSourceToTarget,
  getFillTargetFieldOptions,
  isSelectDataFillSourceType,
  mergeSelectDataFillUpdates,
  parseSelectDataFillRules,
  resolveFillTargetFieldType,
  resolveOwnerSubformFieldId,
} from './select-data-fill-utils';

describe('select-data-fill-utils', () => {
  it('rejects layout fields as fill source', () => {
    expect(isSelectDataFillSourceType('divider')).toBe(false);
    expect(isSelectDataFillSourceType('subform')).toBe(false);
    expect(isSelectDataFillSourceType('input_text')).toBe(true);
  });

  it('allows same-type fill mapping', () => {
    expect(canFillSourceToTarget('number', 'number')).toBe(true);
    expect(canFillSourceToTarget('date_time', 'date_time')).toBe(true);
  });

  it('allows text targets to receive scalar sources', () => {
    expect(canFillSourceToTarget('number', 'input_text')).toBe(true);
    expect(canFillSourceToTarget('select', 'input_text')).toBe(true);
  });

  it('allows single-choice types to interchange', () => {
    expect(canFillSourceToTarget('radio', 'select')).toBe(true);
    expect(canFillSourceToTarget('select', 'radio')).toBe(true);
  });

  it('rejects incompatible mappings', () => {
    expect(canFillSourceToTarget('number', 'date_time')).toBe(false);
    expect(canFillSourceToTarget('member_picker', 'number')).toBe(false);
  });

  it('normalizes legacy mapping rules', () => {
    const rules = parseSelectDataFillRules([{ sourceField: '客户名称', targetField: '标题' }]);
    expect(rules).toHaveLength(1);
    expect(rules[0]?.sourceDisplayPath).toBe('客户名称');
    expect(rules[0]?.targetFieldLabel).toBe('标题');
  });

  it('restricts subform source fill targets to subform columns only', () => {
    const allFields = [
      {
        id: 'root1',
        label: '商品名称',
        type: 'input_text',
        children: [],
      },
      {
        id: 'sf1',
        label: '子表单',
        type: 'subform',
        children: [
          { id: 'sf1_qty', label: '数量', type: 'number', children: [] },
          { id: 'sf1_price', label: '价格', type: 'number', children: [] },
        ],
      },
    ] as import('../types/schema').FieldSchema[];

    const rootTargets = getFillTargetFieldOptions({
      allFields,
      excludeFieldId: 'select1',
      sourceType: 'number',
      sourceSubformFieldId: null,
    });
    expect(rootTargets.map((item) => item.id)).toEqual(['root1']);

    const subformTargets = getFillTargetFieldOptions({
      allFields,
      excludeFieldId: 'select1',
      sourceType: 'number',
      sourceSubformFieldId: 'remote_sf',
    });
    expect(subformTargets.map((item) => item.displayLabel)).toEqual(['子表单.数量', '子表单.价格']);
  });

  it('limits fill targets to sibling columns when select data sits inside a subform', () => {
    const allFields = [
      { id: 'root1', label: '商品名称', type: 'input_text', children: [] },
      {
        id: 'sf1',
        label: '子表单',
        type: 'subform',
        children: [
          { id: 'sf1_select', label: '选择数据', type: 'select_data', children: [] },
          { id: 'sf1_code', label: '产品编码', type: 'input_text', children: [] },
          { id: 'sf1_name', label: '产品名称', type: 'input_text', children: [] },
        ],
      },
      {
        id: 'sf2',
        label: '其它子表',
        type: 'subform',
        children: [{ id: 'sf2_code', label: '编码', type: 'input_text', children: [] }],
      },
    ] as import('../types/schema').FieldSchema[];

    expect(resolveOwnerSubformFieldId(allFields, 'sf1_select')).toBe('sf1');
    expect(resolveOwnerSubformFieldId(allFields, 'root1')).toBeNull();

    const rowTargets = getFillTargetFieldOptions({
      allFields,
      excludeFieldId: 'sf1_select',
      sourceType: 'input_text',
      sourceSubformFieldId: null,
      ownerSubformFieldId: 'sf1',
    });
    expect(rowTargets.map((item) => item.displayLabel)).toEqual([
      '子表单.产品编码',
      '子表单.产品名称',
    ]);
  });

  it('gives no fill target when source is multi-row but select data sits in a subform row', () => {
    const allFields = [
      {
        id: 'sf1',
        label: '子表单',
        type: 'subform',
        children: [
          { id: 'sf1_select', label: '选择数据', type: 'select_data', children: [] },
          { id: 'sf1_code', label: '产品编码', type: 'input_text', children: [] },
        ],
      },
    ] as import('../types/schema').FieldSchema[];

    const targets = getFillTargetFieldOptions({
      allFields,
      excludeFieldId: 'sf1_select',
      sourceType: 'input_text',
      sourceSubformFieldId: 'remote_sf',
      ownerSubformFieldId: 'sf1',
    });
    expect(targets).toEqual([]);
  });

  it('keeps source type for auto-created fill target fields', () => {
    expect(resolveFillTargetFieldType('number')).toBe('number');
    expect(resolveFillTargetFieldType('date_time')).toBe('date_time');
    expect(resolveFillTargetFieldType('member_multi')).toBe('member_multi');
  });

  it('falls back to text for source types that cannot receive fill values', () => {
    expect(resolveFillTargetFieldType('serial_number')).toBe('input_text');
    expect(resolveFillTargetFieldType('')).toBe('input_text');
    expect(resolveFillTargetFieldType('unknown_type')).toBe('input_text');
  });

  it('merges multi-select fill updates for text targets', () => {
    const merged = mergeSelectDataFillUpdates({ title: '甲公司' }, { title: '乙公司' });
    expect(merged.title).toBe('甲公司、乙公司');
  });

  it('merges multi-select fill updates for array targets', () => {
    const merged = mergeSelectDataFillUpdates({ tags: ['a'] }, { tags: ['b'] });
    expect(merged.tags).toEqual(['a', 'b']);
  });

  it('keeps single-select fill merge idempotent for one detail', () => {
    const single = { customer_name: '甲公司' };
    expect(mergeSelectDataFillUpdates({}, single)).toEqual(single);
  });
});
