import { describe, expect, it } from 'vitest';
import type { AssistRef } from '@/service/api/formula-assist';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { buildAssistFields, buildSamples, exampleSentences, runSample, supportsFormulaAssist } from './samples';

const f = (id: string, label: string, type: string, extra: Partial<FieldSchema> = {}) => ({ id, label, type, specialSettings: {}, children: [], ...extra }) as unknown as FieldSchema;
const ref = (name: string, kind: AssistRef['kind'], extra: Partial<AssistRef> = {}): AssistRef => ({ ref: name, label: name.split('-').pop() ?? name, group: name.includes('-') ? name.split('-')[0] : '', kind, unit: '', tries: [], ...extra });

const form = () => [
  f('d', '起算日期', 'date_time'),
  f('m', '月数', 'number'),
  f('p', '单价', 'number', { specialSettings: { defaultMode: 'formula', defaultFormulaText: '[月数]*100' } as never }),
  f('s', '明细', 'subform', { children: [f('q', '数量', 'number'), f('u', '单价', 'number'), f('t', '小计', 'number')] }),
  f('x', '到期日', 'date_time'),
  f('n', '结果', 'number'),
];
const at = (fields: FieldSchema[], id: string) => fields.flatMap((item) => [item, ...(item.children ?? [])]).find((item) => item.id === id) as FieldSchema;
const texts = (id: string, formula: string, refs: AssistRef[]) => {
  const fields = form();
  const before = JSON.stringify(fields);
  const table = buildSamples(fields, at(fields, id), refs);
  const out = table.rows.map((row) => runSample(fields, at(fields, id), formula, table, row).text);
  expect(JSON.stringify(fields)).toBe(before); // 试算不许动表单
  return { table, out };
};

describe('用一句话设置：样例', () => {
  it('月底、闰年、没填都由真引擎算出来', () => {
    const { table, out } = texts('x', 'EDATE([起算日期],[月数])', [ref('起算日期', 'date'), ref('月数', 'num', { unit: 'months' })]);
    expect(table.rows.map((row) => Object.values(row.values).join('|'))).toEqual(['2026-03-15|6', '2024-01-31|1', '2024-02-29|12', '2026-03-15|', '|']);
    expect(out).toEqual(['2026-09-15', '2024-02-29', '2025-02-28', '', '']);
  });

  it('月数填了字：说明原因，不当 0 算', () => {
    const fields = form();
    const table = buildSamples(fields, at(fields, 'x'), [ref('起算日期', 'date'), ref('月数', 'num')]);
    const r = runSample(fields, at(fields, 'x'), 'EDATE([起算日期],[月数])', table, { note: '', values: { 起算日期: '2026-03-15', 月数: '半年' } });
    expect(r.text).toBe('');
    expect(r.issue).not.toBe('');
  });

  it('主表汇总明细：一格里填一列数', () => {
    expect(texts('n', 'SUM([明细-数量])', [ref('明细-数量', 'num')]).out).toEqual(['60', '5', '4', '0']);
  });

  it('明细里的列用同一行的值', () => {
    const { out } = texts('t', '[明细-数量]*[明细-单价]', [ref('明细-数量', 'num'), ref('明细-单价', 'num')]);
    expect(out.slice(0, 3)).toEqual(['200', '24', '10']);
  });

  it('别的字段自己的公式不掺和进来', () => {
    const { out } = texts('n', '[单价]*2', [ref('单价', 'num')]);
    expect(out[0]).toBe('20');
  });

  it('函数后面接着算，不会被引擎丢掉', () => {
    const { out } = texts('n', 'IF(ISEMPTY([月数]),"",(ROUND([月数],0)+1))', [ref('月数', 'num')]);
    expect(out).toEqual(['11', '4', '4', '']);
  });
});

describe('用一句话设置：带上去的字段', () => {
  it('不带自己，明细列带上明细的名字', () => {
    const fields = form();
    const main = buildAssistFields(fields, at(fields, 'n'));
    expect(main.target).toEqual({ label: '结果', type: 'number' });
    expect(main.fields.map((item) => `${item.group ?? ''}/${item.label}`)).toEqual(['/起算日期', '/月数', '/单价', '明细/数量', '明细/单价', '明细/小计', '/到期日']);
    expect(buildAssistFields(fields, at(fields, 't')).target.group).toBe('明细');
  });

  it('提示的说法只用这张表自己的字段', () => {
    const fields = form();
    const { target, fields: list } = buildAssistFields(fields, at(fields, 'x'));
    expect(exampleSentences(target, list)[0]).toBe('从起算日期往后推 6 年');
    expect(supportsFormulaAssist(f('z', '附件', 'attachment'))).toBe(false);
  });
});
