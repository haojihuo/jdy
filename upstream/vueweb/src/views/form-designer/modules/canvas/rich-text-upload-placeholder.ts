import { type IDomEditor, SlateEditor, SlateText, SlateTransforms } from '@wangeditor/editor';

const IMAGE_UPLOADING_LABEL = '[图片上传中...]';
const VIDEO_UPLOADING_LABEL = '[视频上传中...]';

export interface RichTextUploadPlaceholder {
  token: string;
}

let placeholderSeq = 0;
let uploadEpoch = 0;

/** 提交时作废尚未完成的上传，避免提示去掉之后又把文件插回正文。 */
export function dismissInFlightRichTextUploads(): void {
  uploadEpoch += 1;
}

export function captureRichTextUploadEpoch(): number {
  return uploadEpoch;
}

export function isRichTextUploadEpochCurrent(epoch: number): boolean {
  return epoch === uploadEpoch;
}

/** 用不可见字符区分同时进行的多次上传，正文里只看到提示文案。 */
function hiddenSuffix(seq: number): string {
  const bits = Math.max(1, seq).toString(2);
  let suffix = '\u2060';
  for (const bit of bits) {
    suffix += bit === '1' ? '\u200D' : '\u200C';
  }
  return `${suffix}\u2060`;
}

export function uploadPlaceholderLabel(kind: 'image' | 'video'): string {
  return kind === 'image' ? IMAGE_UPLOADING_LABEL : VIDEO_UPLOADING_LABEL;
}

export function createRichTextUploadPlaceholder(
  kind: 'image' | 'video',
): RichTextUploadPlaceholder {
  placeholderSeq += 1;
  return { token: `${uploadPlaceholderLabel(kind)}${hiddenSuffix(placeholderSeq)}` };
}

export function insertRichTextUploadPlaceholder(
  editor: IDomEditor,
  kind: 'image' | 'video',
): RichTextUploadPlaceholder {
  const placeholder = createRichTextUploadPlaceholder(kind);
  editor.restoreSelection();
  if (!editor.selection) {
    editor.focus(true);
  }
  if (!editor.selection) {
    editor.select(SlateEditor.end(editor, []));
  }
  editor.insertText(placeholder.token);
  return placeholder;
}

export function stripRichTextUploadPlaceholders(html: string): {
  html: string;
  image: boolean;
  video: boolean;
} {
  const image = stripUploadPlaceholderLabel(html, uploadPlaceholderLabel('image'));
  const video = stripUploadPlaceholderLabel(image.html, uploadPlaceholderLabel('video'));
  return { html: video.html, image: image.found, video: video.found };
}

function stripUploadPlaceholderLabel(
  html: string,
  label: string,
): { html: string; found: boolean } {
  let found = false;
  let result = '';
  let index = 0;
  while (index < html.length) {
    const at = html.indexOf(label, index);
    if (at < 0) {
      result += html.slice(index);
      break;
    }
    found = true;
    result += html.slice(index, at);
    index = at + label.length;
    if (html.startsWith('\u2060', index)) {
      index += 1;
      while (index < html.length && (html[index] === '\u200C' || html[index] === '\u200D')) {
        index += 1;
      }
      if (html.startsWith('\u2060', index)) index += 1;
    }
  }
  return { html: result, found };
}

export function removeRichTextUploadPlaceholder(
  editor: IDomEditor,
  placeholder: RichTextUploadPlaceholder,
): void {
  const matches = SlateEditor.nodes(editor, {
    at: [],
    match: (node) => SlateText.isText(node) && node.text.includes(placeholder.token),
  });
  const found = matches.next();
  if (found.done || !found.value) return;
  const [node, path] = found.value;
  if (!SlateText.isText(node)) return;
  const start = node.text.indexOf(placeholder.token);
  if (start < 0) return;
  SlateTransforms.delete(editor, {
    at: {
      anchor: { path, offset: start },
      focus: { path, offset: start + placeholder.token.length },
    },
  });
}
