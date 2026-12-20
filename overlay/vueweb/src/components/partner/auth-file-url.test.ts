import assert from 'node:assert/strict';
import test from 'node:test';
import { needsAuthFetch, safeDirectSrc } from './auth-file-url';

test('partner file proxy urls need an authenticated fetch', () => {
  assert.equal(needsAuthFetch('/api/v1/partner/files/81'), true);
  assert.equal(needsAuthFetch('/api/v1/partner/files/82?wm=1'), true);
  assert.equal(needsAuthFetch('/api/v1/partner/files/../admin'), false);
  assert.equal(needsAuthFetch('https://cdn.example/a.png'), false);
  assert.equal(needsAuthFetch('//evil.example/api/v1/partner/files/1'), false);
  assert.equal(needsAuthFetch('/api/v1/market/public/site-items/x/shots/1'), false);
  assert.equal(needsAuthFetch(null), false);
});

test('direct src only keeps safe schemes', () => {
  assert.equal(safeDirectSrc('javascript:alert(1)'), '');
  assert.equal(safeDirectSrc('data:image/svg+xml,<svg>'), '');
  assert.equal(safeDirectSrc('http://plain.example/a.png'), '');
  assert.equal(safeDirectSrc('https://cdn.example/a.png'), 'https://cdn.example/a.png');
  assert.equal(safeDirectSrc('/api/v1/market/public/site-items/x/shots/1'), '/api/v1/market/public/site-items/x/shots/1');
  assert.equal(safeDirectSrc('blob:https://h/1'), 'blob:https://h/1');
});
