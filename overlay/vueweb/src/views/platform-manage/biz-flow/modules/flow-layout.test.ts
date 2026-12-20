import assert from 'node:assert/strict';
import test from 'node:test';
import type { FlowEdge, StepKind } from '../flow-types';
import { bizFlows } from '../flows/index';
import type { FlowLayout, LayoutSource, Rect } from './flow-layout';
import { arrowPath, layoutFlow, linePath, segments } from './flow-layout';

type StepInput = [id: string, lane: string, col: number, kind?: StepKind];
type EdgeInput = [from: string, to: string, label?: string, kind?: 'back'];

function flow(lanes: string[], steps: StepInput[], edges: EdgeInput[]): LayoutSource {
  return {
    lanes: lanes.map((id) => ({ id })),
    steps: steps.map(([id, lane, col, kind = 'action']) => ({ id, lane, col, kind })),
    edges: edges.map(([from, to, label, kind]) => ({ from, to, label, kind })),
  };
}

const overlap = (a: Rect, b: Rect) =>
  a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h;

/** 同向且压在一起的两段（十字交叉不算） */
const collinear = (a: Rect, b: Rect) =>
  (a.h === 0 && b.h === 0 && Math.abs(a.y - b.y) < 6 && a.x < b.x + b.w && b.x < a.x + a.w) ||
  (a.w === 0 && b.w === 0 && Math.abs(a.x - b.x) < 6 && a.y < b.y + b.h && b.y < a.y + a.h);

function check(name: string, f: LayoutSource, out: FlowLayout, strictLabels = true) {
  assert.equal(out.cards.length, f.steps.length);
  assert.equal(out.lines.length, f.edges.length, `${name}：每条线都要有路径`);
  out.cards.forEach((a, i) => {
    assert.ok(a.x >= 0 && a.x + a.w <= out.width && a.y >= 0 && a.y + a.h <= out.height);
    const lane = out.lanes.find((l) => l.id === f.steps[i].lane)!;
    assert.ok(a.y >= lane.y && a.y + a.h <= lane.y + lane.h, `${name}：${a.id} 出了泳道`);
    out.cards
      .slice(i + 1)
      .forEach((b) => assert.ok(!overlap(a, b), `${name}：${a.id} 和 ${b.id} 重叠`));
  });
  out.lines.forEach((line, i) => {
    const tag = `${name}：${line.edge.from} → ${line.edge.to}`;
    assert.ok(line.points.length >= 2, tag);
    for (const p of line.points) assert.ok(Number.isFinite(p.x) && Number.isFinite(p.y), tag);
    const segs = segments(line.points);
    for (const s of segs) {
      assert.ok(s.w === 0 || s.h === 0, `${tag} 不是直角`);
      assert.ok(s.w + s.h > 0, `${tag} 有空段`);
      assert.ok(
        s.x >= 0 && s.y >= 0 && s.x + s.w <= out.width && s.y + s.h <= out.height,
        `${tag} 出界`,
      );
      for (const c of out.cards) {
        // 判断卡片的斜边会让线头缩进去几像素，按内缩后的卡片算
        const inner = { x: c.x + 8, y: c.y + 1, w: c.w - 16, h: c.h - 2 };
        assert.ok(!overlap({ ...s, w: s.w || 0.1, h: s.h || 0.1 }, inner), `${tag} 穿过 ${c.id}`);
      }
    }
    out.lines.slice(i + 1).forEach((other) => {
      for (const a of segs) {
        for (const b of segments(other.points)) {
          assert.ok(!collinear(a, b), `${tag} 和 ${other.edge.from} → ${other.edge.to} 叠在一起`);
        }
      }
    });
    assert.ok(!/NaN|undefined/.test(linePath(line.points) + arrowPath(line.points)), tag);
    if (line.edge.label) {
      const { label } = line;
      assert.ok(label, tag);
      if (strictLabels) {
        for (const c of out.cards) assert.ok(!overlap(label, c), `${tag} 的文字压住 ${c.id}`);
        out.lines.forEach((o, k) => {
          if (k === i) return;
          if (o.label) assert.ok(!overlap(label, o.label), `${tag} 的文字叠在一起`);
          for (const s of segments(o.points)) {
            assert.ok(
              !overlap(label, { ...s, w: s.w || 0.1, h: s.h || 0.1 }),
              `${tag} 的文字压住别的线`,
            );
          }
        });
      }
    }
  });
}

const CASES: Record<string, LayoutSource> = {
  一条直线: flow(
    ['a', 'b'],
    [
      ['1', 'a', 0, 'start'],
      ['2', 'a', 1],
      ['3', 'a', 2],
      ['4', 'b', 2],
      ['5', 'b', 3, 'end'],
    ],
    [
      ['1', '2'],
      ['2', '3'],
      ['3', '4'],
      ['4', '5'],
    ],
  ),
  '同列连续换人、跨过中间泳道': flow(
    ['a', 'b', 'c', 'd'],
    [
      ['1', 'a', 0, 'start'],
      ['2', 'b', 0],
      ['3', 'c', 0],
      ['4', 'd', 1],
      ['5', 'a', 1],
      ['6', 'b', 1],
      ['7', 'd', 2, 'end'],
    ],
    [
      ['1', '2'],
      ['2', '3'],
      ['3', '4'],
      ['4', '5'],
      ['5', '6'],
      ['6', '7'],
      ['1', '3'],
      ['4', '7'],
    ],
  ),
  '判断分三路又汇合、两条退回': flow(
    ['a', 'b', 'c'],
    [
      ['1', 'a', 0, 'start'],
      ['2', 'b', 1, 'decision'],
      ['3', 'a', 2],
      ['4', 'b', 2],
      ['5', 'c', 2],
      ['6', 'b', 3, 'decision'],
      ['7', 'b', 4, 'end'],
      ['8', 'c', 4, 'end'],
    ],
    [
      ['1', '2'],
      ['2', '3', '资料不齐要补'],
      ['2', '4', '通过'],
      ['2', '5', '金额超过上限'],
      ['3', '6'],
      ['4', '6'],
      ['5', '6'],
      ['6', '7', '是'],
      ['6', '8', '否'],
      ['6', '1', '驳回重新提交', 'back'],
      ['4', '2', undefined, 'back'],
    ],
  ),
  '5 条泳道 9 列 14 步': flow(
    ['a', 'b', 'c', 'd', 'e'],
    [
      ['1', 'a', 0, 'start'],
      ['2', 'a', 1],
      ['3', 'e', 1],
      ['4', 'b', 2],
      ['5', 'c', 3, 'decision'],
      ['6', 'b', 4],
      ['7', 'd', 4],
      ['8', 'd', 5, 'decision'],
      ['9', 'e', 6],
      ['10', 'a', 6],
      ['11', 'c', 7],
      ['12', 'b', 7],
      ['13', 'a', 8, 'end'],
      ['14', 'e', 8, 'end'],
    ],
    [
      ['1', '2'],
      ['2', '3'],
      ['3', '4'],
      ['4', '5'],
      ['5', '6', '不通过'],
      ['5', '7', '通过'],
      ['6', '4', '改完重交', 'back'],
      ['7', '8'],
      ['8', '9', '同意'],
      ['8', '10', '不同意'],
      ['8', '5', '退回上一级', 'back'],
      ['9', '11'],
      ['9', '14'],
      ['10', '12'],
      ['11', '13'],
      ['12', '13'],
      ['12', '1', '重新来过', 'back'],
    ],
  ),
};

for (const [name, f] of Object.entries(CASES)) {
  for (const width of [0, 800, 1400, 2400]) {
    test(`排版：${name}（可用宽度 ${width}）`, () => check(name, f, layoutFlow(f, width)));
  }
}

test('宽度够时铺满，不够时保持最小卡片宽度、由外层横向滚动', () => {
  const f = CASES['一条直线'];
  const wide = layoutFlow(f, 1000);
  assert.equal(wide.width, 1000);
  const narrow = layoutFlow(f, 300);
  assert.ok(narrow.width > 300 && narrow.cards[0].w >= 138);
});

test('只差一点就放得下时把卡片收窄，不出现横向滚动', () => {
  const f = CASES['一条直线'];
  const natural = layoutFlow(f, 0).width;
  const out = layoutFlow(f, natural - 60);
  assert.equal(out.width, natural - 60);
  assert.ok(out.cards[0].w < 138 && out.cards[0].w >= 114);
});

test('中间有整列空着时不留空档', () => {
  const f = flow(
    ['a', 'b'],
    [
      ['1', 'a', 0, 'start'],
      ['2', 'a', 5],
      ['3', 'b', 8, 'end'],
    ],
    [
      ['1', '2'],
      ['2', '3'],
    ],
  );
  const out = layoutFlow(f);
  assert.ok(out.cards[1].x - out.cards[0].x < 260);
});

test('随机形状 300 张：不重叠、不穿卡片、线不叠', () => {
  let seed = 20261214;
  const rnd = (n: number) => {
    seed = (seed * 1103515245 + 12345) % 2147483648;
    return Math.floor((seed / 2147483648) * n);
  };
  let slowest = 0;
  for (let n = 0; n < 300; n += 1) {
    const lanes = ['a', 'b', 'c', 'd', 'e'].slice(0, 2 + rnd(4));
    const cols = 3 + rnd(7);
    const taken = new Set<string>();
    const steps: StepInput[] = [];
    const want = Math.min(14, lanes.length * cols - 1, 5 + rnd(10));
    while (steps.length < want) {
      const lane = lanes[rnd(lanes.length)];
      const col = rnd(cols);
      if (!taken.has(lane + col)) {
        taken.add(lane + col);
        steps.push([`${steps.length}`, lane, col, rnd(4) ? 'action' : 'decision']);
      }
    }
    const edges: EdgeInput[] = [];
    const seen = new Set<string>();
    for (let k = 0; k < want + 3; k += 1) {
      const [p, q] = [steps[rnd(want)], steps[rnd(want)]];
      const fwd = q[2] > p[2] || (q[2] === p[2] && q[1] !== p[1]);
      const back = !fwd || (q[2] === p[2] && rnd(2) === 0);
      const out = edges.filter((e) => e[0] === p[0]).length;
      if (p === q || seen.has(`${p[0]}>${q[0]}`) || out >= 3 || (back && rnd(3))) continue;
      seen.add(`${p[0]}>${q[0]}`);
      edges.push([
        p[0],
        q[0],
        p[3] === 'decision' ? ['是', '否', '资料不齐要补'][out] : undefined,
        back ? 'back' : undefined,
      ]);
    }
    const f = flow(lanes, steps, edges);
    const t = performance.now();
    const out = layoutFlow(f, 1000);
    slowest = Math.max(slowest, performance.now() - t);
    check(`随机 ${n}`, f, out, false);
  }
  console.log(`最慢一张 ${slowest.toFixed(0)} ms`);
});

for (const f of bizFlows) {
  test(`真实流程排版：${f.id}`, () => check(f.id, f, layoutFlow(f, 1040)));
}

test('退回线的类型原样保留，供画成虚线', () => {
  const out = layoutFlow(CASES['判断分三路又汇合、两条退回']);
  assert.equal(out.lines.filter((l) => (l.edge as FlowEdge).kind === 'back').length, 2);
});
