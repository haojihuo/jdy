import assert from 'node:assert/strict';
import { test } from 'node:test';
import { choiceDisplayLabel, formatChoiceDisplayText, matchChoiceOption } from './choice-value';

const renamed = [
  { label: '华东区', value: '选项1' },
  { label: '选项2', value: '选项2' },
  { label: '选项3', value: '选项3' },
];

test('stored value matches the option even after the title changes', () => {
  assert.equal(matchChoiceOption(renamed, '选项1')?.label, '华东区');
  assert.equal(choiceDisplayLabel(renamed, '选项1'), '华东区');
  assert.equal(formatChoiceDisplayText(renamed, '选项1'), '华东区');
});

test('a stored current title still displays that title', () => {
  const options = [{ label: '华东区', value: '华东区' }];
  assert.equal(formatChoiceDisplayText(options, '华东区'), '华东区');
});

test('an unmatched stored answer stays visible', () => {
  assert.equal(choiceDisplayLabel(renamed, '选项9'), '选项9');
  assert.equal(formatChoiceDisplayText(renamed, '选项9'), '选项9');
  assert.equal(formatChoiceDisplayText(undefined, '选项2'), '选项2');
  assert.equal(formatChoiceDisplayText(renamed, ''), '');
});

test('multi values map each token to the current title', () => {
  assert.equal(formatChoiceDisplayText(renamed, ['选项1', '选项2']), '华东区, 选项2');
  assert.equal(formatChoiceDisplayText(renamed, '选项1, 选项2'), '华东区, 选项2');
  assert.equal(formatChoiceDisplayText(renamed, '选项1、选项9'), '华东区, 选项9');
});
