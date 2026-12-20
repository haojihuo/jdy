import { describe, expect, it } from 'vitest';
import {
  buildDfJoinPreview,
  canonicalDfJoinScalar,
  encodeDfJoinRowKeyFromValues,
} from './previewShape';

function innerK(left: Array<Record<string, unknown>>, right: Array<Record<string, unknown>>) {
  return buildDfJoinPreview({
    leftCols: ['k'],
    leftRows: left,
    rightCols: ['k'],
    rightRows: right,
    joinType: 'inner',
    conds: [{ leftField: 'k', rightField: 'k' }],
  });
}

function keyLabel(v: unknown, present = true): string {
  if (!present) return 'NON_MATCHABLE';
  if (v === null || v === undefined) return 'NON_MATCHABLE';
  const [tag, payload] = canonicalDfJoinScalar(v);
  if (tag === 'b' && payload === 'false') return 'FALSE';
  if (tag === 'b' && payload === 'true') return 'TRUE';
  if (tag === 'n' && payload === '0') return 'ZERO';
  if (tag === 's' && payload === '') return 'EMPTY';
  if (tag === 's' && payload === ' ') return 'SPACE';
  if (tag === 's' && payload === '1') return 'STRING_1';
  if (tag === 's' && payload === 'A') return 'STRING_A';
  return `${tag}:${payload}`;
}

describe('DF-003 JOIN preview key (SQL-like null + type-aware)', () => {
  it('null vs empty does not match; empty vs empty matches', () => {
    expect(innerK([{ k: null }, { k: '' }], [{ k: '' }]).rows).toHaveLength(1);
    expect(innerK([{ k: '' }], [{ k: '' }]).rows).toHaveLength(1);
    expect(innerK([{ k: null }], [{ k: '' }]).rows).toHaveLength(0);
    expect(innerK([{ k: null }], [{ k: null }]).rows).toHaveLength(0);
  });

  it('0 matches string 0 but not empty; string 0 does not match null', () => {
    expect(innerK([{ k: 0 }], [{ k: '0' }]).rows).toHaveLength(1);
    expect(innerK([{ k: 0 }], [{ k: '' }]).rows).toHaveLength(0);
    expect(innerK([{ k: '0' }], [{ k: null }]).rows).toHaveLength(0);
  });

  it('boolean matches string form, not PHP casts', () => {
    expect(innerK([{ k: false }], [{ k: '' }]).rows).toHaveLength(0);
    expect(innerK([{ k: false }], [{ k: 'false' }]).rows).toHaveLength(1);
    expect(innerK([{ k: true }], [{ k: 'true' }]).rows).toHaveLength(1);
    expect(innerK([{ k: true }], [{ k: '1' }]).rows).toHaveLength(0);
  });

  it('space is not trimmed to empty', () => {
    expect(innerK([{ k: ' ' }], [{ k: '' }]).rows).toHaveLength(0);
  });

  it('multi-field null vs empty is non-matchable', () => {
    const out = buildDfJoinPreview({
      leftCols: ['a', 'b'],
      leftRows: [{ a: 'A', b: null }],
      rightCols: ['a', 'b'],
      rightRows: [{ a: 'A', b: '' }],
      joinType: 'inner',
      conds: [
        { leftField: 'a', rightField: 'a' },
        { leftField: 'b', rightField: 'b' },
      ],
    });
    expect(out.rows).toHaveLength(0);
  });

  it('LEFT null key keeps left row without matching right', () => {
    const out = buildDfJoinPreview({
      leftCols: ['k', 'amt'],
      leftRows: [{ k: null, amt: 7 }],
      rightCols: ['k', 'qty'],
      rightRows: [
        { k: '', qty: 1 },
        { k: null, qty: 2 },
      ],
      joinType: 'left',
      conds: [{ leftField: 'k', rightField: 'k' }],
    });
    expect(out.rows).toHaveLength(1);
    expect(out.rows[0].k).toBeNull();
    expect(out.rows[0].amt).toBe(7);
    expect(out.rows[0].qty).toBeNull();
    expect(out.rows[0].k_right).toBeNull();
  });

  it('INNER null key produces no row', () => {
    expect(innerK([{ k: null }], [{ k: 'A' }, { k: '' }]).rows).toHaveLength(0);
  });

  it('missing key does not match empty string', () => {
    expect(innerK([{}], [{ k: '' }]).rows).toHaveLength(0);
  });

  it('pipe values do not collide across composite fields', () => {
    const out = buildDfJoinPreview({
      leftCols: ['a', 'b'],
      leftRows: [{ a: 'A||B', b: 'C' }],
      rightCols: ['a', 'b'],
      rightRows: [{ a: 'A', b: 'B||C' }],
      joinType: 'inner',
      conds: [
        { leftField: 'a', rightField: 'a' },
        { leftField: 'b', rightField: 'b' },
      ],
    });
    expect(out.rows).toHaveLength(0);
  });

  it('chinese string matches', () => {
    expect(innerK([{ k: '??' }], [{ k: '??' }]).rows).toHaveLength(1);
  });

  it('duplicate ordinary keys stay cartesian', () => {
    const out = buildDfJoinPreview({
      leftCols: ['k', 'tag'],
      leftRows: [
        { k: 'A', tag: 'l1' },
        { k: 'A', tag: 'l2' },
      ],
      rightCols: ['k', 'tag'],
      rightRows: [
        { k: 'A', tag: 'r1' },
        { k: 'A', tag: 'r2' },
      ],
      joinType: 'inner',
      conds: [{ leftField: 'k', rightField: 'k' }],
    });
    expect(out.rows).toHaveLength(4);
  });

  it('canonical matrix labels for frontend/backend parity', () => {
    expect(encodeDfJoinRowKeyFromValues([null]).matchable).toBe(false);
    expect(encodeDfJoinRowKeyFromValues([undefined]).matchable).toBe(false);
    expect(keyLabel(null)).toBe('NON_MATCHABLE');
    expect(keyLabel('')).toBe('EMPTY');
    expect(keyLabel(' ')).toBe('SPACE');
    expect(keyLabel(0)).toBe('ZERO');
    expect(keyLabel('0')).toBe('ZERO');
    expect(keyLabel(false)).toBe('FALSE');
    expect(keyLabel('false')).toBe('FALSE');
    expect(keyLabel(true)).toBe('TRUE');
    expect(keyLabel('true')).toBe('TRUE');
    expect(canonicalDfJoinScalar('1')).toEqual(['n', '1']);
    expect(canonicalDfJoinScalar(true)).toEqual(['b', 'true']);
    expect(keyLabel('A')).toBe('STRING_A');
    expect(canonicalDfJoinScalar('??')).toEqual(['s', '??']);
    expect(canonicalDfJoinScalar('A||B')).toEqual(['s', 'A||B']);
    expect(encodeDfJoinRowKeyFromValues(['A||B', 'C']).key).not.toBe(
      encodeDfJoinRowKeyFromValues(['A', 'B||C']).key,
    );
  });
});
