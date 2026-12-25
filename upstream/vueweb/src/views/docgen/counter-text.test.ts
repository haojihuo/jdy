import assert from 'node:assert/strict';
import test from 'node:test';
import { batchDeleteText, counterExample, counterSentence, deltaText, isPlainNumber, numText, shortageText, voidChoice } from './counter-text';

const line = { sign: '-' as const, amountLabel: '数量', amountConst: '', refLabel: '物品', target: '档案', number: '余量' };

test('数字去掉多余的零，不丢精度', () => {
  assert.equal(numText('1.500000'), '1.5');
  assert.equal(numText('100.000000'), '100');
  assert.equal(numText('100'), '100');
  assert.equal(numText('-0.000000'), '0');
  assert.equal(numText('123456789012345678.123456'), '123456789012345678.123456');
  assert.equal(deltaText('5.0'), '+5');
  assert.equal(deltaText('-5.0'), '-5');
  assert.equal(deltaText(0), '0');
  assert.ok(isPlainNumber('0.5') && !isPlainNumber('1e5') && !isPlainNumber(''));
});

test('一句话复述', () => {
  assert.equal(
    counterSentence({ source: '甲表', each: '明细', conditions: [{ label: '状态', op: 'ne', value: '作废' }], lines: [line], exceed: 'block' }),
    '每当有人提交一张「甲表」，如果「状态」不等于「作废」，「明细」每一行都把「档案」里「物品」对应那一条的「余量」减去「数量」。不够时不让提交。',
  );
  assert.match(counterSentence({ source: '甲表', each: '', conditions: [], lines: [{ ...line, target: '', number: '' }], exceed: null }), /还没选哪张表/);
});

test('例子里的数对得上', () => {
  assert.deepEqual(counterExample(line, { min: '0', exceed: 'block', tell: false }), [
    '假设「余量」现在是 100。单子上填 5，提交后变成 95。',
    '后来把 5 改成 3，自动变成 97。',
    '单子删了，变回 100。',
    '如果只剩 2，还差 3：不让提交，只告诉填表人这一项不够。',
  ]);
  assert.match(counterExample(line, { min: '0', exceed: 'block', tell: true })[3], /告诉填表人还剩多少、差多少。$/);
  assert.match(counterExample(line, { min: '10', exceed: 'block', tell: false })[3], /只剩 12、最低要留 10，还差 3/);
  const plus = counterExample({ ...line, sign: '+', amountConst: '1' }, { min: '0', exceed: 'block', tell: false });
  assert.deepEqual(plus, ['假设「余量」现在是 20。单子上固定算 1，提交后变成 21。', '单子删了，变回 20。']);
});

test('不够时默认只说哪个不够，给了数才说还剩多少、差多少', () => {
  assert.equal(shortageText({ row: 2, target: '某某', field: '余量', available: '3.000000', need: '5', short: '2.0' }), '第 2 行「某某」的「余量」不够：还剩 3，这次要 5，差 2');
  assert.equal(shortageText({ target: '某某', available: 0, need: 1, short: 1 }), '「某某」不够：还剩 0，这次要 1，差 1');
  assert.equal(shortageText({ row: 1, target: '某某' }), '第 1 行「某某」不够');
  assert.equal(shortageText({ message: '原话' }), '原话');
  assert.equal(shortageText({ out: false, row: 1, target: '某某', field: '余量', available: '3', need: '9', short: '6' }), '第 1 行「某某」的「余量」会超过上限：最多还能加 3，这次要加 9，多出 6');
  assert.equal(shortageText({ out: false, row: 1, target: '', field: '余量' }), '第 1 行的「余量」会超过上限');
  assert.equal(shortageText({ row: 1, target: '', field: '余量' }), '第 1 行的「余量」不够');
  assert.equal(shortageText({ row: 0, target: '', field: '余量', available: '1', need: '2', short: '1' }), '「余量」不够：还剩 1，这次要 2，差 1');
});

test('认出带作废选项的字段', () => {
  const f = (options: string[] | null) => ({ id: 'x', label: '状态', type: 'select', options });
  assert.equal(voidChoice([f(null), f(['正常', '已作废'])])?.option, '已作废');
  assert.equal(voidChoice([f(['正常'])]), null);
});

test('批量删除说清删了几条、哪几条没删、为什么', () => {
  assert.equal(batchDeleteText(3, 0, [{ name: '「A-2」', reason: '「库存」不够' }]), '已删除 2 条。\n没有删成的 1 条：\n「A-2」：「库存」不够');
  assert.equal(batchDeleteText(2, 1, []), '已删除 2 条，其中 1 条的数量稍后会自动算好，不用再删。');
  assert.equal(batchDeleteText(1, 0, [{ name: '第 1 行', reason: '稍后再试' }]), '一条都没有删除。\n没有删成的 1 条：\n第 1 行：稍后再试');
  assert.match(batchDeleteText(12, 0, Array.from({ length: 11 }, (_, i) => ({ name: `「${i}」`, reason: '不够' }))), /还有 1 条$/);
});
