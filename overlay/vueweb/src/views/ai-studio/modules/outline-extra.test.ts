import assert from 'node:assert/strict';
import { test } from 'node:test';
import { addLaterText, estimateShort, estimateText, laterCount, scaleOptionText, scaleOptions } from './outline-extra';

test('点数预估：没有就不显示，不限额只说消耗，不够时才提醒', () => {
  assert.equal(estimateText(undefined), '');
  assert.equal(estimateText(null), '');
  assert.equal(estimateText({ points: 240, remaining: 500, enough: true }), '预计消耗约 240 点，本月还剩 500 点');
  assert.equal(estimateText({ points: 240.2, remaining: 99.9, enough: false }), '预计消耗约 241 点，本月还剩 99 点');
  assert.equal(estimateText({ points: 240, remaining: null, enough: true }), '预计消耗约 240 点');
  assert.equal(estimateShort({ points: 240, remaining: 500, enough: true }), false);
  assert.equal(estimateShort({ points: 240, remaining: 0, enough: false }), true);
  assert.equal(estimateShort(undefined), false);
});

test('可以继续加的内容：数的是表单，不是模块', () => {
  const form = (name: string) => ({ name, node_type: 'form' as const, purpose: '', needs: [] });
  assert.equal(laterCount(undefined), 0);
  assert.equal(laterCount([
    { module: 'a', name: '甲', expert_id: null, forms: [form('1'), form('2')] },
    { module: 'b', name: '乙', expert_id: 3, forms: [form('3')] },
  ]), 3);
  assert.equal(addLaterText('设备巡检'), '把「设备巡检」加上');
});

test('规模三档：说明里有表单数、页面数（含看板和统计页）、点数、时间；张数一样的只留一个', () => {
  const option = (size: 'lite' | 'standard' | 'full', forms: number, pages: number, points: number, extra = { dashboards: 0, aggregates: 0 }) => ({
    size, label: { lite: '精简', standard: '标准', full: '完整' }[size], forms, pages, points, minutes: 4.5, enough: true, ...extra,
  });
  assert.equal(
    scaleOptionText(option('standard', 52, 75, 312, { dashboards: 8, aggregates: 15 })),
    '52 张表单，约 75 个页面（含 8 个看板、15 个统计页） · 约 312 点 · 约 4.5 分钟',
  );
  assert.equal(scaleOptionText(option('lite', 15, 15, 90)), '15 张表单，约 15 个页面 · 约 90 点 · 约 4.5 分钟');
  assert.deepEqual(scaleOptions(null), []);
  const scale = { current: 'standard' as const, chosen: null, reason: '', remaining: null, options: [option('lite', 15, 26, 90), option('standard', 60, 84, 360), option('full', 60, 84, 360)] };
  assert.deepEqual(scaleOptions(scale).map((o) => o.size), ['lite', 'standard']);
  assert.deepEqual(scaleOptions({ ...scale, options: [option('standard', 40, 50, 240), option('full', 40, 50, 240)] }), []);
});
