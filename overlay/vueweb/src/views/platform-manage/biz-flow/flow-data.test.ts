import assert from 'node:assert/strict';
import test from 'node:test';
import { bizFlows } from './flows/index';
import type { BizFlow } from './flow-types';

const len = (s: string | undefined) => [...(s ?? '')].length;
const SIDE_ORDER = ['enterprise', 'partner', 'platform', 'system'];
/** 给平台管理员看的页面：不出现研发用语 */
const JARGON = /\b(API|billing|custops|ops-service|token|SKU|RBAC|TOTP|2FA|L3|webhook|cron|env|FD\d)\b|幂等|网关|回写|落库|回调|枚举|沙箱/i;

function texts(f: BizFlow): string[] {
  return [
    f.title, f.summary, f.when, ...f.platformDuties,
    ...f.lanes.flatMap((l) => [l.name, l.who]),
    ...f.steps.flatMap((s) => [s.title, s.desc, s.where ?? '', s.result ?? '', s.warn ?? '']),
    ...f.edges.map((e) => e.label ?? ''),
    ...(f.faqs ?? []).flatMap((q) => [q.q, q.a]),
  ];
}

test('流程编号不重复，related 指向真实存在的流程', () => {
  const ids = bizFlows.map((f) => f.id);
  assert.equal(new Set(ids).size, ids.length);
  for (const f of bizFlows) for (const r of f.related ?? []) assert.ok(ids.includes(r) && r !== f.id, `${f.id} → ${r}`);
});

for (const f of bizFlows) {
  test(`${f.id}：内容格式`, () => {
    assert.match(f.id, /^[a-z][a-z0-9-]+$/);
    assert.ok(len(f.title) <= 14 && len(f.summary) <= 60 && len(f.when) <= 40, '标题 / 说明过长');
    assert.ok(f.platformDuties.length <= 4 && f.platformDuties.every((d) => len(d) <= 40), '平台要做的事');
    assert.ok(f.lanes.length >= 2 && f.lanes.length <= 5, '泳道 2–5 条');
    const order = f.lanes.map((l) => SIDE_ORDER.indexOf(l.side));
    assert.deepEqual(order, [...order].sort((a, b) => a - b), '泳道按 企业 → 机构 → 平台 → 系统 排');
    for (const l of f.lanes) assert.ok(len(l.name) <= 10 && len(l.who) <= 24 && f.steps.some((s) => s.lane === l.id), `泳道 ${l.id}`);
    assert.ok(f.steps.length >= 5 && f.steps.length <= 14, `步骤 5–14，现在 ${f.steps.length}`);
    assert.ok((f.faqs ?? []).length <= 4);

    const cells = new Set<string>();
    const ids = new Set<string>();
    for (const s of f.steps) {
      assert.ok(!ids.has(s.id), `步骤编号重复 ${s.id}`);
      ids.add(s.id);
      const lane = f.lanes.find((l) => l.id === s.lane);
      assert.ok(lane, `${s.id} 的泳道不存在`);
      const cell = `${s.lane}:${s.col}`;
      assert.ok(!cells.has(cell), `${s.id} 和别的步骤叠在一格`);
      cells.add(cell);
      assert.ok(Number.isInteger(s.col) && s.col >= 0 && s.col <= 8, `${s.id} 列 0–8`);
      assert.ok(len(s.title) <= 12, `${s.id} 标题 ${len(s.title)} 字`);
      assert.ok(len(s.desc) <= 70 && len(s.result) <= 50 && len(s.warn) <= 60, `${s.id} 说明过长`);
      assert.ok(s.sources.length >= 1, `${s.id} 没写依据`);
      if (s.kind !== 'auto' && lane.side !== 'system') assert.ok(s.where, `${s.id} 没写在哪里操作`);
      if (s.path) assert.ok(lane.side === 'platform' && s.path.startsWith('/platform-manage/'), `${s.id} 的 path`);
    }
    assert.equal(f.steps.filter((s) => s.kind === 'start').length, 1, '恰好一个开始');
    assert.ok(f.steps.some((s) => s.kind === 'end'), '至少一个结束');
  });

  test(`${f.id}：连线走得通`, () => {
    const by = new Map(f.steps.map((s) => [s.id, s]));
    const seen = new Set<string>();
    for (const e of f.edges) {
      const a = by.get(e.from);
      const b = by.get(e.to);
      assert.ok(a && b && a !== b, `${e.from} → ${e.to}`);
      assert.ok(!seen.has(`${e.from}>${e.to}`), `连线重复 ${e.from} → ${e.to}`);
      seen.add(`${e.from}>${e.to}`);
      assert.ok(len(e.label) <= 8, e.label);
      if (e.kind === 'back') assert.ok(b.col <= a.col, `${e.from} → ${e.to} 不是往回`);
      else assert.ok(b.col > a.col || (b.col === a.col && b.lane !== a.lane), `${e.from} → ${e.to} 要往右或同列换人`);
    }
    for (const s of f.steps) {
      const out = f.edges.filter((e) => e.from === s.id);
      if (s.kind === 'decision') assert.ok(out.length >= 2 && out.every((e) => e.label), `${s.id} 判断要有两个以上带文字的分支`);
      if (s.kind === 'end') assert.equal(out.length, 0, `${s.id} 已结束不应再往下`);
      else assert.ok(out.length >= 1, `${s.id} 没有下一步`);
    }
    const reach = new Set([f.steps.find((s) => s.kind === 'start')!.id]);
    for (let n = -1; n !== reach.size; ) {
      n = reach.size;
      for (const e of f.edges) if (reach.has(e.from)) reach.add(e.to);
    }
    for (const s of f.steps) assert.ok(reach.has(s.id), `${s.id} 从开始走不到`);
  });

  test(`${f.id}：大白话`, () => {
    for (const t of texts(f)) assert.doesNotMatch(t, JARGON, t);
  });
}
