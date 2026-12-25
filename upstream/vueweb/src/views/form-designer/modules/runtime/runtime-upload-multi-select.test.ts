import { createSSRApp, customRef, defineComponent, h, ref } from 'vue';
import type { UploadFile, UploadFiles, UploadRawFile } from 'element-plus';
import { describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import { useRuntimeFileUpload } from './composables/use-runtime-file-upload';
import type { RuntimeFileItem } from './types';
import { runtimeFilesToUploadFiles } from './utils/upload-file';

// ?????? OSS ??????????????? window?SSR ??????
vi.mock('@/service/api/oss', () => ({
  uploadOssFile: async () => ({ id: 1 }),
  fetchOssFileAccessUrl: async () => 'https://example.com/uploaded',
}));

// ????????????????? document ??SSR ??????
vi.mock('element-plus', () => ({
  ElMessage: { warning: vi.fn(), error: vi.fn() },
}));

interface DeferredModel {
  model: ReturnType<typeof customRef<RuntimeFileItem[] | undefined>>;
  /** ?????????emit ?????? */
  committed: () => RuntimeFileItem[] | undefined;
  /** ?????????????? prop ???? */
  flushToChild: () => void;
}

/**
 * ?? defineModel ????? v-model ???????? emit?
 * ?????????????? prop ???????
 * ???? tick ?????????
 */
function createDeferredModel(): DeferredModel {
  let committed: RuntimeFileItem[] | undefined;
  let localValue: RuntimeFileItem[] | undefined;

  const model = customRef<RuntimeFileItem[] | undefined>((track, trigger) => ({
    get() {
      track();
      return localValue;
    },
    set(value) {
      committed = value;
      trigger();
    },
  }));

  return {
    model,
    committed: () => committed,
    flushToChild: () => {
      localValue = committed;
    },
  };
}

interface UploadHarness {
  committed: () => RuntimeFileItem[] | undefined;
  flushToChild: () => void;
  onUploadChange: (uploadFiles: UploadFiles) => void;
}

async function setupUpload(options?: {
  maxCount?: number;
  maxSizeMB?: number;
  previewUrl?: boolean;
}): Promise<UploadHarness> {
  const deferred = createDeferredModel();
  const locked = ref(false);
  let onUploadChange!: (uploadFiles: UploadFiles) => void;

  await renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          const ctx = useRuntimeFileUpload({
            model: deferred.model,
            locked,
            previewUrl: options?.previewUrl ?? false,
            bizTag: options?.previewUrl ? 'image' : 'attachment',
            maxSizeMB: ref(options?.maxSizeMB ?? 20),
            maxCount: ref(options?.maxCount ?? 9),
          });
          onUploadChange = ctx.onUploadChange;
          return () => h('div');
        },
      }),
    ),
  );

  return { committed: deferred.committed, flushToChild: deferred.flushToChild, onUploadChange };
}

let elUidSeed = 1000;

function makeRawFile(name: string, sizeBytes = 8): UploadRawFile {
  elUidSeed += 1;
  const file = new File([new Uint8Array(sizeBytes)], name);
  return Object.assign(file, { uid: elUidSeed }) as UploadRawFile;
}

/**
 * ?? el-upload ???????????? file-list ???????
 * ??? handleStart ???????????????? change?
 * ?? change ?????????????
 *
 * ?????????????????????????????
 * ?????? change ???? tick????????
 */
function simulateSelect(harness: UploadHarness, rawFiles: UploadRawFile[]): void {
  harness.flushToChild();

  const internal: UploadFile[] = runtimeFilesToUploadFiles(harness.committed());

  for (const raw of rawFiles) {
    internal.push({
      name: raw.name,
      size: raw.size,
      uid: raw.uid,
      status: 'ready',
      percentage: 0,
      raw,
    } as UploadFile);
  }

  for (let i = 0; i < rawFiles.length; i += 1) harness.onUploadChange(internal);
}

describe('?????????', () => {
  it('???????????', async () => {
    const harness = await setupUpload();

    simulateSelect(harness, [makeRawFile('a.zip')]);

    expect(harness.committed()?.map((item) => item.name)).toEqual(['a.zip']);
  });

  it('????????????????????', async () => {
    const harness = await setupUpload();

    simulateSelect(harness, [makeRawFile('a.zip'), makeRawFile('b.zip'), makeRawFile('c.zip')]);

    expect(harness.committed()?.map((item) => item.name)).toEqual(['a.zip', 'b.zip', 'c.zip']);
  });

  it('?????????????????', async () => {
    const harness = await setupUpload();

    simulateSelect(harness, [makeRawFile('a.zip'), makeRawFile('b.zip')]);
    simulateSelect(harness, [makeRawFile('c.zip'), makeRawFile('d.zip')]);

    expect(harness.committed()?.map((item) => item.name)).toEqual([
      'a.zip',
      'b.zip',
      'c.zip',
      'd.zip',
    ]);
  });

  it('???????????????????????????', async () => {
    const harness = await setupUpload({ maxCount: 3 });

    simulateSelect(harness, [makeRawFile('a.zip')]);
    simulateSelect(harness, [makeRawFile('b.zip'), makeRawFile('c.zip'), makeRawFile('d.zip')]);

    expect(harness.committed()?.map((item) => item.name)).toEqual(['a.zip', 'b.zip', 'c.zip']);
  });

  it('??????????????????', async () => {
    const harness = await setupUpload({ maxSizeMB: 1 });

    simulateSelect(harness, [
      makeRawFile('ok.zip'),
      makeRawFile('big.zip', 2 * 1024 * 1024),
      makeRawFile('ok2.zip'),
    ]);

    expect(harness.committed()?.map((item) => item.name)).toEqual(['ok.zip', 'ok2.zip']);
  });

  it('图片多选按剩余额度收下，超出的不入列', async () => {
    const harness = await setupUpload({ maxCount: 3, previewUrl: true });

    simulateSelect(harness, [makeRawFile('a.png')]);
    simulateSelect(harness, [makeRawFile('b.png'), makeRawFile('c.png'), makeRawFile('d.png')]);

    const items = harness.committed() ?? [];
    expect(items.map((item) => item.name)).toEqual(['a.png', 'b.png', 'c.png']);
    expect(
      items.every((item) => typeof item.url === 'string' && item.url.startsWith('blob:')),
    ).toBe(true);
  });
});
