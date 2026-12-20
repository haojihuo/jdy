import assert from 'node:assert/strict';
import test from 'node:test';
import { RICH_ATTRS, RICH_TAGS, SAFE_HREF, looksLikeHtml } from './market-rich-text-rules';

test('html detection', () => {
  assert.equal(looksLikeHtml('<p>覆盖隐患排查</p><ul><li>a</li></ul>'), true);
  assert.equal(looksLikeHtml('<h3>标题</h3>'), true);
  assert.equal(looksLikeHtml('第一行\n第二行 a<b 比较'), false);
  assert.equal(looksLikeHtml(''), false);
  assert.equal(looksLikeHtml(null), false);
});

test('whitelist excludes dangerous tags and attrs', () => {
  for (const t of ['script', 'img', 'iframe', 'style', 'form', 'svg', 'object', 'embed', 'input']) assert.equal(RICH_TAGS.includes(t), false, t);
  for (const a of ['style', 'onerror', 'onclick', 'src', 'srcdoc']) assert.equal(RICH_ATTRS.includes(a), false, a);
});

test('only https and in-site links', () => {
  assert.equal(SAFE_HREF.test('https://a.example/x'), true);
  assert.equal(SAFE_HREF.test('/app-market/home'), true);
  assert.equal(SAFE_HREF.test('//evil.example'), false);
  assert.equal(SAFE_HREF.test('javascript:alert(1)'), false);
  assert.equal(SAFE_HREF.test('data:text/html,1'), false);
  assert.equal(SAFE_HREF.test('http://plain.example'), false);
});
