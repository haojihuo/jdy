import { describe, expect, it } from 'vitest';
import { readDefaultFormulaText, readDefaultMode } from './default-value-utils';

const CONFIGURED_LINKAGE = {
  sourceSystemId: 7,
  sourceColumnId: 9,
  sourceFieldId: 'field_source_name',
};

describe('readDefaultFormulaText', () => {
  it('prefers defaultFormulaText over the legacy formulaText', () => {
    expect(
      readDefaultFormulaText({
        defaultFormulaText: 'LEN([商品名称])',
        formulaText: 'LEN([旧字段])',
      }),
    ).toBe('LEN([商品名称])');
  });

  it('falls back to the legacy formulaText when defaultFormulaText is empty', () => {
    // 独立公式入口已下线，其历史数据只存在 formulaText
    expect(readDefaultFormulaText({ defaultFormulaText: '', formulaText: 'LEN([商品名称])' })).toBe(
      'LEN([商品名称])',
    );
  });

  it('normalizes brace refs written by the legacy editor into bracket refs', () => {
    expect(readDefaultFormulaText({ formulaText: '{数字1}+{数字3}' })).toBe('[数字1]+[数字3]');
  });

  it('returns empty string when neither field carries a formula', () => {
    expect(readDefaultFormulaText({ defaultMode: 'custom', defaultValue: 'abc' })).toBe('');
    expect(readDefaultFormulaText(undefined)).toBe('');
  });
});

describe('readDefaultMode', () => {
  it('reports formula for a legacy formula left under the placeholder custom mode', () => {
    // 新建字段会写入 defaultMode: 'custom'，不该盖掉已配置的遗留公式
    expect(
      readDefaultMode({
        defaultMode: 'custom',
        defaultValue: '',
        formulaText: 'LEN([商品名称])',
      }),
    ).toBe('formula');
  });

  it('keeps custom when the custom default value is actually filled', () => {
    expect(
      readDefaultMode({
        defaultMode: 'custom',
        defaultValue: '固定值',
        formulaText: 'LEN([商品名称])',
      }),
    ).toBe('custom');
  });

  it('keeps formula mode even when the formula text is still empty', () => {
    expect(readDefaultMode({ defaultMode: 'formula', defaultFormulaText: '' })).toBe('formula');
  });

  it('reports linkage only once the linkage is configured', () => {
    expect(readDefaultMode({ defaultMode: 'linkage', defaultLinkage: null })).toBe('linkage');
    expect(readDefaultMode({ defaultMode: 'linkage', defaultLinkage: CONFIGURED_LINKAGE })).toBe(
      'linkage',
    );
    expect(
      readDefaultMode({
        defaultMode: 'custom',
        defaultValue: '',
        defaultLinkage: CONFIGURED_LINKAGE,
      }),
    ).toBe('linkage');
  });

  it('treats an empty array custom default as unconfigured', () => {
    expect(readDefaultMode({ defaultMode: 'custom', defaultValue: [] })).toBe('custom');
    expect(
      readDefaultMode({ defaultMode: 'custom', defaultValue: [], formulaText: 'LEN([商品名称])' }),
    ).toBe('formula');
  });

  it('reports none when nothing is configured and no mode was written', () => {
    expect(readDefaultMode({})).toBe('none');
    expect(readDefaultMode(undefined)).toBe('none');
  });
});
