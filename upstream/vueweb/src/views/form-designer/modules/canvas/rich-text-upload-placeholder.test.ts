import { describe, expect, it } from 'vitest';
import {
  createRichTextUploadPlaceholder,
  stripRichTextUploadPlaceholders,
  uploadPlaceholderLabel,
} from './rich-text-upload-placeholder';

const HIDDEN_CHARS = new Set(['\u200B', '\u200C', '\u200D', '\u2060']);

function visibleText(token: string): string {
  return Array.from(token)
    .filter((char) => !HIDDEN_CHARS.has(char))
    .join('');
}

describe('rich text upload placeholder', () => {
  it('shows only the uploading label in the editor text', () => {
    const image = createRichTextUploadPlaceholder('image');
    const video = createRichTextUploadPlaceholder('video');

    expect(visibleText(image.token)).toBe(uploadPlaceholderLabel('image'));
    expect(visibleText(video.token)).toBe('[视频上传中...]');
    expect(image.token).not.toBe(video.token);
  });

  it('removes image and video uploading notes from editor html', () => {
    const image = createRichTextUploadPlaceholder('image');
    const video = createRichTextUploadPlaceholder('video');
    const stripped = stripRichTextUploadPlaceholders(
      `<p>前文${image.token}</p><p>${video.token}后文</p>`,
    );

    expect(stripped.image).toBe(true);
    expect(stripped.video).toBe(true);
    expect(stripped.html).toBe('<p>前文</p><p>后文</p>');
  });
});
