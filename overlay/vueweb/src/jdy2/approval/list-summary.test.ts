import { describe, expect, it } from 'vitest';
import { summaryFromFields } from './list-summary';

const f = (code: string, type: string, extra: Record<string, unknown> = {}) =>
  ({ id: code, code, type, label: code, parentId: null, visible: true, ...extra }) as never;

describe('approval list summary', () => {
  it('prefers serial number, then the first filled single-line text', () => {
    const fields = [f('a', 'input_text'), f('sn', 'serial_number'), f('b', 'input_text')];
    expect(summaryFromFields({ a: '标题', sn: 'LL-0003' }, fields)).toBe('LL-0003');
    expect(summaryFromFields({ a: '', b: '走查单 3' }, fields)).toBe('走查单 3');
  });

  it('skips subform columns, hidden fields and missing values', () => {
    const fields = [f('s', 'input_text', { parentId: 'items' }), f('h', 'input_text', { visible: false }), f('x', 'input_text')];
    expect(summaryFromFields({ s: '明细', h: '藏着', x: undefined }, fields)).toBe('');
  });

  it('falls back to the first short plain text when the field list is unavailable', () => {
    expect(summaryFromFields({ _id: 'x', f1: 5, id: '6b2269805bf6e6b472097d82', f3: '领料 1 号' }, [])).toBe('领料 1 号');
    expect(summaryFromFields({ f1: 5 }, [])).toBe('');
  });

  it('shortens long values', () => {
    expect(summaryFromFields({ a: '一'.repeat(40) }, [f('a', 'input_text')])).toBe(`${'一'.repeat(24)}…`);
  });
});
