import assert from 'node:assert/strict';
import { test } from 'node:test';
import { blankFilter, boardParams, filterProblem, hasFilter, moreCount, priceText, rowButtons, visibleQuick } from './board-rules';

const act = (key: string, enabled = true, mode: 'direct' | 'request' = 'direct', why?: string) => ({ key, enabled, mode, why });
const self = { id: 0, name: '平台自营', is_platform: true };
const partner = { id: 7, name: '甲伙伴', is_platform: false };

test('什么都没选就不带参数', () => assert.deepEqual(boardParams(blankFilter(), 'all'), {}));
test('价格按元填、按分传；免费付费分开', () => {
  assert.deepEqual(boardParams({ ...blankFilter(), price: 'free', price_min: 1.5, price_max: 20 }, 'all'), { free: 1, price_min: 150, price_max: 2000 });
  assert.deepEqual(boardParams({ ...blankFilter(), price: 'paid' }, 'all'), { free: 0 });
});
test('最低价填 0 要传出去', () => assert.equal(boardParams({ ...blankFilter(), price_min: 0 }, 'all')?.price_min, 0));
test('快捷筛选和高级筛选同时满足', () => {
  assert.deepEqual(boardParams({ ...blankFilter(), owner: 'partner', installs_min: 10 }, 'on_sale'), { owner: 'partner', installs_min: 10, statuses: 'ON_SALE' });
  assert.equal(boardParams({ ...blankFilter(), status: 'DRAFT' }, 'on_sale'), null);
  assert.equal(boardParams({ ...blankFilter(), owner: 'platform' }, 'partner'), null);
  assert.deepEqual(boardParams({ ...blankFilter(), status: 'DRAFT' }, 'draft'), { statuses: 'DRAFT' });
  assert.deepEqual(boardParams({ ...blankFilter(), pending: true }, 'pending'), { pending: '1' });
  assert.deepEqual(boardParams({ ...blankFilter(), issues: ['case'] }, 'material')?.issues, ['case', 'material']);
});
test('平时六个快捷筛选，别的要打开更多条件、并且有数量才出现', () => {
  assert.equal(visibleQuick({ material: 2 }, 'all').length, 6);
  assert.equal(visibleQuick(null, 'all').length, 6);
  assert.deepEqual(visibleQuick({ material: 2, reviewing: 0 }, 'all', true).map((x) => x.key).slice(6), ['material']);
  assert.equal(visibleQuick({ material: 0 }, 'material').length, 7);
});
test('更多条件计数、清空判断、价格顺序', () => {
  assert.equal(moreCount(blankFilter()), 0);
  assert.equal(moreCount({ ...blankFilter(), price_min: 0, deleted: true, tag_ids: [1] }), 3);
  assert.equal(hasFilter(blankFilter(), 'all'), false);
  assert.equal(hasFilter({ ...blankFilter(), q: ' ' }, 'all'), false);
  assert.equal(hasFilter(blankFilter(), 'draft'), true);
  assert.notEqual(filterProblem({ ...blankFilter(), price_min: 5, price_max: 1 }), '');
});
test('平台商品按原型图：在售只有下架；草稿有提交审核、删除', () => {
  assert.deepEqual(rowButtons({ owner: self, actions: [act('off_shelf'), act('list', false)] }).main.map((b) => b.label), ['下架']);
  assert.deepEqual(rowButtons({ owner: self, actions: [act('delete'), act('submit')] }).main.map((b) => b.label), ['提交审核', '删除']);
  assert.deepEqual(rowButtons({ owner: self, actions: [act('delete'), act('list')] }).main.map((b) => b.label), ['上架', '删除']);
});
test('伙伴商品都是申请，删除叫强制删除', () => {
  const r = rowButtons({ owner: partner, actions: [act('off_shelf', true, 'request'), act('delete', true, 'request'), act('emergency_pause', true, 'request'), act('notify_partner', true, 'request')] });
  assert.deepEqual(r.main.map((b) => b.label), ['申请下架', '申请强制删除']);
  assert.deepEqual(r.more.map((b) => b.label), ['紧急暂停', '通知伙伴']);
});
test('平台在售、暂停的商品没有删除，下架后才有', () => {
  const r = rowButtons({ owner: self, status: 'ON_SALE', actions: [act('off_shelf'), act('delete'), act('restore', false), act('edit')] });
  assert.deepEqual(r.main.map((b) => b.key), ['off_shelf']);
  assert.deepEqual(r.more.map((b) => b.key), ['edit']);
  assert.equal(rowButtons({ owner: self, status: 'PAUSED', actions: [act('delete')] }).main.length, 0);
  assert.deepEqual(rowButtons({ owner: self, status: 'OFF_SHELF', actions: [act('delete')] }).main.map((b) => b.key), ['delete']);
});
test('平台商品在等召回审批时，还能直接下架', () => {
  const r = rowButtons({ owner: self, status: 'ON_SALE', pending: { review_id: 1, action: 'PRODUCT_RECALL' }, actions: [act('off_shelf'), act('recall', false, 'request')] });
  assert.deepEqual(r.main.map((b) => b.key), ['off_shelf']);
  assert.equal(r.more.length, 0);
});
test('召回一律要另一个人批，平台商品也一样', () => {
  const b = rowButtons({ owner: self, actions: [act('recall')] }).more[0];
  assert.equal(b.mode, 'request');
  assert.equal(b.label, '申请召回版本');
});
test('不能点的进更多并写原因；有待审批的单时不给别的按钮', () => {
  const r = rowButtons({ owner: self, actions: [act('delete', false, 'direct', '正在打包')] });
  assert.equal(r.main.length, 0);
  assert.equal(r.more[0].why, '正在打包');
  const p = rowButtons({ owner: partner, pending: { review_id: 1, action: 'PRODUCT_OFF_SHELF' }, actions: [act('off_shelf', false, 'request'), act('emergency_pause', true, 'request'), act('pause', false, 'request')] });
  assert.equal(p.main.length, 0);
  assert.deepEqual(p.more.map((b) => b.key), ['emergency_pause']);
});
test('没标价和免费分得开', () => {
  const m = (c: number) => `¥${c / 100}`;
  assert.equal(priceText({ price_cents: null }, m), '未设置');
  assert.equal(priceText({ price_cents: 0 }, m), '免费');
  assert.equal(priceText({ price_cents: 990 }, m), '¥9.9');
});

test('已删除的商品：找回在更多里，没删除的不显示找回', () => {
  const act = (key: string, enabled = true) => ({ key, enabled, mode: 'direct', why: enabled ? '' : '商品没有删除' }) as never;
  const owner = { is_platform: true } as never;
  const gone = rowButtons({ owner, status: 'ARCHIVED', actions: [act('restore')] });
  assert.deepEqual([gone.main.length, gone.more.map((b) => b.key)], [0, ['restore']]);
  assert.equal(rowButtons({ owner, status: 'OFF_SHELF', actions: [act('restore', false)] }).more.length, 0);
});
