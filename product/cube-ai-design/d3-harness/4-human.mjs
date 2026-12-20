// 人在随机时刻插手 N 次（默认 100）：多久停住、有没有留下多余或错位的字段、接着搭完和没被打断的一样
import { RICH, audit, boot, med } from './lib.mjs';
const N = Number(process.argv[2] ?? 100);
let seed = Number(process.argv[3] ?? 7);
const rnd = () => ((seed = (seed * 1103515245 + 12345) & 0x7fffffff) / 0x7fffffff);
const golden = {};
const stops = []; const bad = []; let total = 0; let round = 0; let during = {};
while (total < N) {
  const t = await boot({ width: round % 2 ? 1280 : 1440, height: 800 });
  await t.page.evaluate(() => {
    const w = (window.__w = { human: 0, last: 0, what: '' });
    for (const e of ['pointerdown', 'mousedown', 'click', 'pointermove', 'pointerup', 'mouseup', 'input', 'change', 'keydown']) {
      window.addEventListener(e, (ev) => {
        if (ev.isTrusted) { if (!w.human && ['pointerdown', 'keydown'].includes(e)) { w.human = performance.now(); w.last = 0; w.what = window.__d3.engine.snapshot.caption; } } else if (w.human) w.last = performance.now();
      }, true);
    }
  });
  const plan = [RICH()];
  const speed = ['normal', 'slow', 'fast'][round % 3];
  if (golden[0] === undefined) { // 先不打断地搭一遍作对照
    await t.page.evaluate(() => window.__d3.engine.on('change', (s) => s.caption === '保存' && s.status === 'running' && (window.__d3.before = window.__d3.shape())));
    await t.start(plan, { speed: 'fast', pace: 'normal' }); await t.until(['finished', 'held']);
    golden[0] = await t.page.evaluate(() => window.__d3.before);
    await t.api('/__d3/reset'); await t.open();
    await t.browser.close(); round += 1; continue;
  }
  await t.page.evaluate(() => window.__d3.engine.on('change', (s) => s.caption === '保存' && s.status === 'running' && (window.__d3.before = window.__d3.shape())));
  await t.start(plan, { speed, pace: 'slow' });
  const from = total;
  const at = Math.floor(rnd() * Number(process.argv[4] ?? 24)); // 从随机的一步开始插手，前后都打断得到
  await t.page.waitForFunction((n) => window.__d3.log.receipts.length >= n || window.__d3.engine.snapshot.status !== 'running', at, { timeout: 120000 }).catch(() => {});
  for (;;) {
    if (total - from >= 10) { await t.until(['finished', 'held']); break; } // 一张最多打断 10 次，让三种速度、两种宽度都轮到
    await t.page.waitForTimeout(250 + rnd() * 1500);
    const s = await t.snap();
    if (s.status !== 'running') break;
    if (total >= N) { await t.until(['finished', 'held']); break; }
    await t.page.evaluate(() => Object.assign(window.__w, { human: 0, last: 0 }));
    const kind = Math.floor(rnd() * 4);
    if (kind === 0) await t.page.mouse.click(700, 30);
    else if (kind === 1) await t.page.keyboard.press('Escape');
    else if (kind === 2) await t.page.mouse.click(t.page.viewportSize().width - 60, 30 + 0);
    else await t.page.keyboard.press('F8');
    if (kind === 2) await t.page.keyboard.press('Escape');
    await t.page.waitForTimeout(420);
    const w = await t.page.evaluate(() => ({ ...window.__w }));
    const after = await t.snap();
    if (after.status === 'finished') break;
    if (after.status !== 'held') { bad.push([total, '没停', after.caption, kind]); continue; }
    total += 1;
    const ms = w.last ? Math.round(w.last - w.human) : 0;
    stops.push(ms); if (ms > 200) bad.push([total, `停住用了 ${ms}ms`, w.what, kind]);
    during[after.caption.slice(0, 10)] = (during[after.caption.slice(0, 10)] ?? 0) + 1;
    const still = await t.page.evaluate(async () => { const a = window.__d3.raw(); await new Promise((r) => setTimeout(r, 150)); return a === window.__d3.raw(); });
    if (!still) bad.push([total, '停住以后画布还在变', after.caption]);
    if (total % 25 === 0) await t.shot(`human-${total}`);
    await t.call('resume');
    const back = await t.page.waitForFunction(() => window.__d3.engine.snapshot.status !== 'held', null, { timeout: 5000 }).catch(() => null);
    if (!back) { bad.push([total, '接不回来', JSON.stringify(after)]); break; }
  }
  const end = await t.snap();
  // 领了凭证、还没动手就被打断：凭证作废，下次重领，不算问题
  const problems = (await audit(t, plan)).problems.filter((x) => x !== '有凭证领了没用');
  const now = await t.page.evaluate(() => window.__d3.before);
  const tag = `第 ${round} 张（${speed}）`;
  if (end.status !== 'finished') { bad.push([tag, end.status, end.caption, end.hold?.text]); await t.shot(`human-bad-${round}`); }
  if (problems.length) bad.push([tag, ...problems.slice(0, 5)]);
  if (now !== golden[0]) bad.push([tag, '内容和没打断的不一样', now?.slice(0, 0)]);
  if (t.errors.length) bad.push([tag, ...t.errors]);
  console.log(tag, '累计插手', total, end.status, problems.length ? problems[0] : '');
  round += 1;
  await t.browser.close();
  if (round > 40) break;
}
stops.sort((a, b) => a - b);
console.log('插手', total, '次；停住 中位', med(stops), 'ms，95%', stops[Math.floor(stops.length * 0.95)], 'ms，最长', stops.at(-1), 'ms；问题', bad.length);
console.log(JSON.stringify(during));
bad.slice(0, 20).forEach((b) => console.log('  ', JSON.stringify(b)));
