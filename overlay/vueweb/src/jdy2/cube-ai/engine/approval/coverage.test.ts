import assert from 'node:assert/strict';
import { test } from 'node:test';
import { coverageProblem, fallbackRules, hasUnattendedPath, isFallback } from './coverage';

const rule = (operator: string, value = '', value2 = '', extra = {}) =>
  ({ id: 'r', fieldId: 'f', fieldLabel: '金额', fieldType: 'number', isSubfield: false, operator, value, value2, ...extra }) as any;
const branch = (name: string, priority: number, logic: 'all' | 'any', rules: any[], isDefault = false) =>
  ({ id: name, name, priority, isDefault, condition: { logic, rules }, children: [] }) as any;
const cond = (...branches: any[]) => ({ id: 'c', type: 'condition', name: '金额', branches }) as any;
const rest = (priority = 2, extra = {}) =>
  branch('其他情况', priority, 'any', fallbackRules('f').map((r) => rule(r.op, '', '', extra)));
const big = branch('大额', 1, 'all', [rule('gt', '5000')]);

test('兜底分支：为空 或 不为空', () => {
  assert.equal(coverageProblem(cond(big, rest())), null);
  assert.ok(!isFallback({ ...rest(), condition: { ...rest().condition, logic: 'all' } }));
});
test('子表字段没有行时两条都不成立，不能兜底', () => {
  assert.ok(!isFallback(rest(2, { isSubfield: true })));
});
test('大于 5000 和 小于等于 5000：没填金额就没人接', () => {
  assert.match(coverageProblem(cond(big, branch('小额', 2, 'all', [rule('lte', '5000')])))!, /没有照顾到所有情况/);
});
test('补上「或为空」就齐了；大于和小于会漏掉正好 5000', () => {
  assert.equal(coverageProblem(cond(big, branch('小额', 2, 'any', [rule('lte', '5000'), rule('empty')]))), null);
  assert.ok(coverageProblem(cond(big, branch('小额', 2, 'any', [rule('lt', '5000'), rule('empty')]))));
});
test('单选字段：列不全会漏掉以后新加的选项', () => {
  const s = { fieldType: 'select' };
  assert.ok(coverageProblem(cond(branch('a', 1, 'all', [rule('eq', '甲', '', s)]), branch('b', 2, 'all', [rule('eq', '乙', '', s)]))));
  assert.equal(coverageProblem(cond(branch('a', 1, 'all', [rule('eq', '甲', '', s)]), branch('b', 2, 'all', [rule('ne', '甲', '', s)]))), null);
});
test('兜底排在前面，后面的永远轮不到', () => {
  assert.match(coverageProblem(cond(rest(1), { ...big, priority: 2 }))!, /永远轮不到/);
});
test('没设条件的分支', () => {
  assert.match(coverageProblem(cond(big, branch('条件2', 2, 'all', [])))!, /还没有设条件/);
});
test('上游自带的默认分支也认', () => {
  assert.equal(coverageProblem(cond(big, branch('其它情况', 2, 'all', [], true))), null);
});
test('有没有一条路没人审批', () => {
  const node = { type: 'approval' } as any;
  assert.ok(hasUnattendedPath([cond(big, rest())]));
  assert.ok(!hasUnattendedPath([node, cond(big, rest())]));
});
test('互为反面的两条条件也算齐，和后端启用检查同一口径', () => {
  const m = { fieldType: 'text' };
  const pair = (a: any, b: any) => coverageProblem(cond(branch('a', 1, 'all', a), branch('b', 2, 'all', b)));
  const has = rule('contains', '急', '', m);
  const not = rule('notContains', '急', '', m);
  assert.equal(pair([has], [not]), null);
  assert.ok(pair([has], [rule('notContains', '缓', '', m)]), '比的不是同一个值');
  assert.ok(pair([has, rule('gt', '1')], [not]), '同时还要满足别的条件');
  assert.ok(pair([has], [{ ...not, fieldId: 'g' }]), '不是同一个字段');
  assert.ok(pair([{ ...has, isSubfield: true }], [{ ...not, isSubfield: true }]), '子表没有行时都不成立');
});
