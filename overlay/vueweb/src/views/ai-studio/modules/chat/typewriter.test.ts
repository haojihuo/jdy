import assert from 'node:assert/strict';
import { test } from 'node:test';
import { BASE_CPS, LIVE_MAX_CPS, SETTLE_MS, TAIL_MAX_CPS, Typewriter, charsPerSecond, safeCut } from './typewriter';

/** 手动走的时钟：run(毫秒) 期间按设定触发定时器 */
function rig(options: { instant?: () => boolean } = {}) {
  let now = 0;
  let id = 0;
  const timers = new Map<number, { at: number; run: () => void }>();
  const writer = new Typewriter({
    now: () => now,
    setTimer: (run, ms) => {
      id += 1;
      timers.set(id, { at: now + ms, run });
      return id;
    },
    clearTimer: (key) => timers.delete(key as number),
    ...options,
  });
  const run = (ms: number) => {
    const end = now + ms;
    for (;;) {
      const next = [...timers.entries()].sort((a, b) => a[1].at - b[1].at)[0];
      if (!next || next[1].at > end) break;
      timers.delete(next[0]);
      now = next[1].at;
      next[1].run();
    }
    now = end;
  };
  const shown = (key = '') => {
    const s = writer.sections.find((x) => x.key === key);
    return s ? s.full.slice(0, s.shown) : '';
  };
  return { writer, run, shown, timers };
}

test('速度：平时约 50 字/秒，积压多了适度加快，有上限', () => {
  assert.equal(charsPerSecond(10, false), BASE_CPS);
  assert.ok(charsPerSecond(300, false) > BASE_CPS);
  assert.equal(charsPerSecond(5000, false), LIVE_MAX_CPS);
  assert.equal(charsPerSecond(5000, true), TAIL_MAX_CPS);
  assert.equal(charsPerSecond(20, true), BASE_CPS);
});

test('一次到一大段，也是一点点放出来', () => {
  const { writer, run, shown } = rig();
  writer.push('', '', '想'.repeat(100));
  assert.equal(shown(), '');
  run(1000);
  assert.ok(shown().length >= 40 && shown().length <= 60, `1 秒放了 ${shown().length} 字`);
  run(2000);
  assert.equal(shown().length, 100);
});

test('思考没放完，后面的内容不出现；放完停一下才出现，而且按顺序', () => {
  const { writer, run } = rig();
  const out: string[] = [];
  writer.push('', '', '想'.repeat(100));
  writer.end();
  writer.whenCaughtUp(() => out.push('回答'));
  writer.whenCaughtUp(() => out.push('问题卡'));
  run(1500);
  assert.deepEqual(out, []);
  assert.equal(writer.busy, true);
  run(600 + SETTLE_MS);
  assert.deepEqual(out, ['回答', '问题卡']);
  assert.equal(writer.busy, false);
});

test('没有思考时，后面的内容立刻出现', () => {
  const { writer, timers } = rig();
  let ran = false;
  writer.whenCaughtUp(() => {
    ran = true;
  });
  assert.ok(ran);
  assert.equal(timers.size, 0);
});

test('说完一句又接着想：前一句不用等后面的思考', () => {
  const { writer, run } = rig();
  const out: string[] = [];
  writer.push('', '', '前'.repeat(50));
  writer.whenCaughtUp(() => out.push('第一句'));
  writer.push('', '', '后'.repeat(500));
  run(1400);
  assert.deepEqual(out, ['第一句']);
  assert.ok(writer.backlog > 0);
});

test('跳过：全部放出来，后面再到的也不逐字', () => {
  const { writer, shown, timers } = rig();
  const out: string[] = [];
  writer.push('', '', '想'.repeat(800));
  writer.whenCaughtUp(() => out.push('回答'));
  writer.skip();
  assert.equal(shown().length, 800);
  assert.deepEqual(out, ['回答']);
  writer.push('', '', '再想'.repeat(10));
  assert.equal(shown().length, 820);
  assert.equal(timers.size, 0);
});

test('切到后台、减少动态效果：不逐字，直接补齐', () => {
  let hidden = false;
  const { writer, run, shown } = rig({ instant: () => hidden });
  let ran = false;
  writer.push('', '', '想'.repeat(800));
  writer.whenCaughtUp(() => {
    ran = true;
  });
  run(500);
  assert.ok(shown().length < 100);
  hidden = true;
  run(100);
  assert.equal(shown().length, 800);
  assert.ok(ran);
});

test('刷新页面补回来的旧内容直接摆出来，新到的才逐字', () => {
  const { writer, run, shown } = rig();
  writer.push('', '', '旧'.repeat(300), true);
  assert.equal(shown().length, 300);
  assert.equal(writer.busy, false);
  writer.push('', '', '新'.repeat(100));
  run(500);
  assert.ok(shown().length > 300 && shown().length < 400);
});

test('多位专家：各占一段，一段放空了再放下一段', () => {
  const { writer, run, shown } = rig();
  writer.push('a', '安全生产专家', '甲'.repeat(60));
  writer.push('b', '危化品专家', '乙'.repeat(60));
  run(800);
  assert.ok(shown('a').length > 30);
  assert.equal(shown('b').length, 0);
  run(4000);
  assert.equal(shown('a').length, 60);
  assert.equal(shown('b').length, 60);
  assert.deepEqual(writer.sections.map((s) => s.label), ['安全生产专家', '危化品专家']);
});

test('换回合：还在等的会被放行，不会永远卡住', () => {
  const { writer } = rig();
  let ran = false;
  writer.push('', '', '想'.repeat(800));
  writer.whenCaughtUp(() => {
    ran = true;
  });
  writer.reset();
  assert.ok(ran);
  assert.equal(writer.busy, false);
});

test('不会把一个表情切成两半', () => {
  const text = '好😀的';
  assert.equal(safeCut(text, 2), 3);
  assert.equal(safeCut(text, 3), 3);
  const { writer, run, shown } = rig();
  writer.push('', '', '😀'.repeat(40));
  for (let i = 0; i < 40; i += 1) {
    run(33);
    assert.ok(!/[\uD800-\uDBFF]$/.test(shown()));
  }
});

test('两千字的思考，收尾阶段不会拖到让人等不下去', () => {
  const { writer, run } = rig();
  writer.push('', '', '想'.repeat(2000));
  writer.end();
  run(30_000);
  assert.equal(writer.backlog, 0);
});
