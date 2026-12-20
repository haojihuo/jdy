import assert from 'node:assert/strict';
import { test } from 'node:test';
import { normalizeDisplayName, resolveDisplayUserName } from './display-user-name';

test('???????????????', () => {
  assert.equal(
    resolveDisplayUserName({
      displayName: '????',
      userName: '020008',
      mobile: '18900000008',
    }),
    '????',
  );
});

test('??????????????', () => {
  assert.equal(
    resolveDisplayUserName({
      displayName: '?????',
      userName: '020008',
      mobile: '18900000008',
    }),
    '?????',
  );
  assert.equal(
    resolveDisplayUserName({
      displayName: '????',
      userName: '020008',
    }),
    '????',
  );
});

test('?????????????', () => {
  assert.equal(normalizeDisplayName(null), null);
  assert.equal(normalizeDisplayName(undefined), null);
  assert.equal(normalizeDisplayName(''), null);
  assert.equal(normalizeDisplayName('   '), null);
  assert.equal(
    resolveDisplayUserName({ displayName: '   ', userName: '020008', mobile: '18900000008' }),
    '020008',
  );
  assert.equal(resolveDisplayUserName({ displayName: null, userName: '020008' }), '020008');
});

test('????????????????????', () => {
  assert.equal(
    resolveDisplayUserName({ displayName: null, userName: '  ', mobile: '18900000008' }),
    '18900000008',
  );
  assert.equal(resolveDisplayUserName({}), '?????');
});
