import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { PromptBuiltin, PromptVersion } from '@/service/api/ai-content';
import { compareItems, compareSides, effectiveText, parseCompanyIds, parseJsonObject, placeholderCheck, versionStatusMeta } from './prompt-view';

const builtin: PromptBuiltin = { system: 'SYS {{intent}}', user: 'USER', options: {}, error: null };

function version(over: Partial<PromptVersion>): PromptVersion {
  return {
    id: 1, version: 1, name: 'v1', status: 'draft', system_prompt: '', user_prompt_tpl: null, json_schema: null, model: null,
    use_reasoner: false, company_ids: null, note: null, created_by: null, updated_by: null, created_at: null, updated_at: null,
    activated_at: null, activated_by: null, pending: false, editable: true, deletable: true, ...over,
  };
}

test('parseCompanyIds: separators, dedupe, sort, errors', () => {
  assert.deepEqual(parseCompanyIds('5, 3，3\n12、7'), { ids: [3, 5, 7, 12], error: null });
  assert.match(parseCompanyIds('3, abc').error ?? '', /abc/);
  assert.match(parseCompanyIds('0').error ?? '', /0/);
  assert.ok(parseCompanyIds('  ').error);
  assert.ok(parseCompanyIds(Array.from({ length: 201 }, (_, i) => i + 1).join(',')).error);
});

test('effectiveText and status meta', () => {
  assert.equal(effectiveText({ effective: { full: null, gray: null } }), '内置版');
  const brief = { id: 2, version: 3, name: 'x', company_ids: [1, 2], activated_at: null };
  assert.equal(effectiveText({ effective: { full: null, gray: brief } }), '内置版；灰度 v3（2 家）');
  assert.equal(versionStatusMeta('gray').label, '灰度中');
  assert.equal(versionStatusMeta('draft').label, '草稿');
});

test('compare: empty fields fall back to builtin; identical sides give no diff', () => {
  const sides = compareSides({ builtin, versions: [version({}), version({ id: 2, version: 2, system_prompt: 'NEW', model: 'deepseek-chat' })] });
  assert.equal(sides.length, 3);
  assert.equal(sides[1].system, 'SYS {{intent}}');
  assert.deepEqual(compareItems(sides[0], sides[1]), []);
  const diff = compareItems(sides[0], sides[2]);
  assert.deepEqual(diff.map(d => d.key), ['system', 'model']);
});

test('placeholderCheck and parseJsonObject', () => {
  assert.deepEqual(placeholderCheck('{{ intent }} {{x.y}} {{intent}}', ['intent']), { used: ['intent', 'x.y'], unknown: ['x.y'] });
  assert.deepEqual(parseJsonObject(''), { value: null, error: null });
  assert.deepEqual(parseJsonObject('{"a":1}'), { value: { a: 1 }, error: null });
  assert.ok(parseJsonObject('[1]').error);
  assert.ok(parseJsonObject('{').error);
});
