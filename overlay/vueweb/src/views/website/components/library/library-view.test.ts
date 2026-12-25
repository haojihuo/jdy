import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { LibraryItemDto, LibrarySetDto } from '@/service/api/website';
import { applyLibraryItem, applyLibrarySet, httpLink, needsLeft, setHint } from './library-view';

const item = (n: number, over: Partial<LibraryItemDto> = {}): LibraryItemDto => ({
  id: `demo-00${n}`, ref: `lib:demo-00${n}`, name: `图${n}`, style: 'demo', style_title: '示例', text: 'light', align: 'center', overlay: 20 + n,
  industries: [], alt: `说明${n}`, retired: false, urls: { pc: '', m: '', thumb: '' }, license: { type: 'own', name: '' }, ...over,
});
const set: LibrarySetDto = { id: 'demo-s01', name: '一套', style: 'demo', style_title: '示例', text: 'light', industries: [], height: 520, interval: 7, items: [item(1), item(2), item(3)] };
const slide = (n: number) => ({ title: `标题${n}`, subtitle: `副${n}`, button: { text: `按钮${n}`, link: 'page:contact' }, image: 'asset:1', image_alt: '旧', text_color: 'dark' });
const words = (s: unknown) => (s as Record<string, unknown>[]).map((x) => [x.title, x.subtitle, JSON.stringify(x.button)]);

test('张数一样：只换图、说明、遮罩、文字颜色、间隔，文字不动', () => {
  const props: Record<string, unknown> = { slides: [slide(1), slide(2), slide(3)], height: 600, overlay: 70, interval: 3, align: 'left' };
  const before = words(props.slides);
  assert.deepEqual(applyLibrarySet(props, set, { fill: true, align: false }), { slides: 3, added: 0, reused: false });
  assert.deepEqual(words(props.slides), before);
  const s = props.slides as Record<string, unknown>[];
  assert.deepEqual(s.map((x) => x.image), ['lib:demo-001', 'lib:demo-002', 'lib:demo-003']);
  assert.deepEqual(s.map((x) => x.image_alt), ['说明1', '说明2', '说明3']);
  assert.ok(s.every((x) => !('text_color' in x)));
  assert.deepEqual([props.overlay, props.interval, props.align, props.height], [23, 7, 'left', 600]);
});

test('现有的多：全部保留、图片循环', () => {
  const props: Record<string, unknown> = { slides: [1, 2, 3, 4, 5].map(slide) };
  const before = words(props.slides);
  assert.deepEqual(applyLibrarySet(props, set, { fill: true, align: true }), { slides: 5, added: 0, reused: true });
  assert.deepEqual(words(props.slides), before);
  assert.equal((props.slides as Record<string, unknown>[])[3].image, 'lib:demo-001');
  assert.equal(props.align, 'center');
});

test('现有的少：补足时沿用已有文字且互不牵连；不补就只换现有的', () => {
  const props: Record<string, unknown> = { slides: [slide(1), slide(2)] };
  assert.deepEqual(applyLibrarySet(props, set, { fill: true, align: false }), { slides: 3, added: 1, reused: false });
  const s = props.slides as { title: string; button: { text: string } }[];
  assert.equal(s[2].title, '标题1');
  s[2].button.text = '改';
  assert.equal(s[0].button.text, '按钮1');
  const one: Record<string, unknown> = { slides: [slide(1)] };
  assert.equal(applyLibrarySet(one, set, { fill: false, align: false }).slides, 1);
  const none: Record<string, unknown> = {};
  assert.equal(applyLibrarySet(none, set, { fill: true, align: false }).slides, 3);
  assert.ok((none.slides as { title: string }[]).every((x) => x.title));
});

test('单张：客户自己写的说明不动，遮罩只加深', () => {
  const props: Record<string, unknown> = { overlay: 30 };
  const own: Record<string, unknown> = { image: 'lib:demo-002', image_alt: '我写的', text_color: 'light' };
  applyLibraryItem(props, own, 'image', item(2), '说明1');
  assert.deepEqual([own.image_alt, props.overlay, 'text_color' in own], ['我写的', 30, false]);
  const auto: Record<string, unknown> = { image: 'lib:demo-002', image_alt: '说明1' };
  applyLibraryItem(props, auto, 'image', item(2, { overlay: 50 }), '说明1');
  assert.deepEqual([auto.image_alt, props.overlay], ['说明2', 50]);
});

test('首屏居中、图适合靠左才提示；没写排版就是靠左，不提示', () => {
  const left = item(1, { align: 'left' });
  assert.equal(needsLeft({ align: 'center' }, 'carousel', 'image', left), true);
  assert.equal(needsLeft({ align: 'center' }, 'single', 'image', left), true);
  assert.equal(needsLeft({ align: 'left' }, 'carousel', 'image', left), false);
  assert.equal(needsLeft({}, 'carousel', 'image', left), false);
  assert.equal(needsLeft({ align: 'center' }, 'carousel', 'image', item(1, { align: 'center' })), false);
  // 视频背景只看封面，别的样式不看封面
  assert.equal(needsLeft({ align: 'center' }, 'video', 'poster', left), true);
  assert.equal(needsLeft({ align: 'center' }, 'video', 'image', left), false);
  assert.equal(needsLeft({ align: 'center' }, 'carousel', 'poster', left), false);
});

test('单张换图不动排版', () => {
  const props: Record<string, unknown> = { align: 'center' };
  applyLibraryItem(props, { image: 'lib:demo-001' }, 'image', item(1, { align: 'left' }), '');
  assert.equal(props.align, 'center');
});

test('提示与链接', () => {
  assert.match(setHint(5, 3, true), /全部保留/);
  assert.match(setHint(1, 3, true), /补到 3 张/);
  assert.match(setHint(1, 3, false), /只换这 1 张/);
  assert.equal(httpLink('javascript:alert(1)'), '');
  assert.equal(httpLink('https://example.org/a'), 'https://example.org/a');
});
