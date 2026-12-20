import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { GuideStreamEvent, GuideTurn, GuideVerdict } from '@/service/api/ai-guide';
import {
  copyText,
  failTurn,
  findLostTurn,
  groupSessions,
  isFileError,
  isSendKey,
  newTurnView,
  progressText,
  reduceTurn,
  retryFiles,
  settleTurn,
  unverifiedText,
} from './guide-turn';

const verdict: GuideVerdict = {
  support: 'partial',
  summary: '扫码能做，自动扣库存做不到。',
  points: [{ name: '扫码报修', support: 'yes', note: '表单可以生成二维码', refs: ['form.qr'] }],
  refs: [],
  nav: [],
  images: [],
  follow_ups: [],
};

const turn = (over: Partial<GuideTurn> = {}): GuideTurn => ({
  id: 5, session_id: 1, question: 'Q', status: 'done', support: 'partial', verdict, answer_md: '最终正文', steps: [], check: null,
  duration_ms: 900, feedback: null, error: null, created_at: null, ...over,
}); // prettier-ignore

const play = (events: GuideStreamEvent[]) => events.reduce(reduceTurn, newTurnView('Q'));
const step = (index: number, title: string): GuideStreamEvent => ({
  event: 'step',
  data: { index, title, status: 'done', count: 3 },
});

test('事件依次并入；done 用最终结果替换，标识不变', () => {
  const events: GuideStreamEvent[] = [
    { event: 'turn', data: { turn_id: 5, session_id: 1 } },
    step(0, '检索教程资料'),
    { event: 'ping', data: { elapsed: 3 } },
    { event: 'verdict', data: verdict },
    { event: 'answer', data: { delta: '第一' } },
    { event: 'answer', data: { delta: '步' } },
  ];
  const live = play(events);
  assert.deepEqual([live.id, live.answer, live.status, live.streaming], [5, '第一步', 'running', true]);
  const done = reduceTurn(live, { event: 'done', data: { turn: turn() } });
  assert.deepEqual([done.answer, done.status, done.streaming, done.uid], ['最终正文', 'done', false, live.uid]);
});

const plan: GuideVerdict = {
  ...verdict,
  mode: 'plan',
  points: [{ name: '学员档案', feature: '表单', support: 'yes', basis: 'combined', note: '建一张表', refs: [] }],
  plan: { edition: 'basic', why: '20 人够用', needs: [] },
  assumptions: ['按一个校区算'],
  questions: [],
}; // prettier-ignore

test('需求分析：进度文字、重试方式、复制内容都区分得出是建议', () => {
  assert.equal(progressText({ attachments: [], steps: [{ index: 0, title: '拆开需求，逐项检索资料', status: 'done', count: 20 }], verdict: null }), '正在分析需求：找到 20 条相关资料…');
  assert.equal(progressText({ attachments: [], steps: [], verdict: plan }), '正在写搭建方案…');
  // 自动识别成需求分析的，重试时直接按需求分析来；用户指定过的，失败了也保留
  assert.equal(settleTurn(newTurnView('Q'), turn({ verdict: plan })).mode, 'analysis');
  assert.equal(settleTurn(newTurnView('Q', 'analysis'), turn({ status: 'failed', verdict: null })).mode, 'analysis');
  assert.equal(settleTurn(newTurnView('Q'), turn()).mode, 'auto');
  const text = copyText(settleTurn(newTurnView('Q'), turn({ verdict: plan })));
  assert.match(text, /学员档案：可以搭，建一张表/);
  assert.match(text, /建议版本：基础版，20 人够用/);
  assert.match(text, /以下是建议的搭建方案，供参考：\n\n最终正文/);
}); // prettier-ignore

test('answer_reset：作废的结论和正文一起清掉，步骤保留', () => {
  const v = play([
    step(0, 'a'),
    { event: 'verdict', data: verdict },
    { event: 'answer', data: { delta: 'x' } },
    { event: 'answer_reset', data: [] },
  ]);
  assert.deepEqual([v.verdict, v.answer, v.steps.length], [null, '', 1]);
});

test('停止：保留已显示的内容；迟到的事件不再改动', () => {
  const live = play([{ event: 'verdict', data: verdict }, { event: 'answer', data: { delta: '半截' } }]);
  const stopped = settleTurn(live, turn({ status: 'cancelled', verdict: null, answer_md: null, steps: null }));
  assert.deepEqual([stopped.status, stopped.answer, stopped.verdict], ['cancelled', '半截', verdict]);
  assert.equal(reduceTurn(stopped, { event: 'answer', data: { delta: '!' } }), stopped);
  assert.equal(reduceTurn(stopped, { event: 'done', data: { turn: turn() } }), stopped);
});

test('出错：带上说明和编号，没有说明时用默认的', () => {
  const v = play([{ event: 'error', data: { message: '资料库是空的', code: 'GUIDE_KB_EMPTY' } }]);
  assert.deepEqual([v.status, v.error, v.errorCode, v.streaming], ['failed', '资料库是空的', 'GUIDE_KB_EMPTY', false]);
  assert.match(play([{ event: 'error', data: {} }]).error, /稍后重试/);
  assert.equal(failTurn(newTurnView('Q'), '断了').error, '断了');
});

test('进度只有一行，去掉步骤前缀', () => {
  assert.equal(progressText(newTurnView('Q')), '正在查资料…');
  assert.equal(progressText(play([step(0, '检索教程资料')])), '找到 3 条相关资料，正在核对…');
  assert.equal(progressText(play([step(0, 'x'), step(1, '再查：金蝶')])), '正在查资料：金蝶');
  assert.equal(progressText(play([step(0, '读资料：导入、导出')])), '正在查资料：导入、导出');
  assert.equal(progressText(play([step(0, 'x'), { event: 'verdict', data: verdict }])), '正在写回答…');
});

test('未核实提示', () => {
  assert.equal(unverifiedText(null), '');
  assert.equal(unverifiedText({ fixes: ['x'], unverified: [] }), '');
  assert.match(unverifiedText({ fixes: [], unverified: ['「导入」', '500条'] }), /核对：「导入」、500条$/);
  assert.match(unverifiedText({ fixes: [], unverified: [...'abcdefgh'] }), /f 等$/);
});

test('复制：结论在前，去掉角标和符号', () => {
  const v = settleTurn(newTurnView('Q'), turn({ answer_md: '### 怎么做\n1. 点**保存**[1][2]' }));
  assert.equal(
    copyText(v),
    '部分支持：扫码能做，自动扣库存做不到。\n- 扫码报修：支持，表单可以生成二维码\n\n怎么做\n1. 点保存',
  );
});

test('回车换行，Ctrl+回车发送，输入法选字不发送', () => {
  const key = { key: 'Enter', shiftKey: false, isComposing: false, keyCode: 13, ctrlKey: true };
  assert.ok(!isSendKey({ ...key, ctrlKey: false }));
  assert.ok(isSendKey(key));
  assert.ok(!isSendKey({ ...key, shiftKey: true }));
  assert.ok(!isSendKey({ ...key, isComposing: true }));
  assert.ok(!isSendKey({ ...key, keyCode: 229 }));
  assert.ok(!isSendKey({ ...key, key: 'a' }));
});

test('断线找回：只认提问之后新建的同一句', () => {
  const turns = [turn({ id: 3 }), turn({ id: 8, question: '别的' })];
  assert.equal(findLostTurn(turns, 'Q', 3), undefined);
  assert.equal(findLostTurn([...turns, turn({ id: 9 })], 'Q', 3)?.id, 9);
});

test('会话按天分组', () => {
  const now = new Date(2026, 11, 12, 10);
  const at = (d: number, h = 9) => new Date(2026, 11, d, h).toISOString();
  const s = (id: number, t: string | null) => ({ id, title: null, turn_count: 1, last_active_at: t });
  const g = groupSessions([s(1, at(12)), s(2, at(11, 23)), s(3, at(7)), s(4, at(1)), s(5, null)], now);
  assert.deepEqual(
    g.map((x) => [x.label, x.items.map((i) => i.id)]),
    [['今天', [1, 5]], ['昨天', [2]], ['7 天内', [3]], ['更早', [4]]],
  ); // prettier-ignore
});

const file = {
  id: 9, session_id: 1, kind: 'document', filename: '价格表.xlsx', ext: 'xlsx', size_bytes: 10, status: 'pending', error: null, extractor: null,
  model: null, digest: null, created_at: null,
} as const; // prettier-ignore

test('附件：重试只在服务端没建成这一轮时再带一次；被拒绝的放回输入框', () => {
  const view = newTurnView('Q', 'auto', [file]);
  assert.deepEqual(retryFiles(view), [file]);
  assert.deepEqual(retryFiles({ ...view, id: 5 }), []);
  assert.ok(isFileError('ATTACHMENT_NOT_USABLE'));
  assert.ok(isFileError('ATTACHMENTS_DISABLED'));
  assert.ok(!isFileError('GUIDE_DAILY_LIMIT'));
  // 出错的那一轮服务端没带回附件时，已经显示的要留着
  assert.deepEqual(settleTurn(view, turn({ status: 'failed' })).attachments, [file]);
});

test('改配置时的进度说人话', () => {
  assert.equal(progressText(newTurnView('Q', 'auto', [file])), '正在读附件…');
  assert.equal(progressText(play([step(0, '查看平台现在的设置')])), '正在查看平台现在的设置…');
  assert.equal(progressText(play([step(0, '准备确认卡')])), '正在准备确认卡…');
});

test('断线找回：贴了密钥的问题在服务端是打过码的', () => {
  const masked = turn({ id: 9, question: '密钥改成（已隐藏）' });
  assert.equal(findLostTurn([masked], '密钥改成abcdef123', 3)?.id, 9);
  assert.equal(findLostTurn([masked], '密钥改成abcdef123', 9), undefined);
});
