/** 跑法（vueweb 目录下）：npx tsx --test src/components/data-release/release-export.test.ts */
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { test } from 'node:test';
import { excludeLines, normalizeExcludes, normalizeFlag, normalizeItem, normalizeList, progressText, reasonText, sizeText, statusText, timeText } from './release-export-model';
import { DownloadError, makeJob, runDownload } from './release-download';

const H = 'a'.repeat(64);
const item = (o: object = {}) => ({ id: 12, status: 'READY', progress: { done: 100, total: 100, step: null }, cutoff_at: '2026-12-24T10:00:00+08:00', created_at: '2026-12-24T09:58:00+08:00', expires_at: '2026-12-31T10:20:00+08:00', total_bytes: 9000000, counts: { forms: 4, records: 454, files: 61, missing: 5 }, chunk_bytes: 8388608, parts: [{ no: 1, bytes: 9000000, sha256: H, chunks: [H, H], downloads: 0 }], error: null, ...o });

test('入口：没带字段、看不懂、清除中都没有', () => {
  for (const v of [null, {}, { active: true }, { active: true, export: null }, { active: true, export: { can: 'true', has_items: true } }, { active: true, export: { can: true } }, { active: false, export: { can: true, has_items: false } }, { active: true, stage: 'PURGING', export: { can: false, has_items: true } }, { active: true, stage: 'PURGED', export: { can: false, has_items: true } }]) assert.equal(normalizeFlag(v), null, JSON.stringify(v));
  assert.deepEqual(normalizeFlag({ active: true, stage: 'KEPT', export: { can: false, has_items: false } }), { can: false, has_items: false });
  assert.deepEqual(normalizeFlag({ active: false, export: { can: false, has_items: true } }), { can: false, has_items: true });
});

test('记录看不懂的不显示，分卷信息坏了不给下载', () => {
  for (const v of [null, {}, item({ id: 0 }), item({ id: '12' }), item({ status: 'WHAT' }), item({ status: 'constructor' })]) assert.equal(normalizeItem(v), null);
  assert.equal(normalizeItem(item({ parts: [{ no: 1, bytes: 9, sha256: 'x' }] }))!.parts.length, 0);
  assert.equal(normalizeItem(item({ parts: [{ no: 1, bytes: 9, sha256: H }, null] }))!.parts.length, 0);
  assert.deepEqual(normalizeItem(item({ parts: [{ no: 1, bytes: 9, sha256: H }] }))!.parts[0].chunks, []);
  assert.equal(normalizeList({ items: [] }), null);
  assert.equal(normalizeList({ can: true, items: [item(), 5, item({ status: '?' })] })!.items.length, 1);
});

test('不包含的名单：没带、看不懂不能当成都包含', () => {
  for (const v of [undefined, null, 'x', {}, [null], [{}], [{ code: 'SITE', label: '' }], [{ label: ' ' }], [{ label: '官网' }, 5]]) assert.equal(normalizeExcludes(v), null, JSON.stringify(v));
  assert.deepEqual(normalizeExcludes([]), []);
  const x = normalizeExcludes([{ code: 'SITE', label: '官网', note: '找不回来' }, { code: 'INVOICE', label: '账单和发票', note: '请到账单页下载，不会被清除。' }, { label: '看板', note: '找不回来' }, { label: '新的', note: null }])!;
  assert.deepEqual(excludeLines(x), [{ labels: '官网、看板', note: '找不回来' }, { labels: '账单和发票', note: '请到账单页下载，不会被清除' }, { labels: '新的', note: '到期清除后可能找不回来，需要的请先自己保存' }]);
  const l = normalizeList({ can: true, items: [item(), item({ id: 11, excludes: [{ label: '看板' }] })] })!;
  assert.deepEqual([l.excludes, l.items[0].excludes, l.items[1].excludes?.[0].label], [null, null, '看板']);
});

test('文字：不出现 null，代码里的英文不给客户看', () => {
  const l = (reason: unknown, limit: unknown = { used: 3, max: 3, window_days: 7 }) => normalizeList({ can: false, reason, limit, items: [] })!;
  assert.match(reasonText(l('EXPORT_LIMIT')), /7 天内最多发起 3 次/);
  assert.equal(reasonText(normalizeList({ can: true, items: [] })!), '');
  const all = ['EXPORT_RUNNING', 'EXPORT_LIMIT', 'EXPORT_NOT_NEEDED', 'EXPORT_FORBIDDEN', 'COMPANY_RELEASED', 'NEW_CODE', null].flatMap((r) => [reasonText(l(r)), reasonText(l(r, null))]);
  for (const step of ['ORG', 'FORMS', 'FLOWS', 'SURVEY', 'PAGES', 'DOCS', 'RESOLVE', 'PACK', 'NEW', null]) all.push(progressText(normalizeItem(item({ status: 'RUNNING', progress: { done: 3, total: 100, step } }))!));
  for (const status of ['QUEUED', 'RUNNING', 'READY', 'FAILED', 'CANCELLED', 'EXPIRED']) all.push(statusText(normalizeItem(item({ status }))!));
  for (const t of all) assert.ok(t && !/null|undefined|[A-Z_]{4,}/.test(t), t);
  assert.match(progressText(normalizeItem(item({ status: 'QUEUED', error: '正在排队，平台处理后会自动开始' }))!), /平台处理后/);
});

test('时间一律北京时间，大小好认', () => {
  assert.equal(timeText('2026-12-24T10:00:00+08:00'), '2026-12-24 10:00');
  assert.equal(timeText('2026-12-24T20:30:00Z'), '2026-12-25 04:30');
  for (const v of [null, '', 'x', '2026-12-24T10:00:00', '2026-12-24']) assert.equal(timeText(v), '—');
  assert.deepEqual([0, 1023, 1024, 9000000, 209715200, 3 * 1024 ** 4].map(sizeText), ['0 B', '1023 B', '1.0 KB', '8.6 MB', '200 MB', '3.0 TB']);
  assert.equal(sizeText(null), '大小未知');
});

const sha = async (b: ArrayBuffer) => createHash('sha256').update(new Uint8Array(b)).digest('hex');
async function setup(size = 25, chunk = 10) {
  const data = Uint8Array.from({ length: size }, (_, i) => (i * 7) % 251);
  const chunks: string[] = [];
  for (let i = 0; i < size; i += chunk) chunks.push(await sha(data.slice(i, i + chunk).buffer));
  const got: number[] = [];
  const asked: string[] = [];
  const slept: number[] = [];
  const ctl = new AbortController();
  const job = makeJob({ no: 1, bytes: size, sha256: H, chunks }, chunk);
  let serve: (from: number, to: number, n: number) => Promise<ArrayBuffer> = async (f, t) => data.slice(f, t + 1).buffer;
  const deps = { signal: ctl.signal, sha256: sha, sleep: async (ms: number) => void slept.push(ms), sink: { write: async (b: ArrayBuffer) => void got.push(...new Uint8Array(b)) }, fetchChunk: async (f: number, t: number) => (asked.push(`${f}-${t}`), serve(f, t, asked.length)) };
  return { data, job, deps, got, asked, slept, ctl, set: (s: typeof serve) => void (serve = s), ok: () => assert.deepEqual(got, [...data]) };
}

test('分段：最后一段不满也对', async () => {
  const x = await setup();
  await runDownload(x.job, x.deps);
  x.ok();
  assert.deepEqual(x.asked, ['0-9', '10-19', '20-24']);
});

test('坏了只重取这一段，写进文件的没有坏数据', async () => {
  const x = await setup();
  x.set(async (f, t, n) => {
    if (n === 2) throw new TypeError('Failed to fetch');
    if (n === 3) return x.data.slice(f, t).buffer;
    if (n === 4) return new Uint8Array(10).buffer;
    return x.data.slice(f, t + 1).buffer;
  });
  await runDownload(x.job, x.deps);
  x.ok();
  assert.deepEqual(x.asked, ['0-9', '10-19', '10-19', '10-19', '10-19', '20-24']);
  assert.deepEqual(x.slept, [1000, 2000, 4000]);
});

test('一直坏：停下，再来从断的地方接着，不重复写', async () => {
  const x = await setup();
  x.set(async (f, t) => (f === 10 ? new ArrayBuffer(10) : x.data.slice(f, t + 1).buffer));
  await assert.rejects(runDownload(x.job, x.deps), /核对不上/);
  assert.equal(x.asked.length, 5);
  assert.equal(x.got.length, 10);
  x.set(async (f, t) => x.data.slice(f, t + 1).buffer);
  await runDownload(x.job, x.deps);
  x.ok();
});

test('没权限、过期不重试；太频繁按对方说的时间等', async () => {
  const x = await setup();
  x.set(async () => Promise.reject(new DownloadError('这次导出已过期', false)));
  await assert.rejects(runDownload(x.job, x.deps), /已过期/);
  assert.equal(x.asked.length, 1);
  const y = await setup();
  y.set(async (f, t, n) => (n === 1 ? Promise.reject(new DownloadError('太频繁', true, 7000)) : y.data.slice(f, t + 1).buffer));
  await runDownload(y.job, y.deps);
  y.ok();
  assert.deepEqual(y.slept, [7000]);
});

test('暂停：正在收的这段不写进去，之后能接着下', async () => {
  const x = await setup();
  x.set(async (f, t, n) => {
    if (n === 2) x.ctl.abort();
    return x.data.slice(f, t + 1).buffer;
  });
  await assert.rejects(runDownload(x.job, x.deps), /暂停/);
  assert.equal(x.got.length, 10);
  await runDownload(x.job, { ...x.deps, signal: new AbortController().signal });
  x.ok();
});

test('写不进文件：马上停；信息不完整：不开始', async () => {
  const x = await setup();
  await assert.rejects(runDownload(x.job, { ...x.deps, sink: { write: async () => Promise.reject(new Error('disk')) } }), /写不进文件/);
  assert.equal(x.asked.length, 1);
  for (const [bytes, chunks, chunk] of [[25, [H, H], 10], [25, [], 10], [25, [H, H, H], 0], [20, [H, H, H], 10]] as const) assert.throws(() => makeJob({ no: 1, bytes, sha256: H, chunks: [...chunks] }, chunk), /不完整/);
});
