import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createSseParser } from './ai-guide-sse';

const STREAM =
  ':      \nevent: turn\ndata: {"turn_id":7,"session_id":3}\n\n' +
  'event: answer\ndata: {"delta":"第一步\\n点「新增」"}\n\n' +
  'event: answer_reset\ndata: []\n\n';

test('整块到达：注释行忽略，帧按顺序解析', () => {
  const p = createSseParser();
  const frames = p.push(STREAM);
  assert.deepEqual(
    frames.map((f) => f.event),
    ['turn', 'answer', 'answer_reset'],
  );
  assert.deepEqual(frames[0].data, { turn_id: 7, session_id: 3 });
  assert.deepEqual(frames[1].data, { delta: '第一步\n点「新增」' });
  assert.deepEqual(p.flush(), []);
});

test('逐字到达、CRLF 换行，结果和整块一样', () => {
  for (const text of [STREAM, STREAM.replace(/\n/g, '\r\n')]) {
    const p = createSseParser();
    const frames = [...text].flatMap((c) => p.push(c)).concat(p.flush());
    assert.deepEqual(frames, createSseParser().push(STREAM));
  }
});

test('结尾没有空行的最后一帧由 flush 取出；半截 JSON 丢掉', () => {
  const p = createSseParser();
  assert.deepEqual(p.push('event: done\ndata: {"turn":{"id":1}}'), []);
  assert.deepEqual(p.flush(), [{ event: 'done', data: { turn: { id: 1 } } }]);
  const q = createSseParser();
  q.push('event: done\ndata: {"turn":{"id"');
  assert.deepEqual(q.flush(), []);
});
