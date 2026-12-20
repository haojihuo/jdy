import { describe, expect, it } from 'vitest';
import {
  buildContentFieldMapFromFields,
  buildDefaultCustomBody,
  buildFieldInsertSnippet,
  collectContentFieldMap,
  extractContentVariableNames,
  hasUnresolvedContentFieldIds,
  resolveContentPlaceholdersForDisplay,
  resolveContentVariableDisplayLabel,
  wrapContentVariable,
} from './content-field-variables';

describe('content-field-variables', () => {
  it('wraps and extracts field ids, not labels', () => {
    expect(wrapContentVariable('f_44')).toBe('{{f_44}}');
    expect(buildFieldInsertSnippet('出库日期', 'f_44')).toBe('出库日期：{{f_44}}');
    expect(extractContentVariableNames('您好，出库日期：{{f_44}}，商品名称：{{f_12}}。')).toEqual(
      new Set(['f_44', 'f_12']),
    );
  });

  it('keeps same-label fields distinguishable by id', () => {
    const body = buildDefaultCustomBody(
      'on_submit',
      [
        { field_id: 'f_1', label: '商品名称' },
        { field_id: 'f_2', label: '商品名称' },
      ],
      null,
    );
    expect(body).toContain('商品名称：{{f_1}}');
    expect(body).toContain('商品名称：{{f_2}}');
    expect(body).not.toContain('{{商品名称}}');
  });

  it('writes B date field by id even when not selected', () => {
    const body = buildDefaultCustomBody('form_datetime', [], {
      fieldId: 'date_9',
      label: '出库日期',
    });
    expect(body).toContain('出库日期：{{date_9}}');
    expect(body).toContain('有事项需关注');
  });

  it('maps ids to labels only for tokens that remain in content', () => {
    expect(
      collectContentFieldMap('商品名称：{{f_1}}', {
        f_1: '商品名称',
        f_2: '产品编码',
      }),
    ).toEqual({ f_1: '商品名称' });
    expect(
      buildContentFieldMapFromFields([
        { field_id: 'f_1', label: '商品名称' },
        { field_id: '系统名称', label: '误入' },
      ]),
    ).toEqual({ f_1: '商品名称' });
  });

  it('shows labels in editor and preview while keeping locked names', () => {
    expect(
      resolveContentVariableDisplayLabel('f_1', {
        fieldLabelById: { f_1: '商品名称' },
      }),
    ).toBe('{{商品名称}}');
    expect(
      resolveContentVariableDisplayLabel('系统名称', {
        scenarioLabel: '生产管理系统 / 商品检测二',
      }),
    ).toBe('生产管理系统');
    expect(
      resolveContentPlaceholdersForDisplay(
        '您好，【{{系统名称}}】「{{表单名称}}」商品名称：{{f_1}}。',
        {
          scenarioLabel: '生产管理系统 / 商品检测二',
          fieldLabelById: { f_1: '商品名称' },
        },
      ),
    ).toBe('您好，【生产管理系统】「商品检测二」商品名称：{{商品名称}}。');
  });

  it('detects content tokens that still need field titles', () => {
    expect(hasUnresolvedContentFieldIds('日期：{{fld_1}}', { fld_1: '出库日期' })).toBe(false);
    expect(hasUnresolvedContentFieldIds('日期：{{fld_1}}', {})).toBe(true);
    expect(hasUnresolvedContentFieldIds('【{{系统名称}}】', {})).toBe(false);
  });
});
