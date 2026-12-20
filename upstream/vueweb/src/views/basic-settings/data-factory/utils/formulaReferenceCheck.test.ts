import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  buildCleanPreviewShape,
  collectCleanFormulaReferenceErrors,
  normalizeCleanConfig,
} from './cleanNodePreview';
import { FormulaReferenceError, classifyFormulaBracket } from './previewColumnTokens';

const amount = '\u91D1\u989D';

describe('formula reference tokens', () => {
  const keys = ['field_3', 'field_9'];
  const labels = { field_3: amount, field_9: amount };

  it('keeps an exact key', () => {
    assert.deepEqual(classifyFormulaBracket('field_3', keys, labels), { ok: true, key: 'field_3' });
  });

  it('maps a unique label and rejects a duplicate label', () => {
    assert.deepEqual(classifyFormulaBracket('qty', ['field_3'], { field_3: 'qty' }), {
      ok: true,
      key: 'field_3',
    });
    assert.deepEqual(classifyFormulaBracket(amount, keys, labels), {
      ok: false,
      reason: 'ambiguous',
    });
  });

  it('rejects an unknown or renamed key', () => {
    assert.deepEqual(classifyFormulaBracket('D32_MISSING', keys, labels), {
      ok: false,
      reason: 'missing',
    });
    assert.deepEqual(classifyFormulaBracket('field_3_old', keys, labels), {
      ok: false,
      reason: 'missing',
    });
  });
});

describe('clean formula references', () => {
  it('keeps null empty-string and non-numeric values on the old arithmetic', () => {
    const out = buildCleanPreviewShape(
      ['field_3'],
      [
        { field_3: null },
        { field_3: 1 },
        { field_3: -1 },
        { field_3: 0 },
        { field_3: '' },
        { field_3: 'abc' },
      ],
      {
        formula_fields: [{ name: 'D32_CALC', type: 'decimal', expression: '[field_3]*2+1' }],
      },
    );
    assert.deepEqual(
      out.rows.map((row) => row.D32_CALC),
      [1, 3, -1, 1, 1, 1],
    );
  });

  it('rejects a missing field instead of returning four ones', () => {
    assert.throws(
      () =>
        buildCleanPreviewShape(
          ['field_3'],
          [{ field_3: null }, { field_3: 1 }, { field_3: -1 }, { field_3: 0 }],
          {
            formula_fields: [
              { name: 'D32_CALC', type: 'decimal', expression: '[D32_MISSING]*2+1' },
            ],
          },
        ),
      (error: unknown) => {
        assert.ok(error instanceof FormulaReferenceError);
        assert.match(error.message, /D32_MISSING/);
        assert.match(error.message, /D32_CALC/);
        return true;
      },
    );
  });

  it('allows the next formula to read the previous one and not the reverse', () => {
    const ok = collectCleanFormulaReferenceErrors(
      normalizeCleanConfig({
        formula_fields: [
          { name: 'D32_CALC', expression: '[field_3]*2+1', sort_order: 0 },
          { name: 'D33_CALC', expression: '[D32_CALC]+10', sort_order: 1 },
        ],
      }),
      ['field_3'],
      {},
      'column',
      'n1',
    );
    assert.deepEqual(ok, []);
    const early = collectCleanFormulaReferenceErrors(
      normalizeCleanConfig({
        formula_fields: [
          { name: 'D32_CALC', expression: '[D33_CALC]+10', sort_order: 0 },
          { name: 'D33_CALC', expression: '[field_3]*2+1', sort_order: 1 },
        ],
      }),
      ['field_3'],
      {},
      'column',
      'n1',
    );
    assert.equal(early[0]?.invalidField, 'D33_CALC');
  });

  it('does not borrow a field from another branch', () => {
    const foreign = collectCleanFormulaReferenceErrors(
      normalizeCleanConfig({
        formula_fields: [{ name: 'D32_CALC', expression: '[field_3]*2+1' }],
      }),
      ['other_field'],
      {},
      'branch-b',
      'b',
    );
    assert.equal(foreign[0]?.invalidField, 'field_3');
  });
});
