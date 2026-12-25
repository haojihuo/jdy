import { describe, expect, it } from 'vitest';
import { formulaFunctionError } from '@/views/form-designer/utils/formula-syntax';
import { describeUnsupportedDataFactoryFunctions } from '../constants/formulaFunctionCatalog';
import { collectFormulaInputIssues, evaluateFormula } from './cleanNodePreview';

/** 手算好的结果，和服务端 tests/Fixtures/formula-hand-cases.json 是同一份 */
// prettier-ignore
const CASES: [string, unknown][] = [
  ["ROUND([甲]/3,0)+1", 3],
  ["IF([甲]>1,ROUND([甲]/3,0)+1,0)", 3],
  ["IF([甲]>1,ROUND([甲]/3,0)-1,0)", 1],
  ["IF([甲]>1,ROUND([甲]/3,0)*3,0)", 6],
  ["IF([甲]>1,ROUND([甲]/3,0)/2,0)", 1],
  ["IF([甲]>1,ROUND([甲]/3,0)-1-SUM([乙],1),0)", -2],
  ["IF([甲]>1,IF([乙]>1,SUM([甲],1)/2,0)+3,0)", 7],
  ["IFS([甲]>1,MAX([甲],[乙])*2+1,[甲]<=1,0)", 15],
  ["CONCAT(\"共\",SUM([甲],1)*2)", "共16"],
  ["CONCAT(LEFT(\"ab\",1),\"-\",LEN(\"ab\")-1)", "a-1"],
  ["IF([甲]>1,IF(ISEMPTY([空]),0,[空])+2,9)", 2],
  ["IF([甲]>1,IF(ISEMPTY([乙]),0,[乙])+2,9)", 4],
  ["MOD(SUM([甲],1),3)", 2],
  ["MOD([甲],SUM([乙],1))", 1],
  ["INT(SUM([甲],1)/3)", 2],
  ["INT(ROUND([甲]/2,1))", 3],
  ["INT(ABS(-7)/2)", 3],
  ["POWER(SUM([乙],1),2)", 9],
  ["SQRT(SUM([甲],2))", 3],
  ["LOG(SUM([甲],3),10)", 1],
  ["CEILING(SUM([甲],1),5)", 10],
  ["FIXED(SUM([甲],1)/3,1)", "2.7"],
  ["LARGE(SUM([甲],1),[乙],1)", 8],
  ["SMALL(SUM([甲],1),[乙],1)", 2],
  ["INT(IF([甲]>1,7.9,0))", 7],
  ["INT([甲]/2)", 3],
  ["LEFT(\"abcdef\",LEN(\"xyz\"))", "abc"],
  ["MID(\"abcdef\",LEN(\"x\")+1,LEN(\"xyz\")-1)", "bc"],
  ["SUM([甲],1)>3", true],
  ["SUM([甲],1)>30", false],
  ["SUM([甲],1)>=8", true],
  ["SUM([甲],1)<8", false],
  ["SUM([甲],1)<=8", true],
  ["SUM([甲],1)=8", true],
  ["SUM([甲],1)==8", true],
  ["SUM([甲],1)!=8", false],
  ["SUM([甲],1)<>8", false],
  ["IF([甲]>1,SUM([甲],1)>3,0)", true],
  ["1+SUM([甲],1)>8", true],
  ["3<SUM([甲],1)", true],
  ["(SUM([甲],1)>3)", true],
  ["IF([甲]>1,SUM([甲],1)+1>9,0)", false],
  ["CONCAT(\"结果\",SUM([甲],1)>3)", "结果true"],
  ["IF(SUM([甲],1)>3,\"大\",\"小\")", "大"],
  ["LEFT(\"abc\",1)=\"a\"", true],
  ["AND(SUM([甲],1)>3,[乙]>1)", true],
  ["LEFT(\"abc\",1)&\"x\"", ""],
  ["[甲]&[乙]", ""],
  ["CONCAT(\"a&b\",[甲])", "a&b7"],
  ["CONCAT([a&b],1)", "91"],
  ["CONCAT(\"a\")+", "a"],
  ["IF([甲]>1,CONCAT(\"a\")+,0)", "a"],
  ["IF([甲]>1,CONCAT(\"张三\",\"\")+\"级\",0)", "张三"],
  ["ISEMPTY(TRIM([空])-1)", true],
  ["SUM([甲>乙],1)+1", 6],
  ["IF([甲]>1,SUM([甲>乙],1)+1,0)", 6],
];
const ROW = { 甲: 7, 乙: 2, 空: '', '甲>乙': 4, 'a&b': 9 };

describe('函数后面接着算', () => {
  it.each(CASES)('%s = %s', (formula, want) => {
    const got = evaluateFormula(formula, ROW, { resultType: 'number' });
    if (typeof want === 'number') expect(got).toBeCloseTo(want, 9);
    else expect(got).toBe(want);
  });

  it('用 & 连接文字：设置时拦下，运行时留空并提示', () => {
    expect(formulaFunctionError('[甲]&"元"')).toContain('请改用 CONCAT');
    expect(formulaFunctionError('CONCAT("a&b",[a&b])')).toBe('');
    expect(describeUnsupportedDataFactoryFunctions('[甲]&"元"')).toContain('请改用 CONCAT');
    expect(describeUnsupportedDataFactoryFunctions('CONCAT("a&b",[a&b])')).toBe('');
    expect(
      collectFormulaInputIssues(() => evaluateFormula('[甲]&"元"', ROW, { resultType: 'number' })),
    ).toEqual(['公式里不支持用 & 连接文字，请改用 CONCAT。']);
  });
});
