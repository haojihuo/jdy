// jdy2-g6: 数据工厂函数面板只列后端算得了的函数；用了算不了的要报出来
import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  DATA_FACTORY_FUNCTION_CATALOG,
  DATA_FACTORY_SERVER_FUNCTIONS,
  FORMULA_FUNCTION_CATALOG,
  describeUnsupportedDataFactoryFunctions,
  findUnsupportedDataFactoryFunctions,
} from './formulaFunctionCatalog';

test('数据工厂面板只含后端支持的函数，表单用的完整目录不变', () => {
  const names = DATA_FACTORY_FUNCTION_CATALOG.flatMap((c) => c.items.map((fn) => fn.name));
  assert.ok(names.length > 30);
  for (const name of names) assert.ok(DATA_FACTORY_SERVER_FUNCTIONS.has(name), name);
  for (const name of ['NETWORKDAYS', 'DATEDELTA', 'DAYS', 'TEXT'])
    assert.ok(!names.includes(name), name);
  const full = FORMULA_FUNCTION_CATALOG.flatMap((c) => c.items.map((fn) => fn.name));
  assert.ok(full.includes('NETWORKDAYS'));
});

test('找出算不了的函数：引号里和 [字段] 里的不算', () => {
  assert.deepEqual(findUnsupportedDataFactoryFunctions('ROUND(SUM([a],[b]),2)'), []);
  assert.deepEqual(
    findUnsupportedDataFactoryFunctions('days([到期],[开始])+NETWORKDAYS([a],[b])+DAYS(1,2)'),
    ['DAYS', 'NETWORKDAYS'],
  );
  assert.deepEqual(findUnsupportedDataFactoryFunctions('CONCAT("TEXT(", [WEEKNUM(备注)])'), []);
  assert.equal(describeUnsupportedDataFactoryFunctions('IF([a]>1,1,0)'), '');
  assert.match(describeUnsupportedDataFactoryFunctions('TEXT([a])'), /TEXT/);
});
