import assert from 'node:assert/strict';
import { test } from 'node:test';
import { clampPoint, covers, dodge, homeOf } from './layout';
import { duration, pointsText, remainText } from './words';

const area = { left: 220, top: 90, width: 1060, height: 710 };
const strip = { width: 760, height: 58 };
const win = { width: 360, height: 520 };

test('默认位置都在主区域里，设计器里让开右侧属性栏', () => {
  const s = homeOf('strip', strip, area);
  assert.equal(s.left, 370);
  assert.ok(s.top + strip.height <= area.top + area.height);
  assert.equal(homeOf('window', win, area).left - homeOf('window', win, area, 330).left, 330);
});

test('拖出边界会被拉回来；窗口比区域还大时贴左上', () => {
  assert.deepEqual(clampPoint({ left: -50, top: 9999 }, win, area), { left: 220, top: 280 });
  assert.deepEqual(clampPoint({ left: 900, top: 900 }, { width: 2000, height: 2000 }, area), { left: 220, top: 90 });
});

test('不挡就不动，挡住就让开', () => {
  const home = homeOf('strip', strip, area);
  const far = { left: 400, top: 200, width: 80, height: 30 };
  assert.equal(dodge(home, strip, area, far), home);
  // 主区域里随便点哪儿，细条和对话窗都让得开
  for (const size of [strip, win]) {
    for (let x = area.left; x < area.left + area.width - 60; x += 40) {
      for (let y = area.top; y < area.top + area.height - 30; y += 30) {
        const target = { left: x, top: y, width: 60, height: 30 };
        const p = dodge(homeOf(size === strip ? 'strip' : 'window', size, area), size, area, target);
        assert.ok(!covers(p, size, target), `${size.width} 挡住了 ${x},${y}`);
      }
    }
  }
});

test('时间和点数的说法', () => {
  assert.equal(duration(3), '马上好');
  assert.equal(duration(41), '约 45 秒');
  assert.equal(duration(80), '约 1 分 20 秒');
  assert.equal(duration(117), '约 2 分钟');
  assert.equal(duration(700), '约 12 分钟');
  assert.equal(remainText(null), '正在估算时间');
  assert.equal(pointsText(20, 40), '20～40 点');
  assert.equal(pointsText(1200, 1200), '1,200 点');
});
