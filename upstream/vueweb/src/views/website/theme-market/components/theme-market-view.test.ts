import assert from 'node:assert/strict';
import test from 'node:test';
import type { MarketItem } from '@/service/api/site-market';
import { licenseTag, primaryAction, priceText, swatches, yuan } from './theme-market-view';

function item(over: Partial<MarketItem> = {}): MarketItem {
  return {
    kind: 'theme', key: 'p9-ocean', title: '海洋', summary: '', cover: null, screenshots: [], owner: 'partner:9', owner_name: '九号',
    official: false, price_mode: 'paid', price_from_cents: 19900, pricing_mode: null, category: '', industry: [], rating: null, sales: null,
    version: '', product_code: 'P9', product_id: 1, variants: [], previewable: true, license: { need: true, state: 'NONE', expires_at: null },
    applied: false, in_editor: false, ...over,
  };
}

test('price text', () => {
  assert.equal(yuan(19900), '¥199');
  assert.equal(yuan(1990), '¥19.90');
  assert.equal(priceText(item()), '¥199 起');
  assert.equal(priceText(item({ price_mode: 'free' })), '免费领取');
  assert.equal(priceText(item({ official: true, license: { need: false, state: 'FREE', expires_at: null } })), '官方免费');
});

test('primary action follows license and kind', () => {
  assert.equal(primaryAction(item()), 'buy');
  assert.equal(primaryAction(item({ price_mode: 'free' })), 'claim');
  assert.equal(primaryAction(item({ license: { need: true, state: 'EXPIRED', expires_at: '2026-01-01' } })), 'renew');
  assert.equal(primaryAction(item({ product_code: null })), 'unavailable');
  const own = { need: true, state: 'ACTIVE' as const, expires_at: null };
  assert.equal(primaryAction(item({ license: own })), 'apply');
  assert.equal(primaryAction(item({ license: own, applied: true })), 'using');
  assert.equal(primaryAction(item({ license: own, previewable: false })), 'unavailable');
  assert.equal(primaryAction(item({ kind: 'section', license: own })), 'add-to-editor');
  assert.equal(primaryAction(item({ kind: 'section', license: own, in_editor: true })), 'in-editor');
});

test('license tag and swatches', () => {
  assert.equal(licenseTag({ need: false, state: 'FREE', expires_at: null }), null);
  assert.equal(licenseTag({ need: true, state: 'EXPIRED', expires_at: null })?.type, 'danger');
  assert.match(licenseTag({ need: true, state: 'ACTIVE', expires_at: '2027-03-01T00:00:00Z' })!.text, /2027-03-01/);
  assert.deepEqual(swatches({ a: '#fff', b: 'url(x)', c: '#123456' }), ['#fff', '#123456']);
});
