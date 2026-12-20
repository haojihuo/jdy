import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { StudioAgent } from '../chat/thread';
import { seatName } from './swarm-seat';

const agent = (patch: Partial<StudioAgent>): StudioAgent => ({
  expert_id: 1,
  name: '安全生产专家',
  role: 'lead',
  scope: '隐患上报单',
  state: 'working',
  ...patch,
});

test('有专家负责的显示专家名，后端先做完了也不变', () => {
  assert.equal(seatName({ index: 0, name: '隐患上报单' }, [agent({})]), '安全生产专家');
  assert.equal(seatName({ index: 0, name: '隐患上报单' }, [agent({ state: 'done' })]), '安全生产专家');
});

test('没有归属的显示「智能体 n」', () => {
  assert.equal(seatName({ index: 2, name: '设备台账' }, [agent({})]), '智能体 3');
  // 还没领到活的，不能匹配到范围为空的专家
  assert.equal(seatName({ index: 0, name: '' }, [agent({ scope: '' })]), '智能体 1');
});

test('同一张表单换过专家，以正在做的为准', () => {
  const agents = [agent({ state: 'done' }), agent({ expert_id: 2, name: '设备专家' })];
  assert.equal(seatName({ index: 0, name: '隐患上报单' }, agents), '设备专家');
});
