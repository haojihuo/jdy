import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { AiStudioMessage } from '@/service/api/ai-studio';
import {
  type AiItem,
  type LiveTurn,
  type LocalSend,
  type ThreadInput,
  type UserItem,
  agentsSummary,
  asksToConfirm,
  buildThread,
  quickReplies,
  describeSelection,
  expertTitle,
  humanText,
  processText,
  timeLabel,
} from './thread';

const at = (s: number) => new Date(Date.UTC(2026, 11, 15, 2, 0, s)).toISOString();

function msg(id: number, patch: Partial<AiStudioMessage>): AiStudioMessage {
  return {
    id,
    stage: 'clarify',
    role: 'system',
    kind: 'say',
    content: '',
    repair_round: 0,
    created_at: at(id),
    blueprint_id: null,
    selection: null,
    ops: null,
    ...patch,
  };
}
const said = (id: number, text: string, patch: Partial<AiStudioMessage> = {}) =>
  msg(id, { role: 'user', content: text, ...patch });
const status = (id: number, text: string, patch: Partial<AiStudioMessage> = {}) =>
  msg(id, { kind: 'status', payload: { lines: [{ key: 'a', text, state: 'done' }] }, ...patch });
const thought = (id: number, text: string, patch: Partial<AiStudioMessage> = {}) =>
  msg(id, { kind: 'thinking', payload: { scopes: [{ scope: null, label: null, text }] }, ...patch });
const say = (id: number, text: string, patch: Partial<AiStudioMessage> = {}) => msg(id, { content: text, ...patch });

const base: ThreadInput = {
  messages: [],
  intentText: '',
  createdAt: at(0),
  locals: [],
  live: null,
  waiting: false,
  formNames: {},
};
const local = (patch: Partial<LocalSend> = {}): LocalSend => ({
  clientId: 'c1',
  text: '加个供应商',
  attachments: [],
  selection: null,
  model: 'auto',
  deepThink: true,
  state: 'sending',
  error: '',
  createdAt: at(50),
  afterId: 0,
  ...patch,
});
const liveTurn = (patch: Partial<LiveTurn> = {}): LiveTurn => ({
  turnId: 't2',
  startedAt: at(10),
  baselineId: 10,
  thinking: [],
  thinkingBusy: false,
  seconds: null,
  lines: [],
  agents: [],
  says: [],
  actionIds: [],
  error: '',
  ...patch,
});
const build = (patch: Partial<ThreadInput>) => buildThread({ ...base, ...patch }).filter((i) => i.type !== 'time');
const shape = (patch: Partial<ThreadInput>) => build(patch).map((i) => i.type);

test('老会话：首句需求是第一条我的消息，没有单独的卡片', () => {
  const items = build({ intentText: '做个设备巡检系统', messages: [status(1, '分析完成')] });
  assert.equal((items[0] as UserItem).text, '做个设备巡检系统');
  assert.deepEqual(items.map((i) => i.type), ['user', 'ai']);
});

test('新会话首句已经是一条消息，不重复摆', () => {
  assert.deepEqual(shape({ intentText: '做个巡检', messages: [said(1, '做个巡检'), status(2, '完成')] }), ['user', 'ai']);
});

test('一个回合的过程、思考、回答合成一条 AI 消息', () => {
  const items = build({ messages: [said(1, '改一下'), thought(2, '先看看'), status(3, '已修改'), say(4, '改好了')] });
  assert.equal(items.length, 2);
  const ai = items[1] as AiItem;
  assert.equal(ai.thinking[0].text, '先看看');
  assert.equal(ai.lines.length, 1);
  assert.equal(ai.says[0].text, '改好了');
});

test('连着两个回合分成两条：没有回合编号也分得开', () => {
  const messages = [said(1, '好'), status(2, '理解完成'), thought(3, 'x'), thought(4, 'y'), status(5, '目录好了'), say(6, '看看目录')];
  assert.deepEqual(shape({ messages }), ['user', 'ai', 'ai']);
  const withIds = [status(1, 'a', { turn_id: 't1' }), say(2, 'b', { turn_id: 't1' }), say(3, 'c', { turn_id: 't2' })];
  assert.deepEqual(shape({ messages: withIds }), ['ai', 'ai']);
});

test('按下发送：我的气泡和「正在分析」立刻都在', () => {
  const items = build({ locals: [local()], waiting: true });
  assert.deepEqual(items.map((i) => i.type), ['user', 'ai']);
  assert.equal((items[0] as UserItem).state, 'sending');
  assert.equal((items[1] as AiItem).live, true);
});

test('服务端回执到了：本地那份让位，key 不变，界面不闪', () => {
  const before = build({ locals: [local()], waiting: true });
  const after = build({
    locals: [local({ state: 'sent' })],
    messages: [said(11, '加个供应商', { client_id: 'c1' })],
    live: liveTurn(),
  });
  assert.deepEqual(after.map((i) => i.key), before.map((i) => i.key));
});

test('直播结束换成落库的那份，key 不变，不会出现两份', () => {
  const user = said(11, '加个供应商', { client_id: 'c1' });
  const stored = [user, thought(12, '想'), status(13, '好了'), say(14, '加好了')];
  const live = build({ messages: stored, live: liveTurn({ thinking: [{ key: '', label: '', text: '想' }] }) });
  const done = build({ messages: stored });
  assert.deepEqual(live.map((i) => i.key), done.map((i) => i.key));
  assert.equal(live.length, 2);
});

test('刷新页面接上的回合：按开始时间认，上一回合同一秒的答复不会被藏起来', () => {
  const messages = [said(1, '改'), say(9, '改好了', { created_at: at(10) }), status(11, '生成中', { created_at: at(10) })];
  const items = build({ messages, live: liveTurn({ baselineId: null }) });
  assert.equal((items[1] as AiItem).says[0].text, '改好了');
  assert.equal(items.length, 3);
});

test('没发出去的气泡留在原来的位置，带着原因和附件', () => {
  const file = { id: 7, filename: '部门.xlsx' } as never;
  const items = build({
    locals: [local({ state: 'failed', error: '网络不通', afterId: 2, attachments: [file] })],
    messages: [said(1, 'a'), say(2, 'b'), said(3, 'c'), say(4, 'd')],
  });
  const failed = items[2] as UserItem;
  assert.equal(failed.error, '网络不通');
  assert.equal(failed.attachments.length, 1);
  assert.equal((items[3] as UserItem).text, 'c');
});

test('上一条还在收尾就说了下一句：排在后面', () => {
  const items = build({ locals: [local({ queued: true, afterId: 1 })], messages: [said(1, 'a')], live: liveTurn() });
  assert.deepEqual(items.map((i) => i.type), ['user', 'ai', 'user']);
});

test('只发附件不写字也是一条消息', () => {
  const items = build({ messages: [said(1, '', { attachments: [{ id: 1, filename: 'a.xlsx' } as never] })] });
  assert.equal((items[0] as UserItem).attachments.length, 1);
});

test('已确认的需求排在复核之前，目录排在生成之前', () => {
  const messages = [
    said(1, '做个系统'),
    status(2, '需求分析完成'),
    thought(3, '客户选了 3 个模块'),
    status(4, '复核完成'),
    status(5, '目录规划完成', { stage: 'outline' }),
    say(6, '目录已生成', { stage: 'outline' }),
    status(7, '生成字段', { stage: 'fields' }),
  ];
  const notes = [
    { kind: 'clarify' as const, text: '已确认需求', details: [] },
    { kind: 'outline' as const, text: '已确认目录', details: [] },
  ];
  assert.deepEqual(
    build({ messages, notes }).map((i) => (i.type === 'note' ? i.kind : i.type)),
    ['user', 'ai', 'clarify', 'ai', 'ai', 'outline', 'ai'],
  );
});

test('确认卡跟着提出它的消息；没说挂哪就按时间就近', () => {
  const byPayload = build({ messages: [said(1, '删掉'), say(2, '请确认', { payload: { action_id: 5 } })], actions: [{ id: 5, created_at: at(2) }] });
  assert.deepEqual((byPayload[1] as AiItem).actionIds, [5]);
  const byTime = build({ messages: [say(2, 'a'), said(5, 'x'), say(6, 'b')], actions: [{ id: 9, created_at: at(3) }] });
  assert.deepEqual((byTime[0] as AiItem).actionIds, [9]);
});

test('回合失败的原因写在最后一条 AI 消息上；没留下消息就补一条', () => {
  const a = build({ messages: [said(1, 'a'), status(2, 'x')], failure: '模型没有响应' });
  assert.equal((a[1] as AiItem).error, '模型没有响应');
  const b = build({ messages: [said(1, 'a')], failure: '模型没有响应' });
  assert.equal((b[1] as AiItem).error, '模型没有响应');
  const c = build({ locals: [local({ state: 'failed' })], failure: '旧的' });
  assert.deepEqual(c.map((i) => i.type), ['user']);
});

test('没收尾的过程行，历史里不再转圈', () => {
  const items = build({ messages: [msg(1, { kind: 'status', payload: { lines: [{ key: 'a', text: '在跑', state: 'running' }] } })] });
  assert.equal((items[0] as AiItem).lines[0].state, 'done');
});

test('专家怎么称呼、怎么收成一行', () => {
  assert.equal(expertTitle('安全生产专家'), '安全生产专家智能体');
  assert.equal(expertTitle('采购'), '采购专家智能体');
  const agents = [
    { expert_id: 2, name: '危化品专家', role: 'member', scope: '台账', state: 'done' },
    { expert_id: 1, name: '安全生产专家', role: 'lead', scope: '', state: 'done' },
    { expert_id: 2, name: '危化品专家', role: 'member', scope: '出入库', state: 'done' },
    { expert_id: 3, name: '设备专家', role: 'member', scope: '巡检', state: 'done' },
  ] as const;
  assert.equal(agentsSummary([...agents]), '由安全生产专家等 3 位专家完成');
  assert.equal(agentsSummary([agents[1]]), '由安全生产专家完成');
});

test('零碎文字', () => {
  assert.equal(describeSelection({ kind: 'field', ids: ['a', 'b'] }), '2 个字段');
  assert.equal(humanText('把 AI 小工具「铭牌识别」（toolId=12）挂到「设备」表单上'), '把 AI 小工具「铭牌识别」挂到「设备」表单上');
  assert.equal(processText([{ key: 'a', text: '一', state: 'done' }, { key: 'b', text: '二', state: 'running' }]), '二');
  assert.equal(processText([{ key: 'a', text: '检查出几处不对，正在改', state: 'failed' }]), '检查出几处不对，没有做成');
  assert.equal(processText([{ key: 'a', text: '正在规划目录', state: 'failed' }]), '没有做成');
  const now = new Date(2026, 11, 15, 12, 0);
  assert.equal(timeLabel(new Date(2026, 11, 15, 9, 5).toISOString(), now), '09:05');
  assert.equal(timeLabel(new Date(2026, 11, 14, 9, 5).toISOString(), now), '昨天 09:05');
  assert.equal(timeLabel('不是时间', now), '');
});

test('改完自动重查的那一回合先落库了，也不排到还在放思考的这条前面', () => {
  const live = {
    turnId: 'a', startedAt: at(2), baselineId: 1, thinking: [], thinkingBusy: true, seconds: 11,
    lines: [], agents: [], says: [], actionIds: [], error: '',
  };
  const messages = [said(1, '改下拉'), say(2, '改好了', { turn_id: 'a' }), say(3, '检查过了', { turn_id: 'b' })];
  const now = build({ messages, live });
  assert.deepEqual(now.map((i) => i.type), ['user', 'ai']);
  assert.equal((now[1] as AiItem).live, true);
  const after = build({ messages });
  assert.equal(after[1].key, now[1].key);
  assert.equal(after.length, 3);
});

test('「同意，另外……」：后台补记的追加那句不再多画一条用户气泡', () => {
  const thread = buildThread({
    ...base,
    messages: [
      said(1, '同意，另外整改完了要有人去复查。'),
      status(2, '正在执行方案', { turn_id: 't1' }),
      said(3, '整改完了要有人去复查', { turn_id: 't1' }),
      say(4, '方案已执行。复查人我加上了。', { turn_id: 't1' }),
    ],
  });
  const users = thread.filter((i): i is UserItem => i.type === 'user');
  assert.deepEqual(
    users.map((u) => u.text),
    ['同意，另外整改完了要有人去复查。'],
  );
});

test('真的又说了一遍同样的话（新回合、自己发的）照样画出来', () => {
  const thread = buildThread({
    ...base,
    messages: [
      said(1, '加个复查人'),
      say(2, '加好了。', { turn_id: 't1' }),
      said(3, '加个复查人'),
      say(4, '已经有了。', { turn_id: 't2' }),
      said(5, '复查人', { turn_id: 't3' }),
    ],
  });
  assert.equal(thread.filter((i) => i.type === 'user').length, 3);
});

test('先猜再确认的回答才摆「可以 / 不对」', () => {
  assert.ok(asksToConfirm('你说的应该是「检查记录」里的「整改期限」，改成必须填，可以吗？'));
  assert.ok(asksToConfirm('这样行吗?'));
  assert.ok(!asksToConfirm('改好了。'));
  assert.ok(!asksToConfirm('可以吗？我先说一下情况，然后再改。'));
});

test('回复末尾说可以撤回：给一个「撤回」；自己带撤回按钮或说没有可撤回的就不给', () => {
  assert.deepEqual(quickReplies({ text: '这是我上一步改的：加了复查人。要回到改之前，点那条消息下面的「撤回这次改动」就行。', blueprintId: null }), ['撤回']);
  assert.deepEqual(quickReplies({ text: '改好了。改得不对的话，可以撤回。', blueprintId: 7 }), []);
  assert.deepEqual(quickReplies({ text: '最近没有可以撤回的改动。', blueprintId: null }), []);
  assert.deepEqual(quickReplies({ text: '你说的是「整改期限」吧，改成必须填，可以吗？', blueprintId: null }), ['可以', '不对']);
});
