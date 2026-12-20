<script setup lang="ts">
import { ref, watch } from 'vue';
import { signatureUrlOf } from '../utils/signature-url';

defineOptions({ name: 'ApprovalSignatureImage' });

const props = defineProps<{ fileId: number }>();

const url = ref('');
const failed = ref(false);

watch(
  () => props.fileId,
  async (fileId) => {
    url.value = '';
    failed.value = false;
    try {
      const resolved = await signatureUrlOf(fileId);
      if (fileId === props.fileId) url.value = resolved;
    } catch {
      if (fileId === props.fileId) failed.value = true;
    }
  },
  { immediate: true },
);
</script>

<template>
  <ElImage
    v-if="url"
    class="signature-image"
    :src="url"
    :preview-src-list="[url]"
    fit="contain"
    preview-teleported
    hide-on-click-modal
  />
  <span v-else-if="failed" class="signature-image__failed">签名加载失败</span>
</template>

<style scoped lang="scss">
.signature-image {
  display: block;
  width: 120px;
  height: 48px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 4px;
  background: #fff;
  cursor: zoom-in;

  &__failed {
    font-size: 12px;
    color: var(--el-text-color-placeholder);
  }
}
</style>
