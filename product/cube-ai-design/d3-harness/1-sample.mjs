// 样例整套（3 张表单 + 1 条审批流，76 步）从头跑 N 次。参数：次数 [速度]
import { BASE, SAMPLE, audit, boot } from './lib.mjs';
const N = Number(process.argv[2] ?? 20);
let ok = 0;
const golden = {};
const fails = [];
const strip = (db) => JSON.stringify(Object.values(db.defs).map((d) => {
  const fs = d.body.schema.fieldSchema;
  const all = Object.values(db.defs).flatMap((x) => x.body.schema.fieldSchema).flatMap((f) => [f, ...(f.children ?? [])]);
  const name = new Map([...all.map((f) => [f.id, f.label]), ...db.columns.map((c) => [c.id, c.name])]);
  return fs.map((f) => JSON.parse(JSON.stringify(f, (k, v) => (k === 'id' ? undefined : name.has(v) ? `@${name.get(v)}` : /definition|mongo|code/i.test(k) ? undefined : typeof v === 'string' && /^(opt|rule|map|fill)[-_]/.test(v) ? '#' : v))));
}));
const diff = (a, b, at = '') => (a && b && typeof a === 'object' && typeof b === 'object')
  ? [...new Set([...Object.keys(a), ...Object.keys(b)])].flatMap((k) => diff(a[k], b[k], `${at}/${k}`))
  : a === b ? [] : [`${at}: ${JSON.stringify(a)} → ${JSON.stringify(b)}`];
for (let i = 0; i < N; i += 1) {
  const t = await boot({ width: [1440, 1280, 1600][i % 3], height: [900, 720, 900][i % 3] });
  const speed = process.argv[3] ?? ['normal', 'fast', 'slow', 'normal'][i % 4];
  if (i === 0) {
    (async () => {
      for (const [re, name] of [['拖入下拉框', 's-drag'], ['填好选项：生产', 's-options'], ['数据来源选「设备档案」，', 's-source'], ['自动带出', 's-fill'], ['在子表里放数量', 's-subform'], ['保存「维修申请」', 's-save'], ['条件：预计费用', 's-approval'], ['再核对一遍', 's-verify']]) {
        await t.untilStep(re, 200000);
        await t.page.waitForTimeout(350);
        await t.shot(name);
      }
    })().catch(() => {});
  }
  const t0 = Date.now();
  await t.start(SAMPLE, { speed, ...(process.argv[4] ? { pace: process.argv[4] } : {}) });
  const end = await t.until(['finished', 'held', 'stopped']);
  const ms = Date.now() - t0;
  const { problems, db, log } = await audit(t, SAMPLE);
  if (end.status !== 'finished') problems.unshift(`停在「${end.caption}」：${end.hold?.text}`);
  const now = strip(db);
  golden.form ??= now;
  if (now !== golden.form) problems.push(`和第一次搭出来的不一样 ${diff(JSON.parse(golden.form), JSON.parse(now)).slice(0, 6).join(' ; ')}`);
  if (db.flows.length !== 1 || db.flows[0].status !== 'draft') problems.push('审批流不是一份草稿');
  if (t.errors.length) problems.push(...t.errors);
  if (problems.length) { fails.push([i + 1, problems]); await t.shot(`sample-fail-${i + 1}`); } else ok += 1;
  console.log(i + 1, speed, problems.length ? 'FAIL' : 'ok', `${(ms / 1000).toFixed(1)}s`, problems.slice(0, 4).join('；'));
  if (i === 0 || problems.length) {
    const by = {};
    const all = SAMPLE.flatMap((b) => b.steps.map((s) => ({ ...s, b: b.title })));
    for (const r of log.receipts) { const s = all.find((x) => x.id === r.id); (by[s.b] ??= []).push(r.ms); }
    console.log('  每批用时', Object.entries(by).map(([k, v]) => `${k} ${(v.reduce((a, b) => a + b, 0) / 1000).toFixed(1)}s`).join('，'));
    const last = log.receipts.at(-1);
    if (problems.length) console.log('  最后一步', JSON.stringify(last), JSON.stringify(all.find((x) => x.id === last?.id)));
  }
  if (i === 0) { await t.shot('s-end'); console.log('  其他请求', [...new Set(db.writes.filter((w) => !/^(column|form|flow)\./.test(w.kind)).map((w) => `${w.kind} AI标记${w.ai}`))].join('；')); }
  await t.browser.close();
  if (fails.length >= 4) break;
}
console.log('样例整套 成功', ok, '/', N);
