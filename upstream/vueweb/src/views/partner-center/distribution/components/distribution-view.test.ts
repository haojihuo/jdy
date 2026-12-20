import assert from 'node:assert/strict';
import test from 'node:test';
import { absoluteLink, distLandTarget, estimateText, posterLines, productDetailTarget, rateError } from './distribution-view';

test('absolute link only for http(s) and in-site paths', () => {
  assert.equal(absoluteLink('/app-market/detail?code=A&dist=x', 'https://h.example/'), 'https://h.example/app-market/detail?code=A&dist=x');
  assert.equal(absoluteLink('https://a.example/x', 'https://h.example'), 'https://a.example/x');
  assert.equal(absoluteLink('javascript:alert(1)', 'https://h.example'), '');
  assert.equal(absoluteLink('//evil.example/x', 'https://h.example'), '');
});

test('poster lines wrap and truncate', () => {
  assert.deepEqual(posterLines('海洋商务主题', 4), ['海洋商务', '主题']);
  const l = posterLines('一二三四五六七八九十一二三', 4);
  assert.equal(l.length, 3);
  assert.ok(l[2].endsWith('…'));
});

test('rate validation and estimate', () => {
  assert.equal(rateError(0), '');
  assert.equal(rateError(30), '');
  assert.notEqual(rateError(31), '');
  assert.notEqual(rateError(-1), '');
  assert.notEqual(rateError(12.5), '');
  assert.equal(estimateText(3184, 19900, 20), '约 ¥31.84');
  assert.equal(estimateText(null, 19900, 20), '最多 ¥39.80');
  assert.equal(estimateText(null, 19900, 0), '—');
});

test('dist land target: only valid code / id pass through', () => {
  assert.deepEqual(distLandTarget('12', 'abcdefghij123456'), { path: '/app-market/detail', query: { code: '12', dist: 'abcdefghij123456' } });
  assert.deepEqual(distLandTarget('12', 'ABCDEFGHIJ123456'), { path: '/app-market/detail', query: { code: '12', dist: 'abcdefghij123456' } });
  assert.deepEqual(distLandTarget('12', 'bad"><script>'), { path: '/app-market/detail', query: { code: '12' } });
  assert.deepEqual(distLandTarget('12', ['abcdefghij123456']), { path: '/app-market/detail', query: { code: '12' } });
  assert.deepEqual(distLandTarget('0', 'abcdefghij123456'), { path: '/', query: {} });
  assert.deepEqual(distLandTarget('1;drop', 'abcdefghij123456'), { path: '/', query: {} });
});

test('FD7: detail target prefers product_code, falls back to numeric id', () => {
  assert.deepEqual(productDetailTarget('com.p9.gallery', 12), { path: '/app-market/detail', query: { code: 'com.p9.gallery' } });
  assert.deepEqual(productDetailTarget('', 12), { path: '/app-market/detail', query: { code: '12' } });
  assert.deepEqual(productDetailTarget(undefined, '7'), { path: '/app-market/detail', query: { code: '7' } });
  assert.deepEqual(productDetailTarget('bad code"><', 12), { path: '/app-market/detail', query: { code: '12' } });
  assert.equal(productDetailTarget('', 0), null);
  assert.equal(productDetailTarget('../x', 'abc'), null);
});
