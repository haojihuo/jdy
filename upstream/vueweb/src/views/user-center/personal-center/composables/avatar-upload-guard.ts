import { ElMessage } from 'element-plus';

const ALLOWED_TYPES = ['image/jpeg', 'image/png'];

export const EMPTY_AVATAR_FILE_MESSAGE = '文件内容为空，请重新选择';
export const AVATAR_FILE_TYPE_MESSAGE = '只能上传 jpg/png 文件';
export const AVATAR_IMAGE_LOAD_ERROR_MESSAGE = '图片加载失败，请重新选择';
export const AVATAR_CROP_NOT_READY_MESSAGE = '图片尚未加载完成，请稍后再试';
export const AVATAR_CROP_FAILED_MESSAGE = '图片裁剪失败，请重试';
export const AVATAR_CROP_TOO_LARGE_MESSAGE = '裁剪后图片不能超过 500kb，请缩小裁剪区域后重试';

interface AvatarFileInput {
  files: ArrayLike<File> | null;
  value: string;
}

/** 读取所选文件后清空 input，保证再次选择同一个文件仍会触发校验。 */
export function readAvatarInputFile(input: AvatarFileInput): File | null {
  const file = input.files?.[0] ?? null;
  input.value = '';
  return file;
}

/** 空文件优先于类型校验拦截，避免进入裁剪和上传。 */
export function validateAvatarSourceFile(file: File): boolean {
  if (file.size === 0) {
    ElMessage.warning(EMPTY_AVATAR_FILE_MESSAGE);
    return false;
  }

  if (!ALLOWED_TYPES.includes(file.type)) {
    ElMessage.warning(AVATAR_FILE_TYPE_MESSAGE);
    return false;
  }

  return true;
}

export function createAvatarImageErrorHandler(options: {
  isOpen: () => boolean;
  warn: (message: string) => void;
  destroyCropper: () => void;
  close: () => void;
}) {
  let handled = false;

  return {
    reset() {
      handled = false;
    },
    handle() {
      if (!options.isOpen() || handled) return;
      handled = true;
      options.warn(AVATAR_IMAGE_LOAD_ERROR_MESSAGE);
      options.destroyCropper();
      options.close();
    },
  };
}

export async function confirmAvatarCrop(options: {
  busy: boolean;
  ready: boolean;
  crop: () => Promise<Blob | null>;
  onStart: () => void;
  onFinish: () => void;
  onUpload: (blob: Blob) => void;
  warn: (message: string) => void;
  fail: (message: string) => void;
}): Promise<void> {
  if (options.busy) return;

  if (!options.ready) {
    options.warn(AVATAR_CROP_NOT_READY_MESSAGE);
    return;
  }

  options.onStart();
  try {
    const blob = await options.crop();
    if (!blob) {
      options.warn(AVATAR_CROP_TOO_LARGE_MESSAGE);
      return;
    }
    options.onUpload(blob);
  } catch {
    options.fail(AVATAR_CROP_FAILED_MESSAGE);
  } finally {
    options.onFinish();
  }
}
