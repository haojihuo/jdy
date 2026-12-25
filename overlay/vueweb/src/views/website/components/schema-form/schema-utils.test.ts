/**
 * 企业官网 S3：schema-utils 单测（node --test，tsx 运行；tsconfig 已排除 *.test.ts）。
 *   npx tsx --test src/views/website/components/schema-form/schema-utils.test.ts
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import type { JsonSchema } from '@/service/api/website';
import {
  defaultValue,
  enumOptions,
  fieldWidget,
  fillDefaults,
  isSafeImage,
  isSafeLink,
  isSafeMedia,
  isSafeSiteLink,
  orderedKeys,
  textChanges,
  validateValue,
} from './schema-utils';

const hero: JsonSchema = {
  type: 'object',
  required: ['title'],
  properties: {
    title: { type: 'string', title: '大标题', maxLength: 30 },
    subtitle: { type: 'string', maxLength: 200 },
    image: { type: 'string', format: 'image' },
    body: { type: 'string', 'x-widget': 'richtext', maxLength: 10 },
    color: { type: 'string', format: 'color' },
    button: { type: 'object', properties: { text: { type: 'string' }, link: { type: 'string', format: 'site-link' } } },
    align: { type: 'string', enum: ['left', 'center'], 'x-enumNames': ['左', '中'] },
    items: { type: 'array', minItems: 1, maxItems: 3, items: { type: 'object', properties: { name: { type: 'string' } } } },
    tags: { type: 'array', items: { type: 'string' } },
    count: { type: 'integer', minimum: 1, maximum: 9 },
    show: { type: 'boolean' },
    file: { type: 'string', format: 'media' },
  },
} as unknown as JsonSchema;

const p = (k: string) => (hero.properties as Record<string, JsonSchema>)[k];

test('fieldWidget 按 schema 推断控件', () => {
  assert.equal(fieldWidget(p('title')), 'text');
  assert.equal(fieldWidget(p('subtitle')), 'textarea');
  assert.equal(fieldWidget(p('image')), 'image');
  assert.equal(fieldWidget(p('body')), 'richtext');
  assert.equal(fieldWidget(p('color')), 'color');
  assert.equal(fieldWidget(p('button')), 'object');
  assert.equal(fieldWidget(p('align')), 'radio');
  assert.equal(fieldWidget(p('items')), 'list');
  assert.equal(fieldWidget(p('tags')), 'tags');
  assert.equal(fieldWidget(p('count')), 'number');
  assert.equal(fieldWidget(p('show')), 'switch');
  assert.equal(fieldWidget(p('file')), 'file');
  assert.equal(fieldWidget({ type: 'string', format: 'site-link' } as JsonSchema), 'link');
});

test('enumOptions 认 x-enumNames', () => {
  assert.deepEqual(enumOptions(p('align')).map((o) => o.label), ['左', '中']);
});

test('orderedKeys 保持声明顺序', () => {
  assert.equal(orderedKeys(hero)[0], 'title');
});

test('defaultValue / fillDefaults', () => {
  const d = defaultValue(hero) as Record<string, unknown>;
  assert.equal(d.align, 'left');
  assert.equal((d.items as unknown[]).length, 1);
  assert.equal(d.count, 1);
  const f = fillDefaults(hero, { title: '你好', extra: 1 }) as Record<string, unknown>;
  assert.equal(f.title, '你好');
  assert.equal(f.extra, 1);
  assert.equal(f.show, false);
});

test('isSafeLink 按 S1 口径', () => {
  for (const ok of ['', 'page:about', 'page:about#s1', '#contact', 'https://a.com/x', 'tel:022-123', 'mailto:a@b.cn']) assert.ok(isSafeLink(ok), ok);
  for (const bad of ['javascript:alert(1)', '/about', '//evil.com', 'data:text/html,x', 'page:About']) assert.ok(!isSafeLink(bad), bad);
});

test('isSafeImage', () => {
  assert.ok(isSafeImage('asset:abc123'));
  assert.ok(isSafeImage('static:themes/a.jpg'));
  assert.ok(isSafeImage('lib:tech-001'));
  for (const bad of ['lib:', 'lib:../x', 'lib:Tech-1', 'lib:a/b', 'lib:https://x.cn/a.png']) assert.ok(!isSafeImage(bad), bad);
  assert.ok(!isSafeMedia('lib:tech-001'));
  assert.ok(isSafeImage('https://x.cn/a.png'));
  assert.ok(!isSafeImage('http://x.cn/a.png'));
  assert.ok(!isSafeImage('static:../etc/passwd'));
});

test('validateValue 标出路径', () => {
  const errs = validateValue(hero, {
    title: '',
    body: '<p>12345678901</p>',
    color: 'red',
    button: { link: 'javascript:x' },
    align: 'right',
    items: [{}, {}, {}, {}],
    count: 1.5,
  });
  const paths = errs.map((e) => e.path);
  assert.ok(paths.includes('title'));
  assert.ok(paths.includes('body'));
  assert.ok(paths.includes('color'));
  assert.ok(paths.includes('button.link'));
  assert.ok(paths.includes('align'));
  assert.ok(paths.includes('items'));
  assert.ok(paths.includes('count'));
  assert.deepEqual(validateValue(hero, { title: '好' }), []);
  assert.ok(validateValue(hero, { title: 'x', body: '<script>1</script>' }).some((e) => e.path === 'body'));
});

test('textChanges 只列变了的文字', () => {
  const c = textChanges({ title: 'a', items: [{ name: 'x' }] }, { title: 'b', items: [{ name: 'x' }, { name: 'y' }] });
  assert.deepEqual(c.map((x) => x.path), ['title', 'items.1.name']);
});

test('FD7：site-link / media 接受站内路径与 asset:<id>（对齐 S1 Formats）', () => {
  for (const ok of ['/about', '/news/2026#top', 'asset:12', 'page:about', 'https://a.com']) assert.ok(isSafeSiteLink(ok), ok);
  for (const bad of ['//evil.com', '/a/../b', 'javascript:alert(1)', 'asset:abc', '/a b']) assert.ok(!isSafeSiteLink(bad), bad);
  for (const ok of ['asset:9', '/static/v.mp4', 'static:sections/hero/bg.mp4', 'https://x.cn/a.png']) assert.ok(isSafeMedia(ok), ok);
  for (const bad of ['//x/a.mp4', 'static:../x.mp4', 'http://x.cn/a.png']) assert.ok(!isSafeMedia(bad), bad);
  const schema = { type: 'object', properties: { u: { type: 'string', format: 'site-link' }, m: { type: 'string', format: 'media' }, l: { type: 'string', format: 'link' } } };
  assert.deepEqual(validateValue(schema as never, { u: '/about', m: 'asset:3', l: 'page:home' }), []);
  assert.equal(validateValue(schema as never, { l: '/about' }).length, 1, 'format=link 仍不收裸路径');
});
