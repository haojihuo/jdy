import assert from 'node:assert/strict';
import test from 'node:test';
import { uploadFailText, videoPickError } from './promo-upload';

const MB = 1024 * 1024;

test('pick: format and size', () => {
  assert.equal(videoPickError({ name: 'a.mp4', size: 5 * MB }, 20), '');
  assert.equal(videoPickError({ name: 'A.MOV', size: 5 * MB }, 20), '');
  assert.match(videoPickError({ name: 'a.avi', size: MB }, 20), /转成 MP4/);
  assert.match(videoPickError({ name: 'a.mkv', size: MB }, 20), /转成 MP4/);
  assert.match(videoPickError({ name: 'big.mp4', size: 30 * MB }, 20), /超过 20MB/);
  assert.equal(videoPickError(null, 20), '');
});

test('upload failure: 413 and dropped connection on big files', () => {
  assert.match(uploadFailText({ isAxiosError: true, response: { status: 413 } }, 30 * MB, 20), /20MB/);
  assert.match(uploadFailText({ isAxiosError: true, code: 'ERR_NETWORK' }, 30 * MB, 20), /上传上限/);
  assert.equal(uploadFailText({ isAxiosError: true, code: 'ERR_NETWORK' }, 1 * MB, 20), '');
  assert.equal(uploadFailText({ isAxiosError: true, response: { status: 500 } }, 30 * MB, 20), '');
});
