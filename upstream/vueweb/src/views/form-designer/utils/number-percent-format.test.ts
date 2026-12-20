import { describe, expect, it } from 'vitest';
import {
  buildNumberFormatSwitchPatch,
  isPercentNumberFormat,
  toPercentDisplayNumber,
  toPercentModelNumber,
} from './number-percent-format';

describe('isPercentNumberFormat', () => {
  it('treats only the explicit percent format as percent', () => {
    expect(isPercentNumberFormat({ numberFormat: 'percent' })).toBe(true);
    expect(isPercentNumberFormat({ numberFormat: 'number' })).toBe(false);
    expect(isPercentNumberFormat({})).toBe(false);
    expect(isPercentNumberFormat(undefined)).toBe(false);
  });
});

describe('toPercentDisplayNumber', () => {
  it('scales a stored ratio up to the percent display quantity', () => {
    expect(toPercentDisplayNumber(0.13)).toBe(13);
    expect(toPercentDisplayNumber(0.1144)).toBe(11.44);
    expect(toPercentDisplayNumber(1)).toBe(100);
    expect(toPercentDisplayNumber(0)).toBe(0);
    expect(toPercentDisplayNumber(-0.05)).toBe(-5);
  });

  it('strips float noise', () => {
    // 0.07 * 100 === 7.000000000000001
    expect(toPercentDisplayNumber(0.07)).toBe(7);
    expect(toPercentDisplayNumber(0.29)).toBe(29);
  });

  it('passes non-finite input through untouched', () => {
    expect(toPercentDisplayNumber(Number.NaN)).toBeNaN();
    expect(toPercentDisplayNumber(Number.POSITIVE_INFINITY)).toBe(Number.POSITIVE_INFINITY);
  });
});

describe('toPercentModelNumber', () => {
  it('scales a typed percent quantity down to the stored ratio', () => {
    expect(toPercentModelNumber(13)).toBe(0.13);
    expect(toPercentModelNumber(11.44)).toBe(0.1144);
    expect(toPercentModelNumber(100)).toBe(1);
    expect(toPercentModelNumber(0)).toBe(0);
    expect(toPercentModelNumber(-5)).toBe(-0.05);
  });

  it('round-trips the values a user is likely to type', () => {
    for (const typed of [1, 7, 13, 20, 33.33, 99.99, 100, 250]) {
      expect(toPercentDisplayNumber(toPercentModelNumber(typed))).toBe(typed);
    }
  });

  it('passes non-finite input through untouched', () => {
    expect(toPercentModelNumber(Number.NaN)).toBeNaN();
  });
});

describe('buildNumberFormatSwitchPatch', () => {
  const numberWithAll = {
    numberFormat: 'number',
    keepDecimalDigits: true,
    precision: 2,
    showThousandsSeparator: true,
  };

  it('returns an empty patch when the format does not change', () => {
    expect(buildNumberFormatSwitchPatch(numberWithAll, 'number')).toEqual({});
  });

  it('uses defaults the first time a format is chosen and remembers the previous one', () => {
    const patch = buildNumberFormatSwitchPatch(numberWithAll, 'percent');
    expect(patch).toMatchObject({
      numberFormat: 'percent',
      keepDecimalDigits: false,
      precision: 0,
      showThousandsSeparator: false,
    });
    expect(patch.numberFormatMemory).toEqual({
      number: { keepDecimalDigits: true, precision: 2, showThousandsSeparator: true },
    });
  });

  it('restores each format independently when switching back and forth', () => {
    const toPercent = buildNumberFormatSwitchPatch(numberWithAll, 'percent');
    const percentEdited = { ...numberWithAll, ...toPercent, keepDecimalDigits: true, precision: 1 };

    const backToNumber = buildNumberFormatSwitchPatch(percentEdited, 'number');
    expect(backToNumber).toMatchObject({
      numberFormat: 'number',
      keepDecimalDigits: true,
      precision: 2,
      showThousandsSeparator: true,
    });

    const againPercent = buildNumberFormatSwitchPatch(
      { ...percentEdited, ...backToNumber },
      'percent',
    );
    expect(againPercent).toMatchObject({
      numberFormat: 'percent',
      keepDecimalDigits: true,
      precision: 1,
      showThousandsSeparator: false,
    });
  });

  it('never enables thousands separator for percent even if remembered', () => {
    const patch = buildNumberFormatSwitchPatch(
      {
        ...numberWithAll,
        numberFormatMemory: {
          percent: { keepDecimalDigits: false, precision: 0, showThousandsSeparator: true },
        },
      },
      'percent',
    );
    expect(patch.showThousandsSeparator).toBe(false);
  });

  it('tolerates legacy settings without memory and malformed memory values', () => {
    const legacy = { numberFormat: 'percent', keepDecimalDigits: true, precision: 9 };
    expect(buildNumberFormatSwitchPatch(legacy, 'number')).toMatchObject({
      keepDecimalDigits: false,
      precision: 0,
      showThousandsSeparator: false,
      numberFormatMemory: {
        percent: { keepDecimalDigits: true, precision: 6, showThousandsSeparator: false },
      },
    });
    expect(
      buildNumberFormatSwitchPatch({ ...legacy, numberFormatMemory: 'bad' }, 'number'),
    ).toMatchObject({ keepDecimalDigits: false });
  });
});
