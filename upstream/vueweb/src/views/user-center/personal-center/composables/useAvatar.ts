import { ref } from 'vue';
import { ElMessage } from 'element-plus';
import { uploadAvatar } from '../api/avatar';
import { readAvatarInputFile, validateAvatarSourceFile } from './avatar-upload-guard';

/** 头像选择、裁剪、上传逻辑 */
export function useAvatar(initialUrl: string) {
  const avatarUrl = ref(initialUrl);
  const cropperVisible = ref(false);
  const cropSourceUrl = ref('');
  const uploading = ref(false);
  const fileInputRef = ref<HTMLInputElement | null>(null);

  function revokeCropSource() {
    if (cropSourceUrl.value.startsWith('blob:')) {
      URL.revokeObjectURL(cropSourceUrl.value);
    }
    cropSourceUrl.value = '';
  }

  function revokeAvatarBlob(url: string) {
    if (url.startsWith('blob:') && url !== initialUrl) {
      URL.revokeObjectURL(url);
    }
  }

  function openPicker() {
    fileInputRef.value?.click();
  }

  function onFileSelected(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = readAvatarInputFile(input);

    if (!file || !validateAvatarSourceFile(file)) return;

    revokeCropSource();
    cropSourceUrl.value = URL.createObjectURL(file);
    cropperVisible.value = true;
  }

  function closeCropper() {
    cropperVisible.value = false;
    revokeCropSource();
  }

  async function confirmCropUpload(blob: Blob) {
    uploading.value = true;
    try {
      const url = await uploadAvatar(blob);
      const previous = avatarUrl.value;
      avatarUrl.value = url;
      revokeAvatarBlob(previous);
      ElMessage.success('头像已更新');
      closeCropper();
    } catch {
      ElMessage.error('头像上传失败，请稍后重试');
    } finally {
      uploading.value = false;
    }
  }

  return {
    avatarUrl,
    cropperVisible,
    cropSourceUrl,
    uploading,
    fileInputRef,
    openPicker,
    onFileSelected,
    closeCropper,
    confirmCropUpload,
  };
}
