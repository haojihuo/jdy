/** 并发测试：幂等风暴、草稿乐观锁、发布竞争、队列公平、限流、队列上限、接口压测 */
import { TENANTS, api, assert, ed, eq, metrics, openEditor, promoDoc, publishedTemplate, run, sleep, test, uploadAsset, waitRender } from './lib';

const A = TENANTS.a.api_key;
const B = TENANTS.b.api_key;
const L = TENANTS.load.api_key;
const S = TENANTS.small.api_key;

function pct(arr: number[], p: number) {
  const s = [...arr].sort((x, y) => x - y);
  return s[Math.min(s.length - 1, Math.floor((p / 100) * s.length))];
}

let tplA = '';
let vidA = '';

test('准备', async () => {
  tplA = (await publishedTemplate(A, promoDoc(), '并发A')).id;
  vidA = (await uploadAsset(A, 'black720.mp4')).id;
});

test('幂等风暴：20 个幂等键 × 每个并发 5 次 = 100 个请求，只生成 20 个任务', async () => {
  const run = `${Date.now()}`;
  const reqs = [];
  for (let k = 0; k < 20; k++)
    for (let j = 0; j < 5; j++)
      reqs.push(
        api('POST', '/v1/renders', {
          key: A,
          headers: { 'idempotency-key': `storm-${run}-${k}` },
          body: { template_id: tplA, source: { asset_id: vidA }, variables: { title: `幂等-${run}-${k}` }, output: { quality: 'low' } },
        }).then((r) => ({ k, r })),
      );
  const res = await Promise.all(reqs);
  const bad = res.filter((x) => x.r.status !== 202 && x.r.status !== 200);
  assert(bad.length === 0, `有请求失败：${bad.map((b) => `${b.r.status} ${b.r.text}`).slice(0, 3).join(' | ')}`);
  const byKey = new Map<number, Set<string>>();
  for (const { k, r } of res) {
    if (!byKey.has(k)) byKey.set(k, new Set());
    byKey.get(k)!.add(r.json.id);
  }
  const distinct = [...byKey.values()].map((s) => s.size);
  assert(distinct.every((n) => n === 1), `每个幂等键应只对应 1 个任务，实际 ${distinct.join(',')}`);
  eq(res.filter((x) => x.r.status === 202).length, 20, '新建 202 的数量');
  eq(res.filter((x) => x.r.headers.get('idempotent-replayed') === 'true').length, 80, '重放数量');
  // 同一个键换请求体 → 409
  const conflict = await api('POST', '/v1/renders', { key: A, headers: { 'idempotency-key': `storm-${run}-0` }, body: { template_id: tplA, source: { asset_id: vidA }, variables: { title: '另一个内容' } } });
  eq(conflict.status, 409, '同键不同内容');
  // 清理：取消这些任务，避免占用后续测试的队列
  await Promise.all([...byKey.values()].map((s) => api('POST', `/v1/renders/${[...s][0]}/cancel`, { key: A })));
});

test('草稿乐观锁：10 个并发保存同一 rev，只有 1 个成功，其余 409', async () => {
  const c = await api('POST', '/v1/templates', { key: A, body: { name: '锁测试' } });
  const s = await openEditor(c.json.editor_url);
  const g = await ed(s, 'GET');
  const rev = g.json.template.rev;
  const res = await Promise.all(Array.from({ length: 10 }, (_, i) => ed(s, 'PUT', '/draft', { doc: { ...promoDoc(), canvas: { aspect: '16:9', aspect_policy: 'reject', ref_duration: 10 + i } }, rev })));
  const ok = res.filter((r) => r.status === 200);
  const conflict = res.filter((r) => r.status === 409);
  eq(ok.length, 1, '成功数');
  eq(conflict.length, 9, '冲突数');
  eq(conflict[0].json.error.details.current_rev, rev + 1, '冲突时返回最新 rev');
  const after = await ed(s, 'GET');
  eq(after.json.template.rev, rev + 1, '最终 rev 只加 1');
});

test('发布竞争：5 个并发发布同一 rev，版本号不重复不跳号', async () => {
  const c = await api('POST', '/v1/templates', { key: A, body: { name: '发布竞争' } });
  const s = await openEditor(c.json.editor_url);
  const g = await ed(s, 'GET');
  const sv = await ed(s, 'PUT', '/draft', { doc: promoDoc(), rev: g.json.template.rev });
  const res = await Promise.all(Array.from({ length: 5 }, () => ed(s, 'POST', '/publish', { rev: sv.json.rev })));
  const versions = res.filter((r) => r.status === 200).map((r) => r.json.version).sort();
  eq(versions.join(','), '1,2,3,4,5', '版本号连续');
  const l = await api('GET', `/v1/templates/${c.json.id}/versions`, { key: A });
  eq(l.json.data.length, 5, '版本记录数');
});

test('队列公平：租户 A 先压 8 个任务，租户 B 后到的任务不会等 A 全部完成', async () => {
  const tplB = (await publishedTemplate(B, promoDoc(), '公平B')).id;
  const vidB = (await uploadAsset(B, 'black720.mp4')).id;
  const tag = Date.now();
  const aIds: string[] = [];
  for (let i = 0; i < 8; i++) {
    const r = await api('POST', '/v1/renders', { key: A, body: { template_id: tplA, source: { asset_id: vidA }, variables: { title: `A-${tag}-${i}` }, output: { quality: 'low' } } });
    aIds.push(r.json.id);
  }
  await sleep(300);
  const rb = await api('POST', '/v1/renders', { key: B, body: { template_id: tplB, source: { asset_id: vidB }, variables: { title: `B-${tag}` }, output: { quality: 'low' } } });
  const db = await waitRender(B, rb.json.id);
  eq(db.status, 'succeeded', 'B 成功');
  const bDone = new Date(db.finished_at).getTime();
  const aStates = await Promise.all(aIds.map((id) => api('GET', `/v1/renders/${id}`, { key: A })));
  const aFinishedBefore = aStates.filter((r) => r.json.finished_at && new Date(r.json.finished_at).getTime() < bDone).length;
  metrics.fairness = { a_jobs: 8, a_finished_before_b: aFinishedBefore };
  assert(aFinishedBefore <= 3, `B 完成前 A 已完成 ${aFinishedBefore} 个，说明 B 被饿死`);
  const all = await Promise.all(aIds.map((id) => waitRender(A, id)));
  const t0 = Math.min(...all.map((r) => new Date(r.created_at).getTime()));
  const t1 = Math.max(...all.map((r) => new Date(r.finished_at).getTime()));
  metrics.throughput = { jobs: 9, seconds: Math.round((t1 - t0) / 100) / 10, video_seconds_each: 6 };
  assert(all.every((r) => r.status === 'succeeded'), '全部成功');
  assert(all.every((r) => r.attempts === 1), `没有重复执行：attempts=${all.map((r) => r.attempts).join(',')}`);
});

test('单租户并发上限：max_concurrency=1 的租户同一时刻只有 1 个任务在跑', async () => {
  const tpl = (await publishedTemplate(L, promoDoc(), '并发上限')).id;
  const vid = (await uploadAsset(L, 'black720.mp4')).id;
  const ids: string[] = [];
  for (let i = 0; i < 3; i++) ids.push((await api('POST', '/v1/renders', { key: L, body: { template_id: tpl, source: { asset_id: vid }, variables: { title: `cap-${Date.now()}-${i}` }, output: { quality: 'low' } } })).json.id);
  let maxRunning = 0;
  for (let i = 0; i < 60; i++) {
    const st = await Promise.all(ids.map((id) => api('GET', `/v1/renders/${id}`, { key: L })));
    maxRunning = Math.max(maxRunning, st.filter((r) => r.json.status === 'running').length);
    if (st.every((r) => r.json.status === 'succeeded')) break;
    await sleep(300);
  }
  eq(maxRunning, 1, '同时运行数');
});

test('队列上限：排队超过租户上限返回 429', async () => {
  const tpl = (await publishedTemplate(S, promoDoc(), '队列上限')).id;
  const vid = (await uploadAsset(S, 'black720.mp4')).id;
  const codes: number[] = [];
  const ids: string[] = [];
  for (let i = 0; i < 6; i++) {
    const r = await api('POST', '/v1/renders', { key: S, body: { template_id: tpl, source: { asset_id: vid }, variables: { title: `q-${Date.now()}-${i}` }, output: { quality: 'low' } } });
    codes.push(r.status);
    if (r.json?.id) ids.push(r.json.id);
  }
  metrics.queue_limit_codes = codes;
  assert(codes.includes(429), `应出现 429：${codes.join(',')}`);
  await Promise.all(ids.map((id) => api('POST', `/v1/renders/${id}/cancel`, { key: S })));
});

test('限流：每分钟 30 次的租户，短时间 60 次请求出现 429 且带 Retry-After', async () => {
  await sleep(61_000); // 等上一个用例的计数窗口过去
  const res = await Promise.all(Array.from({ length: 60 }, () => api('GET', '/v1/templates?limit=1', { key: S })));
  const ok = res.filter((r) => r.status === 200).length;
  const limited = res.filter((r) => r.status === 429);
  metrics.rate_limit = { ok, limited: limited.length };
  assert(ok <= 30 && ok >= 25, `通过数应约等于 30，实际 ${ok}`);
  assert(limited.length >= 30, `被限流数 ${limited.length}`);
  assert(limited[0].headers.get('retry-after'), '有 Retry-After 头');
  eq(limited[0].json.error.code, 'rate_limited', '错误码');
});

test('接口压测：3000 次读请求，并发 50', async () => {
  const lat: number[] = [];
  let errors = 0;
  let i = 0;
  const t0 = Date.now();
  const worker = async () => {
    while (i < 3000) {
      i++;
      const s = performance.now();
      const r = await api('GET', i % 2 ? '/v1/templates?limit=20' : '/v1/renders?limit=20', { key: L });
      lat.push(performance.now() - s);
      if (r.status !== 200) errors++;
    }
  };
  await Promise.all(Array.from({ length: 50 }, worker));
  const secs = (Date.now() - t0) / 1000;
  metrics.read_load = { requests: lat.length, concurrency: 50, seconds: Math.round(secs * 10) / 10, rps: Math.round(lat.length / secs), p50_ms: Math.round(pct(lat, 50)), p95_ms: Math.round(pct(lat, 95)), p99_ms: Math.round(pct(lat, 99)), errors };
  eq(errors, 0, '错误数');
  assert(pct(lat, 95) < 500, `p95 ${pct(lat, 95)}ms 应 < 500ms`);
});

test('写入压测：并发 50 提交 300 个渲染任务（入队，不等出片）', async () => {
  const tpl = (await publishedTemplate(L, promoDoc(), '写入压测')).id;
  const vid = (await uploadAsset(L, 'black720.mp4')).id;
  const lat: number[] = [];
  let errors = 0;
  let n = 0;
  const ids: string[] = [];
  const tag = Date.now();
  const t0 = Date.now();
  const worker = async () => {
    while (n < 300) {
      const k = n++;
      const s = performance.now();
      const r = await api('POST', '/v1/renders', { key: L, headers: { 'idempotency-key': `w-${tag}-${k}` }, body: { template_id: tpl, source: { asset_id: vid }, variables: { title: `压测-${tag}-${k}` }, output: { quality: 'low' } } });
      lat.push(performance.now() - s);
      if (r.status !== 202) errors++;
      else ids.push(r.json.id);
    }
  };
  await Promise.all(Array.from({ length: 50 }, worker));
  const secs = (Date.now() - t0) / 1000;
  metrics.write_load = { requests: lat.length, concurrency: 50, seconds: Math.round(secs * 10) / 10, rps: Math.round(lat.length / secs), p50_ms: Math.round(pct(lat, 50)), p95_ms: Math.round(pct(lat, 95)), errors };
  eq(errors, 0, '错误数');
  eq(new Set(ids).size, 300, '300 个不同任务');
  // 取消，避免占用 Worker
  for (let i = 0; i < ids.length; i += 50) await Promise.all(ids.slice(i, i + 50).map((id) => api('POST', `/v1/renders/${id}/cancel`, { key: L })));
});

run('concurrency').then((ok) => process.exit(ok ? 0 : 1));
