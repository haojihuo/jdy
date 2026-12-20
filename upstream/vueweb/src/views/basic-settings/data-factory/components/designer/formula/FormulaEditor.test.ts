import { describe, expect, it } from 'vitest';
import { evaluateFormula } from '../../../utils/cleanNodePreview';
import {
  formulaBracketChip,
  rewriteFormulaBracketsForDisplay,
  rewriteFormulaBracketsForPersist,
} from '../../../utils/previewColumnTokens';

/**
 * Mirrors FormulaEditor.vue chip contract:
 * dataset.token = persistToken; textContent = displayText; serialize reads dataset.token only.
 */
type EditorNode =
  | { kind: 'chip'; persistToken: string; displayText: string }
  | { kind: 'text'; text: string };

function renderFormula(plain: string, tokenLabels: Record<string, string>): EditorNode[] {
  const nodes: EditorNode[] = [];
  const re = /\[[^\]]+\]/g;
  let last = 0;
  let m: RegExpExecArray | null;
  while ((m = re.exec(plain)) !== null) {
    if (m.index > last) {
      nodes.push({ kind: 'text', text: plain.slice(last, m.index) });
    }
    const chip = formulaBracketChip(m[0], tokenLabels);
    nodes.push({ kind: 'chip', persistToken: chip.persistToken, displayText: chip.displayText });
    last = m.index + m[0].length;
  }
  if (last < plain.length) {
    nodes.push({ kind: 'text', text: plain.slice(last) });
  }
  return nodes;
}

function serializeFormula(nodes: EditorNode[], tokenLabels: Record<string, string>): string {
  let expression = '';
  for (const node of nodes) {
    if (node.kind === 'chip') {
      expression += node.persistToken;
    } else {
      expression += node.text;
    }
  }
  return rewriteFormulaBracketsForPersist(expression, tokenLabels);
}

function visibleFormula(nodes: EditorNode[]): string {
  return nodes.map((n) => (n.kind === 'chip' ? n.displayText : n.text)).join('');
}

const PLAN_START = '\u8BA1\u5212\u5F00\u59CB\u65E5\u671F';
const ACCEPT_TIME = '\u9A8C\u6536\u65F6\u95F4';
const CREATED_AT = '\u521B\u5EFA\u65F6\u95F4';

describe('FormulaEditor display vs persist tokens', () => {
  const cubeLabels = { field_9: PLAN_START };
  const fileLabels = { [ACCEPT_TIME]: ACCEPT_TIME };
  const dupLabels = { field_1: CREATED_AT, field_8: CREATED_AT };

  it('CASE-01 insert field_9 shows chinese chip and serializes field_9', () => {
    const afterInsert = 'MONTH([field_9])';
    const nodes = renderFormula(afterInsert, cubeLabels);
    expect(visibleFormula(nodes)).toBe(`MONTH([${PLAN_START}])`);
    expect(serializeFormula(nodes, cubeLabels)).toBe('MONTH([field_9])');
    const chip = nodes.find((n) => n.kind === 'chip');
    expect(chip).toEqual({
      kind: 'chip',
      persistToken: '[field_9]',
      displayText: `[${PLAN_START}]`,
    });
  });

  it('CASE-02 file chinese name displays and persists the same', () => {
    const nodes = renderFormula(`MONTH([${ACCEPT_TIME}])`, fileLabels);
    expect(visibleFormula(nodes)).toBe(`MONTH([${ACCEPT_TIME}])`);
    expect(serializeFormula(nodes, fileLabels)).toBe(`MONTH([${ACCEPT_TIME}])`);
  });

  it('CASE-03 reload historical MONTH([field_9]) then save keeps field_9', () => {
    const saved = 'MONTH([field_9])';
    const nodes = renderFormula(saved, cubeLabels);
    expect(visibleFormula(nodes)).toBe(`MONTH([${PLAN_START}])`);
    expect(serializeFormula(nodes, cubeLabels)).toBe(saved);
  });

  it('CASE-04 typed unique chinese label serializes to preview key', () => {
    const typed: EditorNode[] = [{ kind: 'text', text: `MONTH([${PLAN_START}])` }];
    expect(serializeFormula(typed, cubeLabels)).toBe('MONTH([field_9])');
    const nodes = renderFormula('MONTH([field_9])', cubeLabels);
    expect(visibleFormula(nodes)).toBe(`MONTH([${PLAN_START}])`);
  });

  it('CASE-05 duplicate labels are not silently mapped', () => {
    const typed: EditorNode[] = [{ kind: 'text', text: `YEAR([${CREATED_AT}])` }];
    expect(serializeFormula(typed, dupLabels)).toBe(`YEAR([${CREATED_AT}])`);
    const field1 = renderFormula('YEAR([field_1])', dupLabels);
    const field8 = renderFormula('YEAR([field_8])', dupLabels);
    expect(serializeFormula(field1, dupLabels)).toBe('YEAR([field_1])');
    expect(serializeFormula(field8, dupLabels)).toBe('YEAR([field_8])');
  });

  it('CASE-06 copy uses display text and does not mutate persist expression', () => {
    const persist = 'MONTH([field_9])';
    const copied = rewriteFormulaBracketsForDisplay(persist, cubeLabels);
    expect(copied).toBe(`MONTH([${PLAN_START}])`);
    expect(persist).toBe('MONTH([field_9])');
  });

  it('CASE-07 executor still reads persist key field_9', () => {
    expect(evaluateFormula('MONTH([field_9])', { field_9: '2026-09-28' })).toBe(9);
  });

  it('truncates time diffs toward zero so opposite directions negate', () => {
    const row = (end: string, start: string) => ({ 完成: end, 开始: start });
    const hours = (end: string, start: string) =>
      evaluateFormula('TIMEH([完成]-[开始])', row(end, start));
    const minutes = (end: string, start: string) =>
      evaluateFormula('TIMEM([完成]-[开始])', row(end, start));
    const seconds = (end: string, start: string) =>
      evaluateFormula('TIMES([完成]-[开始])', row(end, start));
    const days = (end: string, start: string) =>
      evaluateFormula('TIMED([完成]-[开始])', row(end, start));

    expect(hours('2028-03-02 14:30:00', '2028-03-02 12:00:00')).toBe(2);
    expect(hours('2028-03-02 09:30:00', '2028-03-02 12:00:00')).toBe(-2);
    expect(minutes('2028-03-02 12:00:30', '2028-03-02 12:00:00')).toBe(0);
    expect(minutes('2028-03-02 11:59:30', '2028-03-02 12:00:00')).toBe(0);
    expect(seconds('2028-03-02 11:59:30', '2028-03-02 12:00:00')).toBe(-30);
    expect(days('2028-03-04 00:00:00', '2028-03-02 12:00:00')).toBe(1);
    expect(days('2028-03-01 00:00:00', '2028-03-02 12:00:00')).toBe(-1);
    expect(days('2028-03-03 12:00:00', '2028-03-02 12:00:00')).toBe(1);
    expect(days('2028-03-01 12:00:00', '2028-03-02 12:00:00')).toBe(-1);
    expect(
      evaluateFormula(
        'CONCAT(TIMEH([完成]-[开始]),"|",TIMEM([完成]-[开始]),"|",TIMES([完成]-[开始]),"|",TIMED([完成]-[开始]))',
        row('2028-03-02 09:30:00', '2028-03-02 12:00:00'),
      ),
    ).toBe('-2|-150|-9000|0');
  });

  it('treats == as equality instead of comparing against zero', () => {
    expect(evaluateFormula('IF(100==100,"相等","不等")', {})).toBe('相等');
    expect(evaluateFormula('IF([补贴]==100,"上限","超限")', { 补贴: 100 })).toBe('上限');
    expect(evaluateFormula('IF([补贴]==0,"零值","其他")', { 补贴: 0 })).toBe('零值');
    expect(evaluateFormula('IF(100=100,"相等","不等")', {})).toBe('相等');
    expect(evaluateFormula('IF(100!=100,"不等","相等")', {})).toBe('相等');
  });
});
