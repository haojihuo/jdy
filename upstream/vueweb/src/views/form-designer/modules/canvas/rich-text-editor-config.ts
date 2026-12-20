import type { IDomEditor } from '@wangeditor/editor';
import { cacheVideoDimensions, readVideoDimensions } from './video-metadata';
import {
  type RichTextUploadPlaceholder,
  captureRichTextUploadEpoch,
  insertRichTextUploadPlaceholder,
  isRichTextUploadEpochCurrent,
  removeRichTextUploadPlaceholder,
} from './rich-text-upload-placeholder';

export type RichTextMediaInsertFn = (url: string, alt?: string, href?: string) => void;

export type RichTextVideoInsertFn = (url: string, poster?: string) => void;

export interface RichTextUploadHooks {
  /** 通过大小校验、开始上传时调用，用于在正文放入「上传中」提示 */
  onStart?: () => void;
}

export type RichTextImageUploadHandler = (
  file: File,
  insertFn: RichTextMediaInsertFn,
  hooks?: RichTextUploadHooks,
) => void | Promise<void>;

export type RichTextVideoUploadHandler = (
  file: File,
  insertFn: RichTextVideoInsertFn,
  hooks?: RichTextUploadHooks,
) => void | Promise<void>;

type WangEditorImageInsertFn = (url: string, alt: string, href: string) => void;

type WangEditorVideoInsertFn = (url: string, poster: string) => void;

export interface BuildRichTextEditorConfigInput {
  placeholder?: string;
  readonly?: boolean;
  imageUploadHandler?: RichTextImageUploadHandler;
  videoUploadHandler?: RichTextVideoUploadHandler;
  getEditor?: () => IDomEditor | null;
}

export interface RichTextEditorConfig {
  placeholder: string;
  readOnly: boolean;
  MENU_CONF?: {
    uploadImage?: {
      customUpload: (file: File, insertFn: WangEditorImageInsertFn) => void | Promise<void>;
    };
    uploadVideo?: {
      customUpload: (file: File, insertFn: WangEditorVideoInsertFn) => void | Promise<void>;
    };
  };
}

export function buildRichTextEditorConfig(
  input: BuildRichTextEditorConfigInput,
): RichTextEditorConfig {
  const readOnly = Boolean(input.readonly);
  const config: RichTextEditorConfig = {
    placeholder: input.placeholder || '',
    readOnly,
  };

  if (readOnly) return config;

  const menuConf: NonNullable<RichTextEditorConfig['MENU_CONF']> = {};

  if (input.imageUploadHandler) {
    const handler = input.imageUploadHandler;
    menuConf.uploadImage = {
      async customUpload(file, insertFn) {
        await runUploadWithPlaceholder(input.getEditor, 'image', async (hooks, finish) =>
          handler(
            file,
            (url, alt, href) => {
              finish(() => insertFn(url, alt ?? file.name, href ?? url));
            },
            hooks,
          ),
        );
      },
    };
  }

  if (input.videoUploadHandler) {
    const handler = input.videoUploadHandler;
    menuConf.uploadVideo = {
      async customUpload(file, insertFn) {
        await runUploadWithPlaceholder(input.getEditor, 'video', async (hooks, finish) => {
          hooks.onStart?.();
          const dimensions = await readVideoDimensions(file);
          await handler(
            file,
            (url, poster) => {
              finish(() => {
                const editor = input.getEditor?.();
                if (dimensions && editor) {
                  cacheVideoDimensions(url, dimensions);
                  const videoNode = {
                    type: 'video',
                    src: url,
                    poster: poster ?? '',
                    width: String(dimensions.width),
                    height: String(dimensions.height),
                    children: [{ text: '' }],
                  };
                  editor.insertNode(videoNode);
                } else {
                  insertFn(url, poster ?? '');
                }
              });
            },
            hooks,
          );
        });
      },
    };
  }

  if (Object.keys(menuConf).length > 0) {
    config.MENU_CONF = menuConf;
  }

  return config;
}

async function runUploadWithPlaceholder(
  getEditor: (() => IDomEditor | null) | undefined,
  kind: 'image' | 'video',
  upload: (hooks: RichTextUploadHooks, finish: (insertMedia: () => void) => void) => Promise<void>,
): Promise<void> {
  const epoch = captureRichTextUploadEpoch();
  let placeholder: RichTextUploadPlaceholder | null = null;
  let mediaInserted = false;
  const clearPlaceholder = () => {
    const current = placeholder;
    placeholder = null;
    const editor = getEditor?.() ?? null;
    if (!current || !editor) return;
    removeRichTextUploadPlaceholder(editor, current);
  };
  try {
    await upload(
      {
        onStart() {
          const editor = getEditor?.() ?? null;
          if (!editor || placeholder) return;
          placeholder = insertRichTextUploadPlaceholder(editor, kind);
        },
      },
      (insertMedia) => {
        if (!isRichTextUploadEpochCurrent(epoch)) return;
        mediaInserted = true;
        clearPlaceholder();
        insertMedia();
      },
    );
  } finally {
    if (!mediaInserted) clearPlaceholder();
  }
}
