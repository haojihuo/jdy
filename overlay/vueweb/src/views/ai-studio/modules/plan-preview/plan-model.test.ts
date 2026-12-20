import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import type {
  AiStudioPlanCard,
  AiStudioPlanImpactResult,
  AiStudioPlanPreview,
  AiStudioPlanSummary,
  AiStudioProposal,
} from '@/service/api/ai-studio';
import {
  FLASH_TIMES,
  LEGEND,
  acceptOutcome,
  auditLines,
  cardChip,
  cardTone,
  countParts,
  editModeOf,
  fieldBadge,
  fieldTone,
  flashSets,
  groupChip,
  impactText,
  layoutGraph,
  legacyPlanOf,
  linkStyle,
  mergeImpact,
  modeTag,
  planAuditOf,
  planSummaryOf,
  previewGate,
  refinePlaceholder,
  sortCards,
  stripReconcile,
  summaryGate,
  tabBadge,
  typeText,
} from './plan-model';

/** 后端 A 组按契约 4.2 / 4.5 写的样例（ai-service/tests/Fixtures/plan/ 的副本） */
function sample(): AiStudioPlanPreview {
  return JSON.parse(readFileSync(new URL('./fixtures/preview.sample.json', import.meta.url), 'utf8')).data;
}
function impactSample(): AiStudioPlanImpactResult {
  return JSON.parse(readFileSync(new URL('./fixtures/impact.sample.json', import.meta.url), 'utf8')).data;
}
const card = (form: string) => sample().cards.find((c) => c.form === form)!;

test('状态 → 颜色：填写项、卡片、连线和契约 4.3 一一对应', () => {
  assert.deepEqual(
    ['add', 'change', 'delete', 'moved_in', 'moved_out', 'affected', 'invalid', 'same'].map(fieldTone),
    ['add', 'mod', 'del', 'add', 'del', 'mod', 'pend', 'same'],
  );
  assert.deepEqual(
    ['changed', 'new', 'removed', 'follows', 'related'].map((state) => cardTone({ state } as AiStudioPlanCard)),
    ['mod', 'add', 'del', 'mod', 'rel'],
  );
  assert.equal(linkStyle('added').tone, 'add');
  assert.equal(linkStyle('changed').tone, 'mod');
  assert.equal(linkStyle('removed').cross, true, 'removed 线中打 ✕');
  assert.equal(linkStyle('unchanged').dash, '6 5', '没变的灰虚线');
  assert.equal(linkStyle('moved').width, 3, '挪过去的紫粗虚线');
  assert.equal(linkStyle('moved').dash, '8 4');
  assert.equal(linkStyle('奇怪的值').tone, 'same');
});

test('角标文字：挪来 / 挪走 / 跟着变 / 会失效，方案卡色块里挪统一叫「挪」', () => {
  assert.equal(fieldBadge('moved_in'), '挪来');
  assert.equal(fieldBadge('moved_out'), '挪走');
  assert.equal(fieldBadge('affected'), '跟着变');
  assert.equal(fieldBadge('invalid'), '会失效');
  assert.equal(fieldBadge('same'), '');
  assert.deepEqual(groupChip('moved_out'), { tone: 'move', label: '挪' });
  assert.deepEqual(groupChip('invalid'), { tone: 'pend', label: '要你定' });
  assert.deepEqual(groupChip('affected'), { tone: 'mod', label: '跟着变' });
  assert.equal(cardChip(card('df:inspect_stats')).label, '报表 · 跟着变');
  assert.equal(cardChip(card('col_store')).label, '关联 · 不改');
});

test('图例六项，顺序和原型一样，固定在顶部用', () => {
  assert.deepEqual(
    LEGEND.map((l) => l.label),
    ['绿框 新增', '蓝框 修改', '红框 删除 / 断开', '灰色虚线 有关联，这次不改', '紫色虚线箭头 挪过去', '橙色虚线框 会失效，要你定'],
  );
});

test('页签角标：N 处 / 新的 / 要你定 / 关联 · 不改；第 2 版起有变化的优先挂「这版有变化」', () => {
  assert.deepEqual(tabBadge(card('col_inspect'), 2), { tone: 'm', text: '3 处' });
  assert.deepEqual(tabBadge(card('col_fix'), 2), { tone: 'v', text: '这版有变化' });
  assert.deepEqual(tabBadge(card('col_fix'), 1), { tone: 'p', text: '要你定' }, '第 1 版不说「这版有变化」');
  assert.deepEqual(tabBadge(card('col_recheck'), 2), { tone: 'a', text: '新的' });
  assert.deepEqual(tabBadge(card('col_store'), 2), { tone: 'r', text: '关联 · 不改' });
  assert.deepEqual(tabBadge({ ...card('col_inspect'), changed_since_view: true }, 1), { tone: 'v', text: '和刚才不一样' });
});

test('卡片排序：按后端 order；不在 order 里的按有改动 → 删除 → 新的 → 跟着变 → 只关联', () => {
  const cards = sample().cards;
  const reversed = [...cards].reverse();
  assert.deepEqual(
    sortCards(reversed, sample().order).map((c) => c.form),
    ['col_inspect', 'col_fix', 'col_recheck', 'df:inspect_stats', 'col_store'],
  );
  assert.deepEqual(
    sortCards(reversed, []).map((c) => c.form),
    ['col_fix', 'col_inspect', 'col_recheck', 'df:inspect_stats', 'col_store'],
  );
});

test('第 2 版只闪有变化的单据和项，其余不闪；只闪三下', () => {
  const sets = flashSets(sample());
  assert.deepEqual([...sets.forms].sort(), ['col_fix']);
  assert.ok(sets.items.has('col_fix:fld_fix_remark'));
  assert.equal(sets.items.has('col_inspect:fld_ins_store'), false);
  assert.equal(FLASH_TIMES, 3);

  const first = sample();
  first.plan.version = 1;
  const none = flashSets(first);
  assert.equal(none.forms.size + none.items.size, 0, '第 1 版什么都不闪');

  const stale = sample();
  stale.cards[0].changed_since_view = true;
  stale.forms.col_inspect.fields[1].changed_since_view = true;
  const view = flashSets(stale);
  assert.deepEqual([...view.viewForms], ['col_inspect']);
  assert.ok(view.viewItems.has('col_inspect:fld_ins_store'));
});

test('有没定的会失效项：〔就这样做〕不能做，跳到那张单；定了以后能做', () => {
  const preview = sample();
  assert.deepEqual(previewGate(preview), { ok: false, reason: 'invalid', focusForm: 'col_fix' });

  preview.invalid[0].resolved = { choice: 'manual' };
  preview.plan.blocked_by = [];
  preview.plan.can_accept = true;
  assert.deepEqual(previewGate(preview), { ok: true, reason: null, focusForm: null });

  preview.plan.status = 'expired';
  assert.equal(previewGate(preview).reason, 'expired');
});

test('方案卡：can_accept=false 时〔就这样做〕不发请求，跳到要你定的单据', () => {
  const summary: AiStudioPlanSummary = {
    id: 31,
    status: 'draft',
    version: 2,
    preview_hash: 'h',
    headline: '这次会动 4 张',
    groups: [
      { form: 'col_inspect', name: '巡检单', is_new: false, related_only: false, changed_since_previous: false, items: [{ status: 'delete', text: '删掉「备注」' }] },
      { form: 'col_fix', name: '整改单', is_new: false, related_only: false, changed_since_previous: true, items: [{ status: 'invalid', text: '「巡检备注」会失效，要你定' }] },
    ],
    counts: { add: 3, change: 4, delete: 2, invalid: 1 },
    invalid_count: 1,
    can_accept: false,
    blocked_by: ['invalid'],
    since_previous_summary: null,
    coverage_note: null,
  };
  assert.deepEqual(summaryGate(summary), { ok: false, reason: 'invalid', focusForm: 'col_fix' });
  assert.equal(summaryGate({ ...summary, can_accept: true }).ok, true);
});

test('方案上的计划摘要：plan_summary 和覆盖了 plan 两种放法都认；确认卡、老方案没有', () => {
  const summary = { id: 1, groups: [], can_accept: true } as unknown as AiStudioPlanSummary;
  const base = { plan: { summary: '老的', items: [{ title: 'a', detail: '' }] } } as unknown as AiStudioProposal;
  assert.equal(planSummaryOf(base), null);
  assert.equal(planSummaryOf({ ...base, plan_summary: summary }), summary);
  assert.equal(planSummaryOf({ ...base, plan: summary as never }), summary);
  assert.equal(planSummaryOf({ ...base, kind: 'confirm_destructive', plan_summary: summary }), null);
  assert.deepEqual(legacyPlanOf({ ...base, plan: summary as never }), { summary: '', items: [] }, '老卡片不崩');
  assert.equal(legacyPlanOf(base).items.length, 1);
});

test('数据条数：查到写数，查不到写没查到，绝不写 0；查询中写「正在查」', () => {
  assert.equal(impactText({ status: 'pending' }), '正在查已有数据…');
  assert.equal(impactText({ status: 'known', total: 126, filled: 37 }), '已有 126 张，其中 37 张填过');
  assert.equal(impactText({ status: 'known' }), '');
  assert.equal(impactText({ status: 'unknown', reason: 'timeout' }), '已有数据的条数没查到');
  assert.equal(impactText({ status: 'none' }), '还没发布，没有真实数据（演示数据会一起清掉）');
  assert.equal(impactText({ status: 'not_applicable' }), '');
  assert.ok(!/\b0\b/.test(impactText({ status: 'unknown', reason: 'no_full_scope' })));
});

test('/impact 补进原型：数字到位、没查的项不再挂「正在查」、平台新冒出的会失效项插最前并拦住', () => {
  const preview = sample();
  preview.invalid[0].resolved = { choice: 'manual' };
  preview.plan.can_accept = true;
  preview.plan.blocked_by = [];
  const impact = impactSample();
  const merged = mergeImpact(preview, impact);

  const inspect = merged.forms.col_inspect;
  assert.equal(inspect.records.total, 126);
  assert.equal(inspect.fields.find((f) => f.ref === 'fld_ins_remark')?.impact?.filled, 37);
  assert.equal(inspect.fields.find((f) => f.ref === 'fld_ins_no')?.impact, undefined);
  assert.equal(merged.forms.col_fix.flow?.running?.count, 4);
  assert.match(merged.forms.col_fix.flow?.running?.text ?? '', /4 张在流程里/);
  assert.notEqual(merged.forms.col_recheck.records.status, 'pending');
  assert.equal(merged.plan.can_accept, true);
  assert.equal(preview.forms.col_inspect.records.status, 'pending', '不改入参');

  impact.platform!.invalid_added = [{ ...sample().invalid[0], id: 'inv_platform_1', resolved: null }];
  const blocked = mergeImpact(preview, impact);
  assert.equal(blocked.invalid[0].id, 'inv_platform_1');
  assert.equal(blocked.plan.can_accept, false);
  assert.ok(blocked.plan.blocked_by.includes('invalid'));
  assert.equal(previewGate(blocked).focusForm, 'col_fix');

  assert.equal(mergeImpact(preview, { ...impact, plan_id: 999 }), preview, '别的计划的数字不补');
});

test('accept 被拦：认出 invalid_pending / stale 和要跳的单据、新 hash', () => {
  assert.deepEqual(
    acceptOutcome({ kind: 'accept_failed', rejected: [{ code: 'plan.invalid_pending', message: 'x' }], focus_form: 'col_fix' }),
    { code: 'plan.invalid_pending', focusForm: 'col_fix', previewHash: null },
  );
  assert.deepEqual(
    acceptOutcome({ kind: 'accept_failed', rejected: [{ code: 'plan.stale', message: 'x', data: { preview_hash: 'new' } }] }),
    { code: 'plan.stale', focusForm: null, previewHash: 'new' },
  );
  assert.equal(acceptOutcome({ kind: 'accepted', rejected: [] }), null);
});

test('文字：计数、类型白话 + 技术叫法、我还要改的提示、模式小字', () => {
  assert.deepEqual(
    countParts({ add: 3, change: 4, delete: 2, invalid: 1 }).map((p) => p.text),
    ['新增 3', '修改 4', '删除 2', '要你定 1'],
  );
  assert.deepEqual(countParts({ add: 1, change: 0, delete: 0, invalid: 0 }).map((p) => p.text), ['新增 1']);
  assert.equal(countParts({ add: 0, change: 0, delete: 0, invalid: 0 }, true).length, 3);
  assert.equal(typeText({ plain: '手写一行字', tech: '单行文本' }, false), '手写一行字');
  assert.equal(typeText({ plain: '手写一行字', tech: '单行文本' }, true), '手写一行字（单行文本）');
  assert.equal(refinePlaceholder('整改单'), '说说「整改单」哪里不对');
  assert.equal(modeTag('plan'), '先看方案');
  assert.equal(modeTag('direct'), '直接改');
  assert.equal(modeTag(null), '');
});

test('开关：能力接口和会话里谁有用谁，乱值不认', () => {
  const caps = { value: 'plan' as const, chosen: false, default: 'plan' as const, applicable: true };
  assert.equal(editModeOf(null, caps), caps);
  assert.equal(editModeOf({ ...caps, value: 'x' as never }, null), null);
});

test('总览布局：只关联 / 报表在上一排，动到的在下面；线两端都落在卡片边上、平行线错开', () => {
  const { cards, links } = sample();
  const g = layoutGraph(sortCards(cards, sample().order), links);
  assert.ok(g.boxes.col_store.y < g.boxes.col_inspect.y);
  assert.ok(g.boxes['df:inspect_stats'].y < g.boxes.col_fix.y);
  assert.equal(g.boxes.col_inspect.y, g.boxes.col_recheck.y);

  // 巡检单 → 整改单有两条（带入、挪），错开不重叠
  const pair = g.lines.filter((l) => l.link.from === 'col_inspect' && l.link.to === 'col_fix');
  assert.equal(pair.length, 2);
  assert.notEqual(pair[0].y1, pair[1].y1);

  // 线的终点（箭头）在用数据的一方附近
  const select = g.lines.find((l) => l.id === 'l_store_inspect_select')!;
  const target = g.boxes.col_inspect;
  const onEdge =
    select.x2 >= target.x - 1 && select.x2 <= target.x + target.w + 1 &&
    select.y2 >= target.y - 1 && select.y2 <= target.y + target.h + 1 &&
    (Math.abs(select.y2 - target.y) < 1 || Math.abs(select.x2 - target.x) < 1 || Math.abs(select.x2 - target.x - target.w) < 1);
  assert.ok(onEdge, '箭头落在巡检单的边上');
  assert.ok(g.width > 0 && g.height > 0);
});

test('/impact 没回来：还在「正在查」的改成没查到，不写 0', () => {
  const merged = mergeImpact(sample(), null, true);
  const remark = merged.forms.col_inspect.fields.find((f) => f.ref === 'fld_ins_remark')!;
  assert.equal(remark.impact?.status, 'unknown');
  assert.match(impactText(remark.impact), /没查到/);
  assert.equal(merged.forms.col_inspect.records.status, 'unknown');
});

test('和原型对账：全对上打 ✓；没做到的按单据说哪一项和原因；正文里重复的那段去掉', () => {
  const payload = {
    audit: {
      plan: {
        plan_id: 31,
        expected: 10,
        matched: 9,
        by_form: [
          { form: 'col_inspect', name: '巡检单', expected: 3, matched: 3, missing: [], extra: [] },
          { form: 'col_fix', name: '整改单', expected: 4, matched: 3, missing: [{ item: 'col_fix:fld_fix_due', text: '原型里的「整改期限」这次没加上', reason: '补丁器驳回' }], extra: [] },
        ],
        extra: [],
        estimated_forms: ['col_recheck'],
      },
    },
  };
  const audit = planAuditOf(payload)!;
  const out = auditLines(audit);
  assert.equal(out.ok, false);
  assert.ok(!out.title.includes('已按方案执行'));
  assert.deepEqual(out.lines.map((l) => l.text), ['巡检单：3 处 ✓', '整改单：原型里的「整改期限」这次没加上：补丁器驳回']);

  audit.matched = 10;
  audit.by_form[1].missing = [];
  audit.by_form[1].matched = 4;
  assert.equal(auditLines(audit).title, '和原型对账：2 张单据、原型里的 10 处都改好了 ✓');
  assert.equal(planAuditOf({ audit: { unmet: [] } }), null);

  const text = '改好了。\n\n和原型对账：4 张单据、原型里的 10 处都改好了 ✓\n巡检单：3 处 ✓\n整改单：4 处 ✓\n\n正在用的系统还没变。';
  assert.equal(stripReconcile(text), '改好了。\n\n正在用的系统还没变。');
  assert.equal(stripReconcile('没有对账'), '没有对账');
});
