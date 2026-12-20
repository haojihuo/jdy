import assert from 'node:assert/strict';
import test from 'node:test';
import { BALL_SIZE, DEFAULT_SPOT, EDGE_GAP, TOP_GAP, clampToViewport, nudge, parseSpot, resolvePosition, spotFromDrop } from './dock-position';
import { formatBytes, hostOf, safeHttpUrl, signatures, unseenSections, visibleSections } from './dock-model';

const big = { width: 1920, height: 1080 };

test('松手吸到近的那一边', () => {
  assert.equal(spotFromDrop(300, 400, big).side, 'left');
  assert.equal(spotFromDrop(1200, 400, big).side, 'right');
  assert.equal(resolvePosition({ side: 'left', ratio: 0.5 }, big).x, EDGE_GAP);
  assert.equal(resolvePosition({ side: 'right', ratio: 0.5 }, big).x, 1920 - BALL_SIZE - EDGE_GAP);
});

test('窗口变小，按比例回到看得见的地方', () => {
  const spot = spotFromDrop(1800, 1000, big);
  for (const v of [{ width: 1280, height: 720 }, { width: 400, height: 300 }, { width: 40, height: 40 }]) {
    const p = resolvePosition(spot, v);
    assert.ok(p.x >= 0 && p.x <= Math.max(0, v.width - BALL_SIZE), `${v.width}: x=${p.x}`);
    assert.ok(p.y >= 0 && p.y <= Math.max(0, v.height - BALL_SIZE), `${v.height}: y=${p.y}`);
  }
});

test('不压顶栏，也不压输入框；输入框挡住时往上让', () => {
  assert.equal(resolvePosition({ side: 'right', ratio: 0 }, big).y, TOP_GAP);
  const composer = { left: 0, top: 880, right: 576, bottom: 1080 };
  const p = resolvePosition({ side: 'left', ratio: 0.95 }, big, [composer]);
  assert.ok(p.y + BALL_SIZE <= composer.top, `y=${p.y}`);
  // 球在右边时输入框碍不着它
  assert.ok(resolvePosition({ side: 'right', ratio: 0.95 }, big, [composer]).y > 880);
});

test('上下都被挡住时宁可压着也不消失', () => {
  const p = resolvePosition({ side: 'left', ratio: 0.5 }, { width: 400, height: 300 }, [{ left: 0, top: 0, right: 400, bottom: 300 }]);
  assert.ok(p.y >= 0 && p.y <= 300 - BALL_SIZE);
});

test('存坏的位置退回默认', () => {
  for (const raw of [null, '', '{', '[]', 'null', '{"side":"top","ratio":1}', '{"side":"left"}']) {
    assert.deepEqual(parseSpot(raw), DEFAULT_SPOT);
  }
  assert.deepEqual(parseSpot('{"side":"left","ratio":9}'), { side: 'left', ratio: 1 });
});

test('拖动出不了屏幕；方向键能挪', () => {
  assert.deepEqual(clampToViewport(-50, 5000, big), { x: 0, y: 1080 - BALL_SIZE });
  assert.equal(nudge({ side: 'right', ratio: 0.5 }, 'ArrowLeft')?.side, 'left');
  assert.equal(nudge({ side: 'right', ratio: 0.5 }, 'Enter'), null);
});

test('没权限时小工具整页不出现', () => {
  assert.ok(!visibleSections(false).includes('tools'));
  assert.equal(visibleSections(false).length, 9);
  assert.equal(visibleSections(true).length, 10);
});

test('R3：对话上下文排第一页，什么权限都能看', () => {
  assert.equal(visibleSections(false)[0], 'context');
  assert.equal(visibleSections(true)[0], 'context');
});

const note = (id: number, status: string) => ({ id, status }) as never;

test('红点：查完的资料算新，正在查的和没加载的不算', () => {
  const seen = signatures({ research: [note(1, 'done')] });
  assert.deepEqual(unseenSections(signatures({ research: [note(1, 'done'), note(2, 'pending')] }), seen), []);
  assert.deepEqual(unseenSections(signatures({ research: [note(2, 'done'), note(1, 'done')] }), seen), ['sources']);
  assert.deepEqual(unseenSections(signatures({}), seen), []);
  // 删光了不算新
  assert.deepEqual(unseenSections(signatures({ research: [] }), seen), []);
});

test('红点：没有专家时不亮，匹配到了才亮', () => {
  const none = signatures({ team: { lead: null, members: [] } });
  assert.deepEqual(unseenSections(none, {}), []);
  assert.deepEqual(unseenSections(signatures({ team: { lead: { expert_id: 3, name: 'x' }, members: [] } }), none), ['experts']);
});

test('资料链接只认 http / https', () => {
  assert.equal(safeHttpUrl('javascript:alert(1)'), '');
  assert.equal(safeHttpUrl('data:text/html,x'), '');
  assert.equal(safeHttpUrl('不是网址'), '');
  assert.equal(safeHttpUrl('https://www.gov.cn/a'), 'https://www.gov.cn/a');
  assert.equal(hostOf('https://www.gov.cn/a'), 'gov.cn');
});

test('文件大小', () => {
  assert.equal(formatBytes(0), '');
  assert.equal(formatBytes(300), '1 KB');
  assert.equal(formatBytes(2.5 * 1024 * 1024), '2.5 MB');
});
