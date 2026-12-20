import assert from 'node:assert/strict';
import { test } from 'node:test';
import { normalizeMessageImagePosition, readMessageImagePosition } from './message-image-position';

test('任务的 bottom/top 与页面的 below/above 映射一致', () => {
  assert.equal(normalizeMessageImagePosition('bottom'), 'below');
  assert.equal(normalizeMessageImagePosition('top'), 'above');
  assert.equal(normalizeMessageImagePosition('below'), 'below');
  assert.equal(normalizeMessageImagePosition(''), undefined);
});

test('收件箱行从平铺或嵌套任务读取图片位置', () => {
  assert.equal(readMessageImagePosition({ imageposition: 'bottom' }), 'below');
  assert.equal(readMessageImagePosition({ taskmessage: { imageposition: 'bottom' } }), 'below');
});
