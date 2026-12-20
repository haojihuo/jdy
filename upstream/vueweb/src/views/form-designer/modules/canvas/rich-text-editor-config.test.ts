import { describe, expect, it, vi } from 'vitest';
import { buildRichTextEditorConfig } from './rich-text-editor-config';
import {
  insertRichTextUploadPlaceholder,
  removeRichTextUploadPlaceholder,
} from './rich-text-upload-placeholder';

vi.mock('./rich-text-upload-placeholder', () => ({
  insertRichTextUploadPlaceholder: vi.fn(() => ({ token: '[图片上传中...]' })),
  removeRichTextUploadPlaceholder: vi.fn(),
  captureRichTextUploadEpoch: vi.fn(() => 1),
  isRichTextUploadEpochCurrent: vi.fn(() => true),
}));

describe('buildRichTextEditorConfig', () => {
  it('includes uploadImage config when image handler is provided', () => {
    const imageUploadHandler = vi.fn();
    const config = buildRichTextEditorConfig({ imageUploadHandler });

    expect(config.MENU_CONF?.uploadImage).toBeDefined();
    expect(typeof config.MENU_CONF?.uploadImage?.customUpload).toBe('function');
  });

  it('does not throw and omits upload config when handlers are not provided', () => {
    expect(() => buildRichTextEditorConfig({})).not.toThrow();

    const config = buildRichTextEditorConfig({
      placeholder: '请输入',
      readonly: false,
    });

    expect(config.MENU_CONF).toBeUndefined();
    expect(config.placeholder).toBe('请输入');
    expect(config.readOnly).toBe(false);
  });

  it('calls insertFn after image handler uploads successfully', async () => {
    const file = new File(['image'], 'photo.png', { type: 'image/png' });
    const imageUploadHandler = vi.fn(async (_file, insertFn) => {
      insertFn('https://example.com/photo.png');
    });
    const wangInsertFn = vi.fn();

    const config = buildRichTextEditorConfig({ imageUploadHandler });
    await config.MENU_CONF?.uploadImage?.customUpload(file, wangInsertFn);

    expect(imageUploadHandler).toHaveBeenCalledWith(file, expect.any(Function));
    expect(wangInsertFn).toHaveBeenCalledWith(
      'https://example.com/photo.png',
      'photo.png',
      'https://example.com/photo.png',
    );
  });

  it('calls insertFn after video handler uploads successfully', async () => {
    const file = new File(['video'], 'clip.mp4', { type: 'video/mp4' });
    const videoUploadHandler = vi.fn(async (_file, insertFn) => {
      insertFn('https://example.com/clip.mp4', 'https://example.com/poster.png');
    });
    const wangInsertFn = vi.fn();

    const config = buildRichTextEditorConfig({ videoUploadHandler });
    await config.MENU_CONF?.uploadVideo?.customUpload(file, wangInsertFn);

    expect(videoUploadHandler).toHaveBeenCalledWith(file, expect.any(Function));
    expect(wangInsertFn).toHaveBeenCalledWith(
      'https://example.com/clip.mp4',
      'https://example.com/poster.png',
    );
  });

  it('puts an uploading note in the editor and removes it after the image is inserted', async () => {
    const editor = { id: 'editor' };
    const file = new File(['image'], 'photo.png', { type: 'image/png' });
    const imageUploadHandler = vi.fn(async (_file, insertFn, hooks) => {
      hooks?.onStart?.();
      insertFn('https://example.com/photo.png');
    });
    const wangInsertFn = vi.fn();

    const config = buildRichTextEditorConfig({
      imageUploadHandler,
      getEditor: () => editor as never,
    });
    await config.MENU_CONF?.uploadImage?.customUpload(file, wangInsertFn);

    expect(insertRichTextUploadPlaceholder).toHaveBeenCalledWith(editor, 'image');
    expect(removeRichTextUploadPlaceholder).toHaveBeenCalledWith(editor, {
      token: '[图片上传中...]',
    });
    expect(wangInsertFn).toHaveBeenCalledWith(
      'https://example.com/photo.png',
      'photo.png',
      'https://example.com/photo.png',
    );
    expect(removeRichTextUploadPlaceholder.mock.invocationCallOrder[0]).toBeLessThan(
      wangInsertFn.mock.invocationCallOrder[0],
    );
  });

  it('removes the uploading note when the video upload fails', async () => {
    const editor = { id: 'editor' };
    const file = new File(['video'], 'clip.mp4', { type: 'video/mp4' });
    const videoUploadHandler = vi.fn(async (_file, _insertFn, hooks) => {
      hooks?.onStart?.();
    });
    const wangInsertFn = vi.fn();

    const config = buildRichTextEditorConfig({
      videoUploadHandler,
      getEditor: () => editor as never,
    });
    await config.MENU_CONF?.uploadVideo?.customUpload(file, wangInsertFn);

    expect(insertRichTextUploadPlaceholder).toHaveBeenCalledWith(editor, 'video');
    expect(removeRichTextUploadPlaceholder).toHaveBeenCalled();
    expect(wangInsertFn).not.toHaveBeenCalled();
  });

  it('does not register upload config when readonly', () => {
    const imageUploadHandler = vi.fn();
    const videoUploadHandler = vi.fn();

    const config = buildRichTextEditorConfig({
      readonly: true,
      imageUploadHandler,
      videoUploadHandler,
    });

    expect(config.readOnly).toBe(true);
    expect(config.MENU_CONF).toBeUndefined();
  });
});
