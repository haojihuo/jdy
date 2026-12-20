/** 大文件分片上传（overlay 新增测试）。跑法：npx tsx --test src/service/api/oss-chunk.test.ts */
import assert from 'node:assert/strict';
import test, { beforeEach } from 'node:test';
import axios, { AxiosError } from 'axios';
import { uploadFileInChunks } from './oss-chunk';

const PART = 10;
let parts: Map<number, string>;
let calls: string[];
let failOnce: Map<string, number>;
let inFlight = 0;
let peak = 0;

function fail(config: any, status: number): never {
  throw new AxiosError('x', 'ERR', config, {}, status ? ({ status, data: { message: '额度不足' } } as any) : undefined);
}

axios.defaults.adapter = async config => {
  const path = String(config.url).replace('http://gw/api/v1/oss/uploads', '');
  calls.push(`${config.method} ${path}`);
  const reply = (data: unknown) => ({ data, status: 200, statusText: '', headers: {}, config }) as any;
  const isPart = path.includes('/parts/');
  if (isPart) inFlight += 1;
  peak = Math.max(peak, inFlight);
  try {
    await new Promise(resolve => {
      setTimeout(resolve, 2);
    });
    const status = failOnce.get(path);
    if (status !== undefined) {
      if (status < 400 || status >= 500) failOnce.delete(path);
      fail(config, status);
    }
    if (path === '') return reply({ upload_id: 'u1', part_size: PART, parts: Math.ceil(JSON.parse(config.data).size / PART) });
    const m = /parts\/(\d+)$/.exec(path);
    if (m) parts.set(Number(m[1]), await ((config.data as FormData).get('part') as Blob).text());
    return reply(path.endsWith('/complete') ? { id: 7 } : {});
  } finally {
    if (isPart) inFlight -= 1;
  }
};

beforeEach(() => {
  parts = new Map();
  calls = [];
  failOnce = new Map();
  peak = 0;
});

const text = Array.from({ length: 95 }, (_, i) => String(i % 10)).join('');
const run = (onProgress?: (p: number) => void) =>
  uploadFileInChunks<{ id: number }>(new File([text], 'a.zip'), {
    baseUrl: 'http://gw', headers: () => ({}), bizDomain: 'cube-form', retryDelays: [1, 1], onProgress
  });
const joined = () => [...parts.keys()].sort((a, b) => a - b).map(n => parts.get(n)).join('');

test('切片拼起来和原文件一样，同时最多 3 片，进度到 100', async () => {
  const seen: number[] = [];
  assert.equal((await run(p => seen.push(p))).id, 7);
  assert.equal(joined(), text);
  assert.equal(parts.size, 10);
  assert.ok(peak <= 3, `peak=${peak}`);
  assert.equal(seen.at(-1), 100);
});

test('两个大文件一起传也共用 3 个名额', async () => {
  await Promise.all([run(), run()]);
  assert.ok(peak <= 3, `peak=${peak}`);
});

test('某一片断网、服务端出错、完成的回应丢失：自动重试', async () => {
  failOnce.set('/u1/parts/4', 0).set('/u1/parts/5', 502).set('/u1/complete', 504);
  assert.equal((await run()).id, 7);
  assert.equal(joined(), text);
  assert.equal(calls.filter(c => c.endsWith('/complete')).length, 2);
});

test('额度不足不重试，错误原样抛出，并放弃会话', async () => {
  failOnce.set('/u1/complete', 402);
  await assert.rejects(run(), (e: AxiosError) => e.response?.status === 402);
  assert.equal(calls.filter(c => c.endsWith('/complete')).length, 1);
  await new Promise(resolve => {
    setTimeout(resolve, 10);
  });
  assert.ok(calls.includes('delete /u1'));
});

test('一片彻底失败后不再传剩下的；之后的上传不受影响', async () => {
  failOnce.set('/u1/parts/1', 403);
  await assert.rejects(run());
  assert.ok(parts.size < 9, `size=${parts.size}`);
  failOnce.clear();
  await new Promise(resolve => {
    setTimeout(resolve, 30);
  });
  parts.clear();
  assert.equal((await run()).id, 7);
  assert.equal(joined(), text);
});
