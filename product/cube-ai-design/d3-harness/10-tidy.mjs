// 停下来时收掉 AI 自己开的弹窗、下拉；人自己开的不碰。参数：轮数（默认 40）
// 四种停法：停止、权限收回（后台叫停）、执行权没了、暂停。两种时机：浮层已经开着、刚点完浮层还没弹出来
import { RICH, audit, boot } from './lib.mjs';
const N = Number(process.argv[2] ?? 40);
let seed = 5;
const rnd = () => ((seed = (seed * 1103515245 + 12345) & 0x7fffffff) / 0x7fffffff);
const LAYERS = `Array.from(document.querySelectorAll('.el-overlay, .el-popper')).filter((e) => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(e).display !== 'none' && getComputedStyle(e).visibility !== 'hidden' && !e.closest('[data-cube-ai-ui]'); })`;
const names = ['停止', '权限收回', '执行权没了', '暂停'];
const bad = []; let closed = 0; let resumed = 0; const seen = {};
for (let round = 0; round < N; round += 1) {
  const width = round % 2 ? 1280 : 1440;
  const t = await boot({ width, height: width === 1280 ? 720 : 900 });
  const way = names[round % 4];
  const early = round % 8 >= 4; // 后一半：点了打开浮层的那一下，浮层还没弹出来就停
  const plan = [RICH()];
  await t.start(plan, { pace: round % 3 ? 'slow' : 'normal' });
  // 跳过随机几个浮层再停，前后几种弹窗、下拉都轮到
  const skip = Math.floor(rnd() * 4);
  const hit = await t.page.evaluate(([skip, early, way, LAYERS]) => new Promise((res) => {
    const e = window.__d3.engine; let n = 0; let was = 0;
    const stopNow = (what) => { const fn = { 停止: () => e.stop(), 权限收回: () => e.hold({ kind: 'failed', text: '当前账号没有 AI 工作台权限' }), 执行权没了: () => e.hold({ kind: 'lost', text: '执行权没了' }), 暂停: () => e.pause() }[way]; fn(); res(what); };
    const tick = () => {
      if (e.snapshot.status !== 'running') return res('没等到');
      const k = eval(LAYERS).length;
      if (k > was && (n += 1) > skip) {
        if (early) { stopNow(`${e.snapshot.caption}（刚点开）`); return; }
        setTimeout(() => stopNow(e.snapshot.caption), 250); return;
      }
      was = k;
      if (early && /批量|选项|数据来源|带出|默认/.test(e.snapshot.caption) && Math.random() < 0.02) { stopNow(`${e.snapshot.caption}（点之前）`); return; }
      requestAnimationFrame(tick);
    };
    tick();
  }), [skip, early, way, LAYERS]);
  await t.page.waitForTimeout(2600);
  const left = await t.page.evaluate((L) => eval(L).map((e) => (e.querySelector('.el-dialog__title, .el-message-box__title')?.textContent || e.className).slice(0, 40)), LAYERS);
  const s = await t.snap();
  seen[hit.replace(/\d+/g, '#').slice(0, 14)] = (seen[hit.replace(/\d+/g, '#').slice(0, 14)] ?? 0) + 1;
  if (left.length) { bad.push([round, width, way, hit, '还开着', left]); await t.shot(`tidy-bad-${round}`); } else closed += 1;
  if (round < 2 || (left.length && bad.length < 4)) await t.shot(`tidy-${way}-${width}`);
  // 暂停、权限收回之后接着搭，结果要和没打断的一样完整
  if (way === '暂停' || way === '权限收回') {
    await t.call(way === '暂停' ? 'resume' : 'retry');
    const end = await t.until(['finished', 'held']);
    const problems = (await audit(t, plan)).problems.filter((x) => x !== '有凭证领了没用');
    if (end.status === 'finished' && !problems.length) resumed += 1; else bad.push([round, way, '接着搭', end.status, end.hold?.text, ...problems.slice(0, 3)]);
  }
  if (t.errors.length) bad.push([round, ...t.errors]);
  await t.browser.close();
}
console.log(`停下 ${N} 次，AI 开的浮层收干净 ${closed} 次；暂停、权限收回后接着搭完 ${resumed} / ${N / 2}`);
console.log(JSON.stringify(seen));
bad.forEach((b) => console.log('  ', JSON.stringify(b)));

// 人自己开的不碰：人接手后自己点开一个下拉，再点停止，下拉还在
let kept = 0;
for (const width of [1280, 1440]) {
  const t = await boot({ width, height: width === 1280 ? 720 : 900 });
  await t.start([RICH()], { pace: 'normal' });
  await t.page.waitForFunction(() => window.__d3.log.receipts.length >= 6, null, { timeout: 120000 });
  await t.page.mouse.click(700, 30); // 人接手
  await t.until(['held']);
  await t.page.waitForTimeout(2200);
  const sel = t.page.locator('.component-properties-panel .el-select').first();
  await sel.scrollIntoViewIfNeeded();
  await sel.click();
  await t.page.waitForTimeout(500);
  const before = await t.page.evaluate((L) => eval(L).length, LAYERS);
  await t.call('stop');
  await t.page.waitForTimeout(2600);
  const after = await t.page.evaluate((L) => eval(L).length, LAYERS);
  await t.shot(`tidy-human-${width}`);
  console.log(width, '人自己开的下拉', before, '个，停止后', after, '个');
  if (before > 0 && after === before) kept += 1;
  await t.browser.close();
}
console.log('人自己开的浮层没被碰', kept, '/ 2');
