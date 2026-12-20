import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  layoutRankingBar,
  rankingBarAxis,
  resolveRankingBarScale,
  widestRankingValueLabel,
} from './ranking-bar-layout';

test('全部为非负数时零点在左，正数向右按最大值缩放', () => {
  const scale = resolveRankingBarScale([60, 30, 0]);
  assert.equal(scale.polarity, 'non-negative');
  assert.equal(scale.magnitude, 60);
  assert.deepEqual(layoutRankingBar(60, scale), {
    widthPercent: 100,
    origin: 'start',
    draw: true,
  });
  assert.deepEqual(layoutRankingBar(30, scale), {
    widthPercent: 50,
    origin: 'start',
    draw: true,
  });
  assert.equal(layoutRankingBar(0, scale).draw, false);
});

test('全部为非正数时零点在右，负数向左增长', () => {
  const scale = resolveRankingBarScale([-8, -2, 0]);
  assert.equal(scale.polarity, 'non-positive');
  assert.equal(scale.magnitude, 8);
  const bar = layoutRankingBar(-2, scale);
  assert.equal(bar.origin, 'end');
  assert.equal(bar.draw, true);
  assert.equal(bar.widthPercent, 25);
  assert.ok(bar.widthPercent >= 0);
});

test('正负混合时零点在中间，两侧按同一最大绝对值缩放', () => {
  const scale = resolveRankingBarScale([60, -2, 0]);
  assert.equal(scale.polarity, 'mixed');
  assert.equal(scale.magnitude, 60);
  const negative = layoutRankingBar(-2, scale);
  const positive = layoutRankingBar(60, scale);
  assert.equal(negative.origin, 'center-negative');
  assert.equal(positive.origin, 'center-positive');
  assert.equal(negative.widthPercent, 50 * (2 / 60));
  assert.equal(positive.widthPercent, 50);
  assert.ok(negative.widthPercent > 0);
  assert.ok(negative.widthPercent < positive.widthPercent);
});

test('单条负数不是从左侧铺满的正向条', () => {
  const scale = resolveRankingBarScale([-2]);
  const bar = layoutRankingBar(-2, scale);
  assert.equal(scale.polarity, 'non-positive');
  assert.equal(bar.origin, 'end');
  assert.equal(bar.widthPercent, 100);
});

test('全 0 不除零也不画色条', () => {
  const scale = resolveRankingBarScale([0, 0]);
  assert.equal(scale.polarity, 'non-negative');
  assert.equal(scale.magnitude, 0);
  assert.deepEqual(layoutRankingBar(0, scale), {
    widthPercent: 0,
    origin: 'none',
    draw: false,
  });
});

function visualWidth(text: string): number {
  let width = 0;
  for (const char of text) {
    width += /[\d,.-]/.test(char) ? 1 : 2;
  }
  return width;
}

test('数值列按格式化后最宽的文本预留，不看数值大小', () => {
  const current = widestRankingValueLabel(['2.0分', '-9.0分', '273.5分'], visualWidth);
  assert.equal(current.text, '273.5分');
  assert.equal(current.width, visualWidth('273.5分'));

  const refreshed = widestRankingValueLabel(['-0.5万元', '1,000'], visualWidth);
  assert.equal(refreshed.text, '-0.5万元');
  assert.ok(refreshed.width > visualWidth('1,000'));
  assert.deepEqual(widestRankingValueLabel([], visualWidth), { text: '', width: 0 });
});

test('零点和方向只按正负分布放在公共轨道上', () => {
  assert.deepEqual(rankingBarAxis('non-negative'), {
    show: true,
    zero: 'start',
    positive: true,
    negative: false,
  });
  assert.deepEqual(rankingBarAxis('non-positive'), {
    show: true,
    zero: 'end',
    positive: false,
    negative: true,
  });
  assert.deepEqual(rankingBarAxis('mixed'), {
    show: true,
    zero: 'center',
    positive: true,
    negative: true,
  });
  assert.equal(rankingBarAxis('none').show, false);
});

test('空值不参与比例，也不当成真实 0', () => {
  const scale = resolveRankingBarScale([null, undefined, 10]);
  assert.equal(scale.polarity, 'non-negative');
  assert.equal(scale.magnitude, 10);
  assert.equal(layoutRankingBar(null, scale).draw, false);
  const onlyEmpty = resolveRankingBarScale([null, undefined]);
  assert.equal(onlyEmpty.polarity, 'none');
  assert.equal(onlyEmpty.magnitude, 0);
  assert.equal(layoutRankingBar(null, onlyEmpty).widthPercent, 0);
});
