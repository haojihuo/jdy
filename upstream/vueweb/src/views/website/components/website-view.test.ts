/**
 * 企业官网 S3：website-view 单测。npx tsx --test src/views/website/components/website-view.test.ts
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import type { SiteConfig } from '@/service/api/website';
import { isSafeLink } from './schema-form/schema-utils';
import {
  analyticsIdError,
  canRollbackTo,
  collectSources,
  countSampleImages,
  icpError,
  locateErrorPath,
  navDeadPages,
  navErrors,
  pageKeyError,
  policeError,
  previewUrlForSlug,
  reasonError,
  siteStatus,
  slugError,
  suggestPageKey,
} from './website-view';

const cfg = {
  theme: 'steady-blue',
  pages: [
    { key: 'home', title: '首页', path: '', visible: true, sections: [{ id: 'a1', type: 'hero', variant: 'x', visible: true, props: { image: 'static:a.jpg' } }] },
    {
      key: 'news',
      title: '新闻',
      path: 'news',
      visible: true,
      sections: [{ id: 'b1', type: 'news_list', variant: 'x', visible: true, props: {}, source: { system_id: 3, column_id: 9, limit: 6 } }],
    },
  ],
} as unknown as SiteConfig;

test('slugError', () => {
  assert.equal(slugError('acme-safe'), '');
  assert.notEqual(slugError('ab'), '');
  assert.notEqual(slugError('Acme'), '');
  assert.notEqual(slugError('-abc'), '');
  assert.notEqual(slugError('a--b'), '');
  assert.notEqual(slugError('admin'), '');
});

test('previewUrlForSlug 路径模式与子域名模式', () => {
  assert.equal(previewUrlForSlug('http://h/site/old/', 'old', 'new'), 'http://h/site/new/');
  assert.equal(previewUrlForSlug('https://old.site.cn/', 'old', 'new'), 'https://new.site.cn/');
  assert.equal(previewUrlForSlug(null, 'old', 'new'), '');
});

test('ICP / 公安备案', () => {
  assert.equal(icpError('津ICP备12345678号-1'), '');
  assert.equal(icpError('沪ICP证123456号'), '');
  assert.notEqual(icpError(''), '');
  assert.notEqual(icpError('ICP12345'), '');
  assert.equal(policeError(''), '');
  assert.equal(policeError('津公网安备12010000000000号'), '');
  assert.notEqual(policeError('abc'), '');
});

test('统计 ID 只收 ID', () => {
  assert.equal(analyticsIdError('none', ''), '');
  assert.notEqual(analyticsIdError('baidu', '<script>'), '');
  assert.equal(analyticsIdError('baidu', 'a'.repeat(32)), '');
  assert.equal(analyticsIdError('51la', 'K1234abc'), '');
});

test('navErrors / navDeadPages', () => {
  assert.deepEqual(navErrors([{ title: '首页', link: 'page:home' }], isSafeLink), []);
  assert.ok(navErrors([{ title: '', link: '/x' }], isSafeLink).length >= 2);
  const deep = [{ title: 'a', link: '', children: [{ title: 'b', link: '', children: [{ title: 'c', link: 'page:home' }] }] }];
  assert.ok(navErrors(deep, isSafeLink).some((e) => e.includes('两级')));
  assert.ok(navErrors(Array.from({ length: 13 }, () => ({ title: 'x', link: 'page:home' })), isSafeLink).some((e) => e.includes('12')));
  assert.deepEqual(navDeadPages([{ title: '关于', link: 'page:about' }, { title: '首页', link: 'page:home' }], ['home']), ['关于']);
});

test('页面标识', () => {
  assert.equal(pageKeyError('about', ['home']), '');
  assert.notEqual(pageKeyError('About', []), '');
  assert.notEqual(pageKeyError('item', []), '');
  assert.notEqual(pageKeyError('news', ['news']), '');
  assert.equal(suggestPageKey(['home', 'page-2']), 'page-3');
});

test('collectSources / countSampleImages', () => {
  const s = collectSources(cfg);
  assert.equal(s.length, 1);
  assert.equal(s[0].page_key, 'news');
  assert.equal(countSampleImages(cfg), 1);
});

test('locateErrorPath', () => {
  assert.deepEqual(locateErrorPath('pages.1.sections.0.props.title', cfg), { area: 'section', page: 'news', section: 'b1', field: 'title' });
  assert.deepEqual(locateErrorPath('footer.props.copyright', cfg), { area: 'site', part: 'footer', field: 'copyright' });
  assert.deepEqual(locateErrorPath('info.icp', cfg), { area: 'site', part: 'info', field: 'icp' });
  assert.equal(locateErrorPath('pages.9.sections.0.props.x', cfg), null);
});

test('状态与回滚', () => {
  assert.ok(siteStatus(null).text);
  assert.ok(siteStatus({ status: 'published', offline: true, maintenance: false, review_status: 'none' }).text.length > 0);
  assert.equal(reasonError('a'), '请写明原因（至少 2 个字）');
  assert.equal(reasonError('回滚测试'), '');
  assert.equal(typeof canRollbackTo('published'), 'boolean');
});
