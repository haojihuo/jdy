import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { GuideCard } from '@/service/api/ai-guide-config';
import {
  canRedo,
  cardState,
  expiryText,
  isDeadEnd,
  isMoving,
  levelMeta,
  mergeCards,
  newerCard,
  nextText,
  outcomeText,
  progressOf,
  reviewOutcome,
  reviewTitle,
  stateLabel,
  stepViews,
} from './config-card';

const NOW = Date.parse('2026-12-16T10:00:00Z');
const at = (min: number) => new Date(NOW + min * 60_000).toISOString();
const card = (over: Partial<GuideCard> = {}): GuideCard => ({
  id: 1, version: 1, session_id: 1, turn_id: 1, step: 1, steps: 1, action: 'x', title: '改价', summary: '', level: 'L2', level_reason: '',
  status: 'pending', rows: [], impact: { companies: 0, text: '' }, effective: '', undo: '', cost: '', warnings: [], sources: [], verify: false,
  blocked: '', review: null, result: null, error: '', next: '', expires_at: at(30), decided_at: null, updated_at: null, ...over,
}); // prettier-ignore
const three = (a: Partial<GuideCard>) => [
  card({ id: 1, step: 1, steps: 3, ...a }),
  card({ id: 2, step: 2, steps: 3 }),
  card({ id: 3, step: 3, steps: 3 }),
];

test('到点就算过期，不等服务端改状态；已经处理过的不变', () => {
  assert.equal(cardState(card(), NOW), 'pending');
  assert.equal(cardState(card({ expires_at: at(0) }), NOW), 'expired');
  assert.equal(cardState(card({ expires_at: null }), NOW), 'pending');
  assert.equal(cardState(card({ status: 'done', expires_at: at(-5) }), NOW), 'done');
  assert.equal(expiryText(card(), NOW), '');
  assert.equal(expiryText(card({ expires_at: at(3) }), NOW), '还有 3 分钟过期');
});

test('前一步没成功，后面都不能点', () => {
  const blocked = (a: Partial<GuideCard>) => stepViews(three(a), NOW).map((s) => Boolean(s.blocked));
  assert.deepEqual(blocked({}), [false, true, true]);
  assert.deepEqual(blocked({ status: 'done' }), [false, false, true]);
  (['executing', 'reviewing', 'unknown', 'failed', 'rejected', 'review_rejected', 'withdrawn', 'stale', 'expired'] as const).forEach(
    (status) => assert.deepEqual(blocked({ status }), [false, true, true], status),
  );
});

test('服务端说不能点就不能点', () => {
  assert.equal(stepViews([card({ blocked: '没有权限' })], NOW)[0].blocked, '没有权限');
});

test('进度说清现在第几步、哪一步在等审核、停在哪', () => {
  const p = (a: Partial<GuideCard>) => progressOf(stepViews(three(a), NOW));
  assert.equal(p({}), '共 3 步，现在是第 1 步');
  assert.equal(p({ status: 'done' }), '共 3 步，现在是第 2 步');
  assert.equal(p({ status: 'reviewing' }), '共 3 步，第 1 步在等审核');
  assert.equal(p({ status: 'reviewing', required_approvals: 1 }), '共 3 步，第 1 步在等第二个人审核');
  assert.equal(p({ status: 'withdrawn' }), '共 3 步，停在第 1 步');
  assert.equal(p({ status: 'review_rejected' }), '共 3 步，停在第 1 步');
  assert.equal(progressOf(stepViews(three({}).map((c) => ({ ...c, status: 'done' as const })), NOW)), '3 步都完成了');
});

test('晚到的旧结果不覆盖新状态', () => {
  const done = card({ status: 'done', version: 2 });
  assert.equal(newerCard(done, card({ version: 1 })), done);
  const same = card({ status: 'done' });
  assert.equal(newerCard(same, card({ status: 'executing' })), same);
  assert.equal(newerCard(card({ status: 'unknown' }), same), same);
  assert.equal(newerCard(card({ status: 'reviewing' }), card({ status: 'review_rejected' })).status, 'review_rejected');
  assert.deepEqual(mergeCards([card({ id: 2, step: 2 })], [card()]).map((c) => c.id), [1, 2]);
});

test('结果的话：说清原来的设置有没有变', () => {
  const review = { id: 1, link: null, submitted_at: null, reviewer_name: '李四', reviewed_at: null, note: '价格太低' };
  assert.match(outcomeText(card({ review }), 'review_rejected'), /李四没有同意，原因：价格太低/);
  assert.match(outcomeText(card({ error: '版本号重复' }), 'failed'), /没有改成：版本号重复/);
  assert.match(outcomeText(card(), 'expired'), /没有执行/);
});

test('已撤回：终态，不给按钮，后面的步骤说明为什么停', () => {
  assert.equal(isDeadEnd('withdrawn'), true);
  assert.equal(isMoving('withdrawn'), false);
  assert.equal(canRedo('withdrawn'), false);
  assert.equal(canRedo('review_rejected'), true);
  assert.equal(stateLabel(card(), 'withdrawn'), '已撤回');
  assert.equal(outcomeText(card({ next: '后端的话' }), 'withdrawn'), '没有改动任何东西，想改请重新说一次');
  assert.equal(nextText(card({ next: '后端的话' }), 'withdrawn'), '');
  assert.equal(stepViews(three({ status: 'withdrawn' }), NOW)[1].blocked, '第 1 步已撤回，这一步先停下');
  const mine = card({ status: 'reviewing', version: 3 });
  assert.equal(newerCard(mine, card({ status: 'withdrawn', version: 4 })).status, 'withdrawn');
});

test('审核人数只认后端给的，没给就不说数字', () => {
  const l3 = (n?: number) => card({ level: 'L3', required_approvals: n });
  assert.equal(levelMeta(l3(1)).label, '重要改动，要另外 1 位审核人通过');
  assert.equal(levelMeta(l3(2)).label, '重要改动，要另外 2 位审核人通过');
  assert.equal(levelMeta(l3()).label, '重要改动，要审核人通过');
  assert.equal(stateLabel(l3(2), 'reviewing'), '等另外 2 个人审核');
  assert.equal(stateLabel(l3(), 'reviewing'), '等审核');
  assert.match(outcomeText(l3(2), 'reviewing'), /另外 2 位审核人/);
});

test('下一步只在有用时显示，不和上面那句重复', () => {
  const c = card({ next: '请让助手重新准备' });
  assert.equal(nextText(c, 'failed'), '请让助手重新准备');
  assert.equal(nextText(c, 'stale'), '请让助手重新准备');
  assert.equal(nextText(c, 'reviewing'), '');
  assert.equal(nextText(card(), 'review_rejected'), '原来的设置没有变');
});

test('审核通过了但没改成，审核人也要看得到', () => {
  assert.equal(reviewOutcome({ card_status: 'done' }), '');
  assert.equal(reviewOutcome({ card_status: 'failed', error: '价格重复' }), '审核已提交，但没有改成：价格重复');
  assert.match(reviewOutcome({ card_status: 'unknown', error: null }), /还在核对/);
  assert.equal(reviewTitle('改价', { card_status: 'expired' }), '改价（已过期）');
  assert.equal(reviewTitle('改价', { card_status: 'withdrawn' }), '改价');
});
