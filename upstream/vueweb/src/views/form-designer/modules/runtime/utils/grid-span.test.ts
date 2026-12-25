import { describe, expect, it } from 'vitest';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { flattenFields, inflateFields } from '../../../utils/schema-state';
import {
  RUNTIME_GRID_TRACKS,
  applyRootFieldLayout,
  gridColumnSpanStyle,
  resolveGridColumnSpan,
  resolveLayoutCols,
} from './grid-span';

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
  return {
    id: 'f1',
    label: '字段1',
    type: 'input_text',
    span: '1/2',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {},
    children: [],
    ...overrides,
  };
}

describe('root field layout initialization', () => {
  it('new fields follow every form layout without becoming customized', () => {
    for (const type of ['input_text', 'textarea', 'serial_number'] as const) {
      for (const [mode, span] of [
        ['single', 'full'],
        ['double', '1/2'],
        ['triple', '1/3'],
        ['quad', '1/4'],
      ]) {
        const field = makeField({ type, span: '1/3' });
        applyRootFieldLayout(field, mode);
        expect(field.span).toBe(span);
        expect(field.spanCustomized).toBe(false);
      }
    }
  });
  it('layout changes preserve manual widths and retain full-width containers', () => {
    const manual = makeField({ span: '1/4', spanCustomized: true });
    for (const mode of ['single', 'double', 'triple', 'quad']) {
      applyRootFieldLayout(manual, mode);
      expect(manual.span).toBe('1/4');
      expect(manual.spanCustomized).toBe(true);
      for (const type of ['subform', 'tabs', 'divider'] as const) {
        const field = makeField({ type });
        applyRootFieldLayout(field, mode);
        expect(field.span).toBe('full');
      }
    }
  });
});

describe('resolveLayoutCols', () => {
  it('maps single/double/triple/quad layout modes', () => {
    expect(resolveLayoutCols('single')).toBe(1);
    expect(resolveLayoutCols('double')).toBe(2);
    expect(resolveLayoutCols('triple')).toBe(3);
    expect(resolveLayoutCols('quad')).toBe(4);
    expect(resolveLayoutCols('four')).toBe(4);
    expect(resolveLayoutCols('4')).toBe(4);
  });

  it('defaults to triple columns for empty or unknown layout mode', () => {
    expect(resolveLayoutCols()).toBe(3);
    expect(resolveLayoutCols('')).toBe(3);
    expect(resolveLayoutCols('unknown')).toBe(3);
  });
});

describe('resolveGridColumnSpan', () => {
  describe('span presets in non-root containers', () => {
    const cases: Array<[FieldSchema['span'], number]> = [
      ['1/4', 3],
      ['1/3', 4],
      ['1/2', 6],
      ['2/3', 8],
      ['3/4', 9],
      ['full', 12],
    ];

    it.each(cases)('tabs parent maps span %s to %i tracks', (span, expected) => {
      expect(resolveGridColumnSpan(makeField({ span }), 'tabs', 3)).toBe(expected);
    });

    it('defaults unknown span to 4 tracks', () => {
      expect(resolveGridColumnSpan(makeField({ span: '1/2' }), 'tabs', 3)).toBe(6);
      expect(
        resolveGridColumnSpan(
          { ...makeField(), span: 'unknown' as FieldSchema['span'] },
          'tabs',
          3,
        ),
      ).toBe(4);
    });
  });

  describe('special field types', () => {
    it('divider always spans full grid', () => {
      expect(resolveGridColumnSpan(makeField({ type: 'divider', span: '1/4' }), 'root', 3)).toBe(
        RUNTIME_GRID_TRACKS,
      );
      expect(resolveGridColumnSpan(makeField({ type: 'divider', span: '1/4' }), 'tabs', 3)).toBe(
        RUNTIME_GRID_TRACKS,
      );
    });

    it('root tabs and subform always span full grid', () => {
      expect(resolveGridColumnSpan(makeField({ type: 'tabs', span: '1/2' }), 'root', 3)).toBe(
        RUNTIME_GRID_TRACKS,
      );
      expect(resolveGridColumnSpan(makeField({ type: 'subform', span: '1/2' }), 'root', 3)).toBe(
        RUNTIME_GRID_TRACKS,
      );
    });

    it('nested subform inside tabs follows span map, not root full-width rule', () => {
      expect(resolveGridColumnSpan(makeField({ type: 'subform', span: '1/2' }), 'tabs', 3)).toBe(6);
    });
  });

  describe('root layout mode default span behavior', () => {
    it('triple layout: default 1/3 span follows layout columns (4 tracks)', () => {
      expect(
        resolveGridColumnSpan(
          makeField({ span: '1/3', spanCustomized: false }),
          'root',
          resolveLayoutCols('triple'),
        ),
      ).toBe(4);
    });

    it('triple layout: non-default span keeps preset tracks', () => {
      expect(
        resolveGridColumnSpan(
          makeField({ span: '1/2', spanCustomized: false }),
          'root',
          resolveLayoutCols('triple'),
        ),
      ).toBe(6);
    });

    it('double layout: default 1/2 span follows layout columns (6 tracks)', () => {
      expect(
        resolveGridColumnSpan(
          makeField({ span: '1/2', spanCustomized: false }),
          'root',
          resolveLayoutCols('double'),
        ),
      ).toBe(6);
    });

    it('quad layout: default 1/4 span follows layout columns (3 tracks)', () => {
      expect(
        resolveGridColumnSpan(
          makeField({ span: '1/4', spanCustomized: false }),
          'root',
          resolveLayoutCols('quad'),
        ),
      ).toBe(3);
    });

    it('single layout: default full span spans entire grid', () => {
      expect(
        resolveGridColumnSpan(
          makeField({ span: 'full', spanCustomized: false }),
          'root',
          resolveLayoutCols('single'),
        ),
      ).toBe(12);
    });
  });

  describe('spanCustomized', () => {
    it('preserves manual widths and flags across save and reload for text and serial fields', () => {
      for (const type of ['input_text', 'serial_number'] as const) {
        const original = makeField({ type, span: '1/2', spanCustomized: true });
        const restored = inflateFields(flattenFields([original]))[0];
        expect(restored.span).toBe('1/2');
        expect(restored.spanCustomized).toBe(true);
        for (const layoutCols of [1, 2, 3, 4]) {
          expect(resolveGridColumnSpan(restored, 'root', layoutCols)).toBe(6);
        }
      }
    });
    it('keeps all manual presets independent of the form layout', () => {
      const cases: Array<[FieldSchema['span'], number]> = [
        ['1/4', 3],
        ['1/3', 4],
        ['1/2', 6],
        ['2/3', 8],
        ['3/4', 9],
        ['full', 12],
      ];
      for (const [span, expected] of cases) {
        for (const layoutCols of [1, 2, 3, 4]) {
          expect(
            resolveGridColumnSpan(makeField({ span, spanCustomized: true }), 'root', layoutCols),
          ).toBe(expected);
        }
      }
    });
    it('respects explicit span when customized on multi-column layout', () => {
      expect(
        resolveGridColumnSpan(
          makeField({ span: '1/2', spanCustomized: true }),
          'root',
          resolveLayoutCols('triple'),
        ),
      ).toBe(6);
      expect(
        resolveGridColumnSpan(
          makeField({ span: '2/3', spanCustomized: true }),
          'root',
          resolveLayoutCols('triple'),
        ),
      ).toBe(8);
    });

    it('preserves manual width when switching to single-column layout', () => {
      expect(
        resolveGridColumnSpan(
          makeField({ span: '1/2', spanCustomized: true }),
          'root',
          resolveLayoutCols('single'),
        ),
      ).toBe(6);
    });
  });

  describe('layoutCols edge cases', () => {
    it('falls back to triple columns when layoutCols is not finite', () => {
      expect(
        resolveGridColumnSpan(
          makeField({ span: '1/3', spanCustomized: false }),
          'root',
          Number.NaN,
        ),
      ).toBe(4);
    });

    it('clamps layoutCols above 4 to quad column behavior', () => {
      expect(
        resolveGridColumnSpan(makeField({ span: '1/4', spanCustomized: false }), 'root', 99),
      ).toBe(3);
      expect(
        resolveGridColumnSpan(makeField({ span: '1/3', spanCustomized: false }), 'root', 99),
      ).toBe(4);
    });
  });
});

describe('gridColumnSpanStyle', () => {
  it('returns grid-column span style object', () => {
    expect(gridColumnSpanStyle(6)).toEqual({ gridColumn: 'span 6' });
  });
});
