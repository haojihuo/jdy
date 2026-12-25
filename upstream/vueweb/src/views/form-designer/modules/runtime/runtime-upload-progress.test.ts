import { createSSRApp, defineComponent, h, ref } from 'vue';
import type { Ref } from 'vue';
import type { UploadFiles, UploadRawFile } from 'element-plus';
import { describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import { useRuntimeFileUpload } from './composables/use-runtime-file-upload';
import type { RuntimeFileItem } from './types';
import { runtimeFilesToUploadFiles } from './utils/upload-file';

const ossProbe = vi.hoisted(() => ({
  onProgress: undefined as ((percent: number) => void) | undefined,
  resolveUpload: undefined as ((value: { id: number }) => void) | undefined,
}));

vi.mock('@/service/api/oss', () => ({
  uploadOssFile: (
    _file: File,
    _bizDomain: string,
    options?: { onProgress?: (p: number) => void },
  ) => {
    ossProbe.onProgress = options?.onProgress;
    return new Promise<{ id: number }>((resolve) => {
      ossProbe.resolveUpload = resolve;
    });
  },
  fetchOssFileAccessUrl: async () => 'https://example.com/uploaded.png',
}));

vi.mock('element-plus', () => ({
  ElMessage: { warning: vi.fn(), error: vi.fn() },
}));

function makeItem(uid: string, status?: RuntimeFileItem['status']): RuntimeFileItem {
  return { uid, name: `${uid}.png`, size: 8, url: 'blob:x', status } as RuntimeFileItem;
}

describe('runtimeFilesToUploadFiles percentage', () => {
  it('gives uploading files a numeric percentage instead of undefined', () => {
    const [file] = runtimeFilesToUploadFiles([makeItem('a', 'uploading')]);
    expect(file.status).toBe('uploading');
    expect(file.percentage).toBe(0);
  });

  it('uses tracked progress for uploading files and clamps it to 0-100', () => {
    const files = runtimeFilesToUploadFiles(
      [makeItem('a', 'uploading'), makeItem('b', 'uploading'), makeItem('c', 'uploading')],
      { a: 42, b: 180, c: Number.NaN },
    );
    expect(files.map((file) => file.percentage)).toEqual([42, 100, 0]);
  });

  it('marks finished files as 100', () => {
    const files = runtimeFilesToUploadFiles([makeItem('a', 'success'), makeItem('b')], { a: 10 });
    expect(files.map((file) => file.percentage)).toEqual([100, 100]);
  });
});

describe('useRuntimeFileUpload progress', () => {
  it('tracks progress while uploading, caps at 99 and clears after success', async () => {
    const model = ref<RuntimeFileItem[] | undefined>([]);
    let ctx!: ReturnType<typeof useRuntimeFileUpload>;

    await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            ctx = useRuntimeFileUpload({
              model,
              locked: ref(false),
              previewUrl: false,
              bizTag: 'image',
            });
            return () => h('div');
          },
        }),
      ),
    );

    const raw = Object.assign(new File([new Uint8Array(8)], 'a.png'), { uid: 1 }) as UploadRawFile;
    ctx.onUploadChange([
      { name: 'a.png', size: 8, uid: 1, status: 'ready', percentage: 0, raw },
    ] as UploadFiles);

    const uid = (model as Ref<RuntimeFileItem[]>).value[0].uid;
    expect(ctx.uploadProgress.value[uid]).toBe(0);

    ossProbe.onProgress?.(40);
    expect(ctx.uploadProgress.value[uid]).toBe(40);

    ossProbe.onProgress?.(100);
    expect(ctx.uploadProgress.value[uid]).toBe(99);

    ossProbe.resolveUpload?.({ id: 7 });
    await vi.waitFor(() => expect(uid in ctx.uploadProgress.value).toBe(false));
    expect(model.value?.[0].status).toBe('success');
  });
});

async function mountUpload(
  model: Ref<RuntimeFileItem[] | undefined>,
  locked = false,
): Promise<ReturnType<typeof useRuntimeFileUpload>> {
  let ctx!: ReturnType<typeof useRuntimeFileUpload>;
  await renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          ctx = useRuntimeFileUpload({
            model,
            locked: ref(locked),
            previewUrl: false,
            bizTag: 'attachment',
          });
          return () => h('div');
        },
      }),
    ),
  );
  return ctx;
}

describe('useRuntimeFileUpload remove', () => {
  it('removes a saved file from model when el-upload reports on-remove', async () => {
    const model = ref<RuntimeFileItem[] | undefined>([
      makeItem('saved_1', 'success'),
      makeItem('saved_2', 'success'),
    ]);
    const ctx = await mountUpload(model);

    const [, second] = runtimeFilesToUploadFiles(model.value);
    ctx.onUploadRemove(second);

    expect(model.value?.map((item) => item.uid)).toEqual(['saved_1']);
  });

  it('removes a newly picked file that is still uploading', async () => {
    const model = ref<RuntimeFileItem[] | undefined>([makeItem('saved_1', 'success')]);
    const ctx = await mountUpload(model);

    const raw = Object.assign(new File([new Uint8Array(8)], 'b.zip'), { uid: 2 }) as UploadRawFile;
    const picked = { name: 'b.zip', size: 8, uid: 2, status: 'ready', percentage: 0, raw };
    ctx.onUploadChange([...runtimeFilesToUploadFiles(model.value), picked] as UploadFiles);
    expect(model.value).toHaveLength(2);

    ctx.onUploadRemove(picked as UploadFiles[number]);
    expect(model.value?.map((item) => item.uid)).toEqual(['saved_1']);
  });

  it('ignores remove when the control is locked', async () => {
    const model = ref<RuntimeFileItem[] | undefined>([makeItem('saved_1', 'success')]);
    const ctx = await mountUpload(model, true);

    ctx.onUploadRemove(runtimeFilesToUploadFiles(model.value)[0]);
    expect(model.value).toHaveLength(1);
  });
});
