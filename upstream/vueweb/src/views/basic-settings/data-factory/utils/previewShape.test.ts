import { describe, expect, it } from 'vitest';
import {
  JOIN_RIGHT_LABEL_SUFFIX,
  attachPreviewLabels,
  displayColumnLabel,
  labelsForUnionOutput,
  labelsFromFieldMeta,
  looksLikeTechnicalColumnKey,
  mergeJoinPreviewLabels,
  pickColumnLabels,
  uniqueDisplayNames,
} from './previewShape';

describe('previewShape labels', () => {
  it('non-subtable labels equal column keys', () => {
    const columns = ['part_code', 'part_name'];
    const labels = labelsFromFieldMeta(columns, [
      { field_code: 'part_code', field_name: 'part_code' },
      { field_code: 'part_name', field_name: 'part_name' },
    ]);
    expect(labels.part_code).toBe('part_code');
    expect(displayColumnLabel('part_name', labels)).toBe('part_name');
  });

  it('subtable uses field_code as key and field_name as label', () => {
    const columns = ['field_1', 'field_2'];
    const labels = labelsFromFieldMeta(
      columns,
      [
        { field_code: 'field_1', field_name: 'ticket_no' },
        { field_code: 'field_2', field_name: 'report_date' },
      ],
      { field_1: 'ticket_no' },
    );
    expect(labels.field_1).toBe('ticket_no');
    expect(displayColumnLabel('field_2', labels)).toBe('report_date');
    expect(looksLikeTechnicalColumnKey('field_1')).toBe(true);
    expect(looksLikeTechnicalColumnKey('part_code')).toBe(false);
  });

  it('join colliding columns keep key and append (R) on the right label', () => {
    const labels = mergeJoinPreviewLabels(
      ['field_1', 'part_code'],
      ['part_code', 'stock'],
      { field_1: 'ticket_no', part_code: 'part_code' },
      { part_code: 'part_code', stock: 'stock' },
    );
    expect(labels.field_1).toBe('ticket_no');
    expect(labels.part_code).toBe('part_code');
    expect(labels.part_code_right).toBe(`part_code${JOIN_RIGHT_LABEL_SUFFIX}`);
    expect(labels.stock).toBe('stock');
    expect(JOIN_RIGHT_LABEL_SUFFIX).toBe('(R)');
  });

  it('join suffixes display label when keys differ but names collide', () => {
    const labels = mergeJoinPreviewLabels(
      ['商品名称', '产品编码'],
      ['field_1', 'field_2'],
      { 商品名称: '商品名称', 产品编码: '产品编码' },
      { field_1: '商品名称', field_2: '商品编码' },
    );
    expect(labels['商品名称']).toBe('商品名称');
    expect(labels.field_1).toBe(`商品名称${JOIN_RIGHT_LABEL_SUFFIX}`);
    expect(labels.field_2).toBe('商品编码');
  });

  it('uniqueDisplayNames keeps first chinese and suffixes the rest', () => {
    const names = uniqueDisplayNames(['商品名称', '产品编码', 'field_1', 'field_2'], {
      商品名称: '商品名称',
      产品编码: '产品编码',
      field_1: '商品名称',
      field_2: '下拉框',
    });
    expect(names).toEqual(['商品名称', '产品编码', `商品名称${JOIN_RIGHT_LABEL_SUFFIX}`, '下拉框']);
  });

  it('missing labels fall back to column keys', () => {
    expect(pickColumnLabels(['class_name'])).toEqual({ class_name: 'class_name' });
    expect(attachPreviewLabels({ columns: ['a'], rows: [] }).labels).toEqual({ a: 'a' });
  });

  it('union output keeps custom keys and maps field_N from branch labels', () => {
    const labels = labelsForUnionOutput(
      [
        { output_key: 'field_1', branch_fields: ['field_1', ''] },
        { output_key: 'class_name', branch_fields: ['class_name', 'class_name'] },
      ],
      [{ labels: { field_1: 'ticket_no' } }, { labels: { class_name: 'class_name' } }],
    );
    expect(labels.field_1).toBe('ticket_no');
    expect(labels.class_name).toBe('class_name');
  });
});
