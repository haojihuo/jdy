import { describe, expect, it } from 'vitest';
import {
  buildPreviewGroupsFromDisplayPaths,
  buildSelectDataSubformDisplayColumns,
  collectSelectDataDisplaySnapshots,
  formatSelectDataPathDisplayText,
  formatSelectDataSubformCellText,
  hasSelectDataDisplaySelection,
  resolveSelectDataEmptyText,
} from './select-data-display-utils';
import { buildPickerTableGroupsFromDisplayPaths } from './select-data-runtime-utils';

describe('select-data-display-utils', () => {
  it('groups root and subform display paths', () => {
    const groups = buildPreviewGroupsFromDisplayPaths([
      '客户编码',
      '客户名称',
      '产品需求明细.产品名称',
      '产品需求明细.产品编码',
    ]);
    expect(groups).toHaveLength(3);
    expect(groups[0]).toMatchObject({ kind: 'root', column: { label: '客户编码' } });
    expect(groups[2]).toMatchObject({
      kind: 'subform',
      label: '产品需求明细',
      columns: [{ label: '产品名称' }, { label: '产品编码' }],
    });
  });

  it('builds picker table groups from display paths for designer preview', () => {
    const groups = buildPickerTableGroupsFromDisplayPaths([
      '报价单',
      '报价单编号',
      '产品需求明细.产品名称',
      '产品需求明细.产品编码',
    ]);
    expect(groups).toHaveLength(3);
    expect(groups[0]).toMatchObject({ kind: 'root', column: { label: '报价单' } });
    expect(groups[2]).toMatchObject({
      kind: 'subform',
      label: '产品需求明细',
      columns: [{ label: '产品名称' }, { label: '产品编码' }],
    });
  });

  it('collects all display snapshots for multi-select model without changing structure', () => {
    const model = {
      multiple: true,
      items: [
        {
          mongoInstanceId: 'a',
          displaySnapshot: { 客户名称: '甲公司' },
        },
        {
          mongoInstanceId: 'b',
          displaySnapshot: { 客户名称: '乙公司' },
        },
      ],
    };
    expect(collectSelectDataDisplaySnapshots(model)).toHaveLength(2);
    expect(hasSelectDataDisplaySelection(model)).toBe(true);
    expect(
      formatSelectDataPathDisplayText(collectSelectDataDisplaySnapshots(model), '客户名称', '空'),
    ).toBe('甲公司、乙公司');
  });

  it('formats single-select display from one snapshot', () => {
    const model = {
      mongoInstanceId: 'a',
      displaySnapshot: { 客户名称: '甲公司' },
    };
    expect(collectSelectDataDisplaySnapshots(model)).toHaveLength(1);
    expect(
      formatSelectDataPathDisplayText(collectSelectDataDisplaySnapshots(model), '客户名称', '空'),
    ).toBe('甲公司');
  });

  it('uses specialSettings.placeholder as empty text fallback', () => {
    expect(resolveSelectDataEmptyText({ placeholder: '请选择关联数据' }, '暂无内容')).toBe(
      '请选择关联数据',
    );
    expect(resolveSelectDataEmptyText({}, '暂无内容')).toBe('暂无内容');
  });

  it('还原序列化后的子表行值再取展示字段', () => {
    const stored = JSON.stringify({ mongoInstanceId: 'a', displaySnapshot: { 产品名称: '甲件' } });
    expect(collectSelectDataDisplaySnapshots(stored)).toHaveLength(1);
    expect(formatSelectDataSubformCellText(stored, '产品名称', '暂无内容')).toBe('甲件');
    expect(collectSelectDataDisplaySnapshots('产品名称')).toEqual([]);
  });
});

describe('buildSelectDataSubformDisplayColumns', () => {
  it('每个展示字段生成一列，key 带字段 id 保证子表内唯一', () => {
    const columns = buildSelectDataSubformDisplayColumns('sd1', {
      formDisplayFields: ['产品编码', '产品名称', '明细.数量'],
    });

    expect(columns).toEqual([
      { key: 'sd1::产品编码', label: '产品编码', path: '产品编码' },
      { key: 'sd1::产品名称', label: '产品名称', path: '产品名称' },
      { key: 'sd1::明细.数量', label: '数量', path: '明细.数量' },
    ]);
  });

  it('未配置展示字段时返回空数组', () => {
    expect(buildSelectDataSubformDisplayColumns('sd1', {})).toEqual([]);
    expect(buildSelectDataSubformDisplayColumns('sd1', { formDisplayFields: ['  '] })).toEqual([]);
  });
});

describe('formatSelectDataSubformCellText', () => {
  const single = {
    mongoInstanceId: 'a',
    displaySnapshot: {
      产品名称: '甲件',
      明细: [{ 数量: 2 }, { 数量: 3 }],
    },
  };

  it('主表路径直接取值', () => {
    expect(formatSelectDataSubformCellText(single, '产品名称', '暂无内容')).toBe('甲件');
  });

  it('源表子表路径把多行值合并到一格', () => {
    expect(formatSelectDataSubformCellText(single, '明细.数量', '暂无内容')).toBe('2、3');
  });

  it('未选数据或路径无值时返回空文案', () => {
    expect(formatSelectDataSubformCellText(null, '产品名称', '暂无内容')).toBe('暂无内容');
    expect(formatSelectDataSubformCellText(single, '产品编码', '暂无内容')).toBe('暂无内容');
    expect(formatSelectDataSubformCellText(single, '其他子表.数量', '暂无内容')).toBe('暂无内容');
  });
});
