import assert from 'node:assert/strict';
import test from 'node:test';
import { conditionText, defaultRuleName, labelsToTokens, listText, matchField, opNeedsValue, opsForType, recapText, tokenLabels, tokensToLabels } from './automation-text';

const field = (id: string, label: string, type: string) => ({ id, label, type, readonly: false, required: false, writable: true });

test('提交后按条件生成并通知，一句话说全', () => {
  assert.equal(
    recapText({
      source: '甲表',
      when: 'submitted',
      conditions: [
        { label: '级别', op: 'eq', value: '高' },
        { label: '数量', op: 'gte', value: '3' },
      ],
      generate: { target: '乙表', byRow: false, subform: '', draft: false },
      notify: { to: ['张三', '提交人'] },
    }),
    '每当有人提交一张「甲表」，如果「级别」等于「高」，并且「数量」大于或等于「3」，系统就自动生成一张「乙表」，并给张三、提交人发一条站内通知。',
  );
});

test('按行、草稿、手工、没选完整', () => {
  const base = { source: '甲表', conditions: [], notify: null };
  assert.equal(
    recapText({ ...base, when: 'manual', generate: { target: '乙表', byRow: true, subform: '明细', draft: true } }),
    '有人在「甲表」列表里勾选记录、点「生成单据」时，就按「明细」每一行生成一张「乙表」草稿。',
  );
  assert.match(recapText({ ...base, when: 'submitted', generate: null }), /还没选做什么/);
  assert.match(recapText({ ...base, when: 'submitted', generate: null, notify: { to: [] } }), /还没选通知谁/);
});

test('比法按字段类型给', () => {
  assert.equal(opsForType('number').length, 8);
  assert.deepEqual(opsForType('select'), ['eq', 'ne', 'empty', 'not_empty']);
  assert.deepEqual(opsForType('date_time'), ['not_empty', 'empty']);
  assert.equal(opNeedsValue('gt'), true);
  assert.equal(opNeedsValue(''), false);
  assert.equal(conditionText('备注', 'empty', ''), '「备注」没有填');
});

test('同名同类型优先，标点空格不影响，类型对不上不配', () => {
  const same = (a: string, b: string) => a === b || (a === 'number' && b === 'input_text');
  const list = [field('1', '数量', 'number'), field('2', '数量', 'input_text'), field('3', '联系 电话', 'input_text')];
  assert.equal(matchField(field('t', '数量', 'input_text'), list, same)?.id, '2');
  assert.equal(matchField(field('t', '数量', 'number'), list, same)?.id, '1');
  assert.equal(matchField(field('t', '联系电话', 'input_text'), list, same)?.id, '3');
  assert.equal(matchField(field('t', '联系电话', 'number'), list, same), undefined);
});

test('名称太多只念几个，默认名称不超过 60 字', () => {
  assert.equal(listText(['甲', '乙', '丙', '丁']), '甲、乙、丙 等 4 个');
  assert.equal(defaultRuleName({ source: '甲表', when: 'submitted', generate: null, notify: { to: [] } }), '甲表提交后发通知');
  assert.ok(defaultRuleName({ source: '很'.repeat(80), when: 'approved', generate: null, notify: null }).length <= 60);
});

test('通知里的字段：名称和 id 来回换，重名分得开，删掉的字段认得出', () => {
  const labels = tokenLabels([
    { id: 'f1', label: '标题' },
    { id: 'f2', label: '标题' },
    { id: 'f3', label: '数{量}' },
  ]);
  const shown = tokensToLabels('新单 {{f1}} / {{ f2 }} / {{f3}}', labels);
  assert.equal(shown, '新单 {{标题}} / {{标题（2）}} / {{数量}}');
  assert.deepEqual(labelsToTokens(shown, labels), { text: '新单 {{f1}} / {{f2}} / {{f3}}', unknown: [] });
  assert.equal(tokensToLabels('{{gone}}', labels), '{{已删除的字段}}');
  assert.deepEqual(labelsToTokens('{{已删除的字段}} {{乱写}}', labels).unknown, ['已删除的字段', '乱写']);
});
