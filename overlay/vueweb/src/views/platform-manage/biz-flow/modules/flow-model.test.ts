import assert from 'node:assert/strict';
import test from 'node:test';
import type { BizFlow, FlowStep, StepKind } from '../flow-types';
import {
  groupFlows,
  isHandover,
  nextChoices,
  orderSteps,
  pathTo,
  readSummary,
  resolveQuery,
  shortWhere,
  viewSteps,
} from './flow-model';

const step = (id: string, lane: string, col: number, kind: StepKind = 'action'): FlowStep => ({
  id,
  lane,
  col,
  kind,
  title: id,
  desc: id,
  sources: ['x'],
});

const flow: BizFlow = {
  id: 'demo',
  group: 'enterprise',
  title: '企业购买套餐',
  summary: '',
  when: '',
  platformDuties: [],
  lanes: [
    { id: 'ent', side: 'enterprise', name: '企业付款人', who: '' },
    { id: 'plt', side: 'platform', name: '平台财务', who: '' },
    { id: 'sys', side: 'system', name: '系统自动', who: '' },
  ],
  steps: [
    step('start', 'ent', 0, 'start'),
    step('auto', 'sys', 1, 'auto'),
    step('mine', 'ent', 2),
    step('late', 'plt', 3, 'decision'),
    step('early', 'ent', 3),
    step('done', 'sys', 4, 'end'),
  ],
  edges: [
    { from: 'start', to: 'auto' },
    { from: 'auto', to: 'mine' },
    { from: 'mine', to: 'early' },
    { from: 'early', to: 'late' },
    { from: 'late', to: 'mine', label: '驳回', kind: 'back' },
    { from: 'late', to: 'done', label: '通过' },
  ],
};

test('顺序号按列排，同列有先后的按连线', () => {
  assert.deepEqual(
    orderSteps(flow).map((s) => s.id),
    ['start', 'auto', 'mine', 'early', 'late', 'done'],
  );
});

test('换人：中间隔着系统自动、又回到同一个人，不算换人；交给系统也不算', () => {
  const edge = (from: string, to: string) =>
    flow.edges.find((e) => e.from === from && e.to === to)!;
  assert.equal(isHandover(flow, edge('auto', 'mine')), false);
  assert.equal(isHandover(flow, edge('start', 'auto')), false);
  assert.equal(isHandover(flow, edge('early', 'late')), true);
  assert.deepEqual(
    viewSteps(flow)
      .filter((v) => v.handover)
      .map((v) => v.step.id),
    ['late'],
  );
});

test('下一步：往前的排前面，退回的排后面；结束没有下一步', () => {
  assert.deepEqual(
    nextChoices(flow, 'late').map((c) => c.edge.label),
    ['通过', '驳回'],
  );
  assert.deepEqual(nextChoices(flow, 'done'), []);
});

test('不是判断的岔路：第一条是顺序号最小的那条', () => {
  const fork = {
    ...flow,
    edges: [
      { from: 'start', to: 'mine' },
      { from: 'start', to: 'auto' },
    ],
  };
  assert.deepEqual(
    nextChoices(fork, 'start').map((c) => c.to.id),
    ['auto', 'mine'],
  );
});

test('从开始走到某一步的路线', () => {
  assert.deepEqual(pathTo(flow, 'early'), ['start', 'auto', 'mine', 'early']);
  assert.deepEqual(pathTo(flow, 'start'), ['start']);
});

test('栏目按名字和参与方筛选', () => {
  const other: BizFlow = {
    ...flow,
    id: 'b',
    group: 'overview',
    title: '三方全景',
    lanes: [flow.lanes[0]],
  };
  assert.deepEqual(
    groupFlows([flow, other]).map((g) => g.id),
    ['overview', 'enterprise'],
  );
  assert.deepEqual(
    groupFlows([flow, other], '套餐').flatMap((g) => g.items.map((f) => f.id)),
    ['demo'],
  );
  assert.deepEqual(
    groupFlows([flow, other], '', 'platform').flatMap((g) => g.items.map((f) => f.id)),
    ['demo'],
  );
  assert.deepEqual(groupFlows([flow, other], '没有这个'), []);
});

test('地址栏编号不存在时回到第一张；别的图的步骤不认', () => {
  assert.equal(resolveQuery([flow], { flow: 'nope' }).flow, flow);
  assert.equal(resolveQuery([flow], { flow: 'demo', step: 'mine' }).stepId, 'mine');
  assert.equal(resolveQuery([flow], { flow: ['demo'], step: 'nope' }).stepId, '');
  assert.equal(resolveQuery([], {}).flow, undefined);
});

test('菜单路径放不下时从前面省略，留下最后要点的地方', () => {
  assert.equal(shortWhere('费用中心 → 套餐', 200), '费用中心 → 套餐');
  assert.equal(shortWhere('平台管理 → 合作伙伴 → 入驻审核', 145), '… 合作伙伴 → 入驻审核');
  assert.equal(shortWhere('平台管理 → 合作伙伴 → 入驻审核', 70), '… 入驻审核');
  assert.equal(shortWhere('一个没有箭头但是很长很长的地方', 20), '一个没有箭头但是很长很长的地方');
});

test('正式站未开放：前缀换成标记，正文不重复', () => {
  assert.deepEqual(readSummary({ summary: '【正式站未开放】机构上架应用。' }), {
    notOpen: true,
    summary: '机构上架应用。',
  });
  assert.deepEqual(readSummary({ summary: '企业买套餐。' }), {
    notOpen: false,
    summary: '企业买套餐。',
  });
});
