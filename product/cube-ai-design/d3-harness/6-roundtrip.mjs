// AI 搭的三张表单，用人的方式打开、保存，内容要一字不差
import { SAMPLE, boot } from './lib.mjs';
const t = await boot({ width: 1440 });
await t.start(SAMPLE, { speed: 'fast', pace: 'fast' });
const s = await t.until(['finished', 'held']);
console.log('AI 搭完', s.status, s.hold?.text ?? '');
const before = await t.dump();
await t.open();
let same = 0;
for (const c of before.columns.filter((x) => x.node_type !== 'group')) {
  await t.page.locator('.column-page__tree-node', { hasText: c.name }).first().click();
  await t.page.locator('[data-ai="column.edit"]').click();
  await t.page.waitForSelector(`[data-ai-designer="${c.id}"]`);
  await t.page.waitForTimeout(800);
  await t.shot(`round-${c.name}`);
  await t.page.locator('[data-ai="designer.save"]').click();
  await t.page.waitForSelector('[data-ai-designer]', { state: 'detached', timeout: 10000 }).catch(() => console.log('没有关掉设计器'));
  const now = await t.dump();
  const a = JSON.stringify(before.defs[c.id].body.schema); const b = JSON.stringify(now.defs[c.id].body.schema);
  const saved = now.defs[c.id].id !== before.defs[c.id].id;
  if (a === b && saved) same += 1; else {
    const x = before.defs[c.id].body.schema; const y = now.defs[c.id].body.schema;
    x.fieldSchema.forEach((f, i) => JSON.stringify(f) !== JSON.stringify(y.fieldSchema[i]) && console.log('字段不同', f.label, Object.keys(f).filter((k) => JSON.stringify(f[k]) !== JSON.stringify(y.fieldSchema[i]?.[k])).map((k) => [k, JSON.stringify(f[k])?.slice(0, 200), JSON.stringify(y.fieldSchema[i]?.[k])?.slice(0, 200)])));
    for (const k of Object.keys(x)) if (k !== 'fieldSchema' && JSON.stringify(x[k]) !== JSON.stringify(y[k])) console.log('不同', k, JSON.stringify(x[k]).slice(0, 300), JSON.stringify(y[k]).slice(0, 300));
  }
  console.log(c.name, '重新保存', saved, '内容一致', a === b);
}
const db = await t.dump();
console.log('一致', same, '/ 3；人的写入没有 AI 标记', db.writes.slice(before.writes.length).every((w) => !w.ai), '报错', t.errors);
await t.browser.close();
