// 各种意外。每条单独开浏览器。参数：只跑名字里含某个词的
import { boot, form } from './lib.mjs';
const only = process.argv[2];
let ok = 0; let n = 0;
const small = (key = 'a', extra = []) => form(key, '台账', { x: ['编号', 'input_text'], y: ['等级', 'radio'] }, [
  ['tree.newForm', { flow: false }], ['form.rename', { name: '台账' }, '改名'], ['field.add', { field: 'x', type: 'input_text' }, '拖编号'], ['field.setLabel', { field: 'x', value: '编号' }, '写编号'],
  ['field.add', { field: 'y', type: 'radio' }, '拖等级'], ['field.setLabel', { field: 'y', value: '等级' }, '写等级'], ['field.setOptions', { field: 'y', options: ['高', '低'] }, '写选项'], ...extra, ['form.save', {}, '保存']]);
async function test(name, fn) {
  if (only && !name.includes(only)) return;
  n += 1;
  const t = await boot({ width: 1440, height: 800 });
  const bad = [];
  const is = (what, v) => v || bad.push(what);
  try { await fn(t, is); } catch (e) { bad.push(String(e.message).split('\n')[0]); }
  if (t.errors.length) bad.push(...t.errors);
  if (bad.length) { const s = await t.snap().catch(() => ({})); bad.push(JSON.stringify({ status: s.status, hold: s.hold, err: s.error, cap: s.caption, note: s.note })); await t.shot(`fault-${n}`); } else ok += 1;
  console.log(bad.length ? 'FAIL' : 'ok  ', name, bad.join('；'));
  await t.browser.close();
}
const last = async (t, id) => (await t.log()).receipts.filter((r) => r.id === id);
const onFail = (t, seq) => t.page.evaluate((q) => { window.__d3.fails = []; window.__d3.onFail((r) => { window.__d3.fails.push(r); return q.length > 1 ? q.shift() : q[0]; }); }, seq);
const pauseAt = (t, cap) => t.page.evaluate((c) => { let k = 0; window.__d3.engine.on('change', (s) => { if (s.caption === c && s.status === 'running' && !k) { k = 1; window.__d3.engine.pause(); } }); }, cap);
const saves = (db) => db.writes.filter((w) => w.kind === 'form.save').length;

await test('保存成功但回应丢了：查明已成，不重复保存', async (t, is) => {
  await t.api('/__d3/force', { kind: 'form.save', mode: 'lost' });
  const p = small(); await t.start([p], { pace: 'fast' }); const s = await t.until(['finished', 'held']); const db = await t.dump();
  is('没搭完', s.status === 'finished'); is(`保存 ${saves(db)} 次`, saves(db) === 1); is('没去查', (await t.log()).verifies.length === 1);
  is('设计器没关', !(await t.page.$('[data-ai-designer]')));
});
await test('保存请求没送到：查明没成，重领凭证再试', async (t, is) => {
  await t.api('/__d3/force', { kind: 'form.save', mode: 'drop' }); await onFail(t, [{ action: 'retry', wait_ms: 300 }]);
  const p = small(); await t.start([p], { pace: 'fast' }); const s = await t.until(['finished', 'held']); const db = await t.dump(); const log = await t.log();
  is('没搭完', s.status === 'finished'); is('没有失败回执', (await last(t, p.steps.at(-1).id)).some((r) => r.error?.code === 'NETWORK'));
  is('凭证没有重领', log.tickets.filter((x) => x.stepId === p.steps.at(-1).id).length === 2); is('违规', !db.bad.length); is('没存上', Object.keys(db.defs).length === 1);
});
await test('建栏目回应丢了：不会建出两张', async (t, is) => {
  await t.api('/__d3/force', { kind: 'column.create', mode: 'lost' });
  await t.start([small()], { pace: 'fast' }); const s = await t.until(['finished', 'held']); const db = await t.dump();
  is('没搭完', s.status === 'finished'); is(`建了 ${db.columns.length} 张`, db.columns.length === 1); is('没存上', Object.keys(db.defs).length === 1);
});
await test('改名回应丢了', async (t, is) => {
  await t.api('/__d3/force', { kind: 'column.rename', mode: 'lost' });
  await t.start([small()], { pace: 'fast' }); const s = await t.until(['finished', 'held']); const db = await t.dump();
  is('没搭完', s.status === 'finished'); is('名字不对', db.columns[0]?.name === '台账');
});
await test('别人先保存了：409，不覆盖，画布换成最新一版再重排', async (t, is) => {
  const p = small(); await t.start([p], { pace: 'fast' }); await t.until(['finished', 'held']);
  const id = (await t.dump()).columns[0].id;
  await onFail(t, [{ action: 'replan' }]);
  const q = form('a', '台账', { z: ['备注', 'textarea'] }, [['tree.openForm', { column_id: id }], ['field.add', { field: 'z', type: 'textarea' }, '拖备注'], ['field.setLabel', { field: 'z', value: '备注' }, '写备注'], ['form.save', {}, '再保存']]);
  q.target.column_id = id;
  await t.page.evaluate(() => { let k = 0; window.__d3.engine.on('change', (s) => { if (s.caption === '写备注' && !k) { k = 1; window.__d3.engine.pause(); } }); });
  await t.start([q], { pace: 'fast' }); await t.until(['held']);
  await t.api('/__d3/touch', { column_id: id, label: '别人改的编号' });
  await t.call('resume'); await t.page.waitForTimeout(500); const s = await t.until(['finished', 'held']); const db = await t.dump(); const log = await t.log();
  is('应当停下', s.status === 'held' && s.hold.kind === 'failed'); is('别人的内容被盖掉', db.defs[id].body.schema.fieldSchema[0].label === '别人改的编号');
  is('没报冲突', log.replans.some((r) => r.reason === 'conflict' && r.current.fields[0].label === '别人改的编号')); is('凭证没带版本号', Number(log.tickets.at(-1).base) > 0);
});
await test('执行权没了：立即停，不重试', async (t, is) => {
  await t.api('/__d3/force', { kind: 'form.save', mode: 'status', status: 409, times: 9, body: { code: 'CUBE_LEASE_LOST', message: '换人了' } });
  await t.start([small()], { pace: 'fast' }); const s = await t.until(['finished', 'held']); await t.page.waitForTimeout(1500);
  is('原因不对', s.hold?.kind === 'lost'); is('重试了', saves(await t.dump()) === 1);
});
await test('权限被收回（403）：停下，说明原因', async (t, is) => {
  await t.api('/__d3/force', { kind: 'form.save', mode: 'status', status: 403, times: 9, body: { code: 'CUBE_TICKET_INVALID', message: '你的搭建权限被收回了' } });
  await t.start([small()], { pace: 'fast' }); const s = await t.until(['finished', 'held']);
  is('没停', s.status === 'held'); is('没说原因', s.hold.text.includes('收回')); is('画布丢了', (await t.fields()).length === 2);
  is('回执码', (await t.log()).receipts.at(-1).error.code === 'FORBIDDEN');
});
await test('断网：停下、不保存、画布还在，恢复后接着搭', async (t, is) => {
  await pauseAt(t, '写选项'); await t.start([small()], { pace: 'fast' }); await t.until(['held']);
  await t.ctx.setOffline(true); await t.call('resume'); await t.page.waitForTimeout(300);
  let s = await t.until(['held', 'finished'], 15000); is(`原因 ${s.hold?.kind}`, s.hold?.kind === 'offline'); is('画布丢了', (await t.fields()).length === 2);
  await t.ctx.setOffline(false); is('断网时保存了', saves(await t.dump()) === 0);
  await t.call('resume'); await t.page.waitForTimeout(200); s = await t.until(['finished', 'held']); is('没接上', s.status === 'finished'); is('没存上', saves(await t.dump()) === 1);
});
await test('搭到一半切去别的页面：回来后内容还在，接着搭完', async (t, is) => {
  await pauseAt(t, '写选项'); await t.start([small()], { pace: 'fast' }); await t.until(['held']);
  await t.page.evaluate(() => window.__d3.engine.hold({ kind: 'away', text: '你去了别的页面' }));
  const raw = await t.page.evaluate(() => window.__d3.raw());
  await t.page.evaluate(() => { window.__d3.push('/home'); }); await t.page.waitForTimeout(600);
  const ask = await t.page.$('.el-message-box'); if (ask) await t.page.locator('.el-message-box button', { hasText: '继续离开' }).click();
  await t.page.waitForTimeout(800);
  await t.page.evaluate(() => { window.__d3.engine.on('change', (s) => s.caption === '写选项' && s.status === 'running' && (window.__d3.back ??= window.__d3.raw())); });
  await t.call('resume'); await t.page.waitForTimeout(300); const s = await t.until(['finished', 'held'], 60000); const db = await t.dump();
  is('没搭完', s.status === 'finished'); is('没存上', Object.values(db.defs)[0]?.body.schema.fieldSchema.length === 2); is('多建了表单', db.columns.length === 1);
  is('选项没接上', JSON.stringify(Object.values(db.defs)[0]?.body.schema.fieldSchema[1].specialSettings.options ?? '').includes('高')); is('内容变了', raw.includes('编号'));
});
await test('人改了 AI 写的标题：按人的来，后面不改回去', async (t, is) => {
  await pauseAt(t, '写选项'); await t.start([small('a', [['field.setLabel', { field: 'x', value: '编号二' }, '再改编号']])], { pace: 'fast' }); await t.until(['held']);
  await t.page.locator('.designer-canvas .canvas-field__label').first().click();
  const input = t.page.locator('[data-ai-prop="字段标题"] input').first(); await input.fill('资产编号'); await input.blur();
  await t.call('resume'); await t.page.waitForTimeout(300); const s = await t.until(['finished', 'held']); const log = await t.log(); const db = await t.dump();
  is('没搭完', s.status === 'finished'); is('盖掉了人的', Object.values(db.defs)[0]?.body.schema.fieldSchema[0].label === '资产编号');
  is('重排没报现状', log.replans[0]?.current.fields[0].label === '资产编号'); is('回执不是 taken_over', log.receipts.some((r) => r.status === 'taken_over'));
});
await test('人删了 AI 加的字段：不加回来', async (t, is) => {
  await pauseAt(t, '写等级'); await t.start([small()], { pace: 'fast' }); await t.until(['held']);
  await t.page.locator('.designer-canvas .canvas-field').nth(1).hover(); await t.page.locator('.designer-canvas .canvas-field').nth(1).locator('[data-ai="field.remove"]').click();
  await t.page.waitForTimeout(200); await t.call('resume'); await t.page.waitForTimeout(300); const s = await t.until(['finished', 'held']); const db = await t.dump();
  is('没搭完', s.status === 'finished'); is('加回来了', Object.values(db.defs)[0]?.body.schema.fieldSchema.length === 1);
});
await test('撤回整张：画布清空，只撤 AI 的，接着搭下一张', async (t, is) => {
  await pauseAt(t, '写选项'); const b = small('b'); await t.start([small(), b], { pace: 'fast' }); await t.until(['held']);
  await t.call('undoForm'); is('画布没退回', (await t.fields()).length === 0); is('没告诉后台', (await t.log()).retracts.length === 1);
  is('没说明', (await t.snap()).note.includes('删除')); await t.call('resume'); await t.page.waitForTimeout(300);
  const s = await t.until(['finished', 'held']); const db = await t.dump(); is('下一张没搭完', s.status === 'finished'); is('保存数不对', saves(db) === 1);
});
await test('人开着弹窗：AI 停下来等，不去点', async (t, is) => {
  await onFail(t, [{ action: 'stop' }]); await pauseAt(t, '写等级'); await t.start([small()], { pace: 'fast' }); await t.until(['held']);
  await t.page.locator('[data-ai-human="designer.schema"]').click(); await t.page.waitForTimeout(500);
  await t.call('resume'); await t.page.waitForTimeout(300); const s = await t.until(['held', 'finished']);
  is('没停', s.error?.code === 'BLOCKED'); is('弹窗被关了', await t.page.evaluate(() => [...document.querySelectorAll('.el-dialog,.el-drawer')].some((e) => e.getBoundingClientRect().width > 0)));
});
await test('停止：0.2 秒内不再有动作，没做的不做', async (t, is) => {
  await t.page.evaluate(() => { window.__last = 0; for (const e of ['pointerdown', 'pointermove', 'click', 'input', 'pointerup']) addEventListener(e, (x) => !x.isTrusted && (window.__last = performance.now()), true); });
  await t.start([small()], { pace: 'slow' }); await t.untilStep('拖等级'); await t.page.waitForTimeout(300);
  const at = await t.page.evaluate(() => { const x = performance.now(); window.__d3.engine.stop(); return x; }); await t.page.waitForTimeout(1500);
  const ms = (await t.page.evaluate(() => window.__last)) - at; const s = await t.snap(); is(`还动了 ${ms}ms`, ms < 200); is('状态', s.status === 'stopped'); is('保存了', saves(await t.dump()) === 0);
  is('鼠标还在', !(await t.page.$('#jdy2-ai-cursor')));
});
await test('先放着：跳过这张搭下一张，画布上没保存的丢掉', async (t, is) => {
  await onFail(t, [{ action: 'stop' }]); const a = small(); a.steps[4].params.type = 'nope'; await t.start([a, small('b')], { pace: 'fast' }); const h = await t.until(['held']);
  is('没报失败', h.hold.kind === 'failed'); await t.call('skipFailed'); await t.page.waitForTimeout(800); const s = await t.until(['finished', 'held']); const db = await t.dump();
  is('没搭完', s.status === 'finished'); is('保存数', saves(db) === 1); is('栏目数', db.columns.length === 2);
  is('没告诉后台', (await t.log()).receipts.some((r) => r.error?.code === 'SKIPPED_BY_USER'));
});
await test('失败后再试一次', async (t, is) => {
  await onFail(t, [{ action: 'stop' }]); await t.api('/__d3/force', { kind: 'form.save', mode: 'status', status: 500, times: 1 });
  await t.start([small()], { pace: 'fast' }); const h = await t.until(['held', 'finished']); is('没停', h.status === 'held'); is('不让重试', h.error?.retryable);
  await t.call('retry'); await t.page.waitForTimeout(300); const s = await t.until(['finished', 'held']); is('重试没成', s.status === 'finished');
});
await test('清单外动作、多余参数、只许人点的按钮都拒绝', async (t, is) => {
  await onFail(t, [{ action: 'stop' }]); const a = small(); a.steps.splice(2, 0, { id: 'evil', seq: 9, action: 'form.publish', params: {}, say: '发布', status: 'pending' });
  await t.start([a], { pace: 'fast' }); let s = await t.until(['held', 'finished']); is('发布没拦', s.error?.code === 'UNSUPPORTED'); await t.call('stop'); await t.open(); await onFail(t, [{ action: 'stop' }]);
  const b = small(); b.steps[3].params.html = '<b>'; await t.start([b], { pace: 'fast' }); s = await t.until(['held', 'finished']); is('多余参数没拦', s.error?.code === 'UNSUPPORTED');
  const r = await t.page.evaluate(() => window.__d3.engine.hand.click(document.querySelector('[data-ai-human="designer.clear"]')).then(() => 'clicked', (e) => e.code ?? e.name)); is(`清空画布 ${r}`, r !== 'clicked');
});
await test('页面在后台：接着搭完', async (t, is) => {
  await t.page.evaluate(() => { Object.defineProperty(document, 'hidden', { get: () => window.__hide, configurable: true }); window.__hide = false; });
  await t.start([small(), small('b')], { pace: 'normal' }); await t.untilStep('拖等级');
  await t.page.evaluate(() => { window.__hide = true; document.dispatchEvent(new Event('visibilitychange')); });
  const s = await t.until(['finished', 'held'], 120000); is('没搭完', s.status === 'finished');
  await t.page.evaluate(() => { window.__hide = false; document.dispatchEvent(new Event('visibilitychange')); }); is('保存数', saves(await t.dump()) === 2);
});
await test('刷新后接着搭：已做过的写入不重做，没保存的画布重来', async (t, is) => {
  await pauseAt(t, '写选项'); const p = small(); await t.start([p], { pace: 'fast' }); await t.until(['held']); await t.page.waitForTimeout(300);
  const id = (await t.dump()).columns[0].id; await t.open();
  const q = JSON.parse(JSON.stringify(p)); q.recovered = true; q.target.column_id = id; q.steps[0].status = 'done'; q.steps[1].status = 'done';
  q.steps.splice(2, 0, { id: 'r1bxs0v2', seq: 0, action: 'tree.openForm', params: { column_id: id }, say: '重新打开', status: 'pending' });
  q.fields.x.id = 'field_old'; await t.start([q], { pace: 'fast' }); const s = await t.until(['finished', 'held']); const db = await t.dump();
  is('没搭完', s.status === 'finished'); is('多建了', db.columns.length === 1); is('字段数', db.defs[id]?.body.schema.fieldSchema.length === 2); is('改名重复', db.writes.filter((w) => w.kind === 'column.rename').length === 1);
});
await test('人自己的保存不带 AI 标记、不受影响', async (t, is) => {
  await pauseAt(t, '写选项'); await t.start([small()], { pace: 'fast' }); await t.until(['held']);
  await t.page.locator('[data-ai="designer.save"]').click(); await t.page.waitForTimeout(1200); const db = await t.dump(); const w = db.writes.at(-1);
  is('人的保存带了标记', w.kind === 'form.save' && !w.ai); await t.call('resume'); await t.page.waitForTimeout(300); const s = await t.until(['finished', 'held'], 60000);
  is('没接上', s.status === 'finished'); const d = await t.dump(); is('内容不对', Object.values(d.defs)[0].body.schema.fieldSchema.length === 2); is('违规', !d.bad.length);
});
console.log('意外情况 通过', ok, '/', n);
