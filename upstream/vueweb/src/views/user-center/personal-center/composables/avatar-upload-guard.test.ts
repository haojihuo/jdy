import assert from 'node:assert/strict';
import { test } from 'node:test';
import { installTestDom } from '../../../../hooks/common/test-dom';

installTestDom();

type Guard = typeof import('./avatar-upload-guard');

async function loadGuard(): Promise<Guard> {
  return import('./avatar-upload-guard');
}

function file(bytes: number[], name: string, type: string): File {
  return new File([new Uint8Array(bytes)], name, { type });
}

test('0 字节图片在类型校验前被拦住，且再次选择仍会校验', async () => {
  const guard = await loadGuard();
  const warnings: string[] = [];
  const { ElMessage } = await import('element-plus');
  const original = ElMessage.warning;
  ElMessage.warning = ((message: string) => {
    warnings.push(message);
    return original(message);
  }) as typeof ElMessage.warning;

  try {
    const emptyJpeg = file([], 'empty.jpg', 'image/jpeg');
    const emptyPng = file([], 'empty.png', 'image/png');
    const emptyUnknown = file([], 'empty.gif', 'image/gif');

    assert.equal(guard.validateAvatarSourceFile(emptyJpeg), false);
    assert.equal(guard.validateAvatarSourceFile(emptyPng), false);
    assert.equal(guard.validateAvatarSourceFile(emptyUnknown), false);
    assert.deepEqual(warnings, [
      guard.EMPTY_AVATAR_FILE_MESSAGE,
      guard.EMPTY_AVATAR_FILE_MESSAGE,
      guard.EMPTY_AVATAR_FILE_MESSAGE,
    ]);

    warnings.length = 0;
    const input = {
      files: [emptyJpeg] as unknown as FileList,
      value: 'C:\\empty.jpg',
    };
    assert.equal(guard.readAvatarInputFile(input), emptyJpeg);
    assert.equal(input.value, '');
    assert.equal(guard.validateAvatarSourceFile(emptyJpeg), false);

    input.files = [emptyJpeg] as unknown as FileList;
    input.value = 'C:\\empty.jpg';
    assert.equal(guard.readAvatarInputFile(input), emptyJpeg);
    assert.equal(input.value, '');
    assert.equal(guard.validateAvatarSourceFile(emptyJpeg), false);
    assert.deepEqual(warnings, [guard.EMPTY_AVATAR_FILE_MESSAGE, guard.EMPTY_AVATAR_FILE_MESSAGE]);
  } finally {
    ElMessage.warning = original;
  }
});

test('非空的非 jpg/png 仍提示类型错误，合法图片可以通过', async () => {
  const guard = await loadGuard();
  const warnings: string[] = [];
  const { ElMessage } = await import('element-plus');
  const original = ElMessage.warning;
  ElMessage.warning = ((message: string) => {
    warnings.push(message);
    return original(message);
  }) as typeof ElMessage.warning;

  try {
    assert.equal(guard.validateAvatarSourceFile(file([1], 'a.gif', 'image/gif')), false);
    assert.equal(guard.validateAvatarSourceFile(file([1, 2], 'a.jpg', 'image/jpeg')), true);
    assert.equal(guard.validateAvatarSourceFile(file([1, 2, 3], 'a.png', 'image/png')), true);
    assert.deepEqual(warnings, [guard.AVATAR_FILE_TYPE_MESSAGE]);
  } finally {
    ElMessage.warning = original;
  }
});

test('图片加载失败只提示一次，并销毁裁剪器、走关闭流程', async () => {
  const { createAvatarImageErrorHandler, AVATAR_IMAGE_LOAD_ERROR_MESSAGE } = await loadGuard();
  const warnings: string[] = [];
  const calls = { destroy: 0, close: 0 };
  let open = true;
  const handler = createAvatarImageErrorHandler({
    isOpen: () => open,
    warn: (message) => {
      warnings.push(message);
    },
    destroyCropper: () => {
      calls.destroy += 1;
    },
    close: () => {
      calls.close += 1;
      open = false;
    },
  });

  handler.handle();
  handler.handle();
  assert.deepEqual(warnings, [AVATAR_IMAGE_LOAD_ERROR_MESSAGE]);
  assert.deepEqual(calls, { destroy: 1, close: 1 });

  handler.handle();
  assert.equal(warnings.length, 1);

  open = true;
  handler.reset();
  handler.handle();
  assert.equal(warnings.length, 2);
  assert.equal(calls.close, 2);
});

test('裁剪器未就绪会提示，处理中重复点击被忽略，转换异常会恢复状态', async () => {
  const {
    confirmAvatarCrop,
    AVATAR_CROP_NOT_READY_MESSAGE,
    AVATAR_CROP_FAILED_MESSAGE,
    AVATAR_CROP_TOO_LARGE_MESSAGE,
  } = await loadGuard();
  const warnings: string[] = [];
  const errors: string[] = [];
  const uploaded: Blob[] = [];
  let started = 0;
  let finished = 0;

  await confirmAvatarCrop({
    busy: true,
    ready: false,
    crop: async () => {
      throw new Error('should-not-crop');
    },
    onStart: () => {
      started += 1;
    },
    onFinish: () => {
      finished += 1;
    },
    onUpload: (blob) => {
      uploaded.push(blob);
    },
    warn: (message) => {
      warnings.push(message);
    },
    fail: (message) => {
      errors.push(message);
    },
  });
  assert.equal(started, 0);
  assert.equal(finished, 0);
  assert.equal(warnings.length, 0);

  await confirmAvatarCrop({
    busy: false,
    ready: false,
    crop: async () => null,
    onStart: () => {
      started += 1;
    },
    onFinish: () => {
      finished += 1;
    },
    onUpload: (blob) => {
      uploaded.push(blob);
    },
    warn: (message) => {
      warnings.push(message);
    },
    fail: (message) => {
      errors.push(message);
    },
  });
  assert.deepEqual(warnings, [AVATAR_CROP_NOT_READY_MESSAGE]);
  assert.equal(started, 0);

  await assert.doesNotReject(() =>
    confirmAvatarCrop({
      busy: false,
      ready: true,
      crop: async () => {
        throw new Error('canvas-failed');
      },
      onStart: () => {
        started += 1;
      },
      onFinish: () => {
        finished += 1;
      },
      onUpload: (blob) => {
        uploaded.push(blob);
      },
      warn: (message) => {
        warnings.push(message);
      },
      fail: (message) => {
        errors.push(message);
      },
    }),
  );
  assert.deepEqual(errors, [AVATAR_CROP_FAILED_MESSAGE]);
  assert.equal(started, 1);
  assert.equal(finished, 1);
  assert.equal(uploaded.length, 0);

  const blob = new Blob([new Uint8Array([1, 2, 3])], { type: 'image/jpeg' });
  await confirmAvatarCrop({
    busy: false,
    ready: true,
    crop: async () => blob,
    onStart: () => {
      started += 1;
    },
    onFinish: () => {
      finished += 1;
    },
    onUpload: (next) => {
      uploaded.push(next);
    },
    warn: (message) => {
      warnings.push(message);
    },
    fail: (message) => {
      errors.push(message);
    },
  });
  assert.equal(uploaded.length, 1);
  assert.equal(uploaded[0], blob);
  assert.equal(finished, 2);

  await confirmAvatarCrop({
    busy: false,
    ready: true,
    crop: async () => null,
    onStart: () => {
      started += 1;
    },
    onFinish: () => {
      finished += 1;
    },
    onUpload: (next) => {
      uploaded.push(next);
    },
    warn: (message) => {
      warnings.push(message);
    },
    fail: (message) => {
      errors.push(message);
    },
  });
  assert.equal(warnings.at(-1), AVATAR_CROP_TOO_LARGE_MESSAGE);
  assert.equal(finished, 3);
  assert.equal(uploaded.length, 1);
});
