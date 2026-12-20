<script setup lang="ts">
import { ref } from 'vue';
import { ElButton, ElMessage } from 'element-plus';
import { Document } from '@element-plus/icons-vue';
import { fetchPartnerFileUrl, fileIdOf, showPartnerError } from '@/service/api/partner-flow';
import { safeOpenUrl } from '@/utils/jdy2-safe-url';

/**
 * 申请附件列表：点击时才去换临时链接（附件在非公开盘，P2 §3.4；A 包文件代理校验归属），不在列表里预先暴露地址。
 */
defineOptions({ name: 'PartnerFileList' });

defineProps<{ files: Api.PartnerFlow.FileRef[]; removable?: boolean }>();
const emit = defineEmits<{ remove: [index: number] }>();

const opening = ref<string | number | null>(null);

async function open(f: Api.PartnerFlow.FileRef) {
  opening.value = fileIdOf(f);
  try {
    const url = (await fetchPartnerFileUrl(fileIdOf(f)).catch(() => '')) || f.url || '';
    if (!url || !safeOpenUrl(url)) ElMessage.warning('文件地址不可用');
  } catch (e) {
    showPartnerError(e, '打开文件失败');
  } finally {
    opening.value = null;
  }
}

function sizeText(n?: number) {
  if (!n) return '';
  return n > 1024 * 1024 ? `${(n / 1024 / 1024).toFixed(1)} MB` : `${Math.ceil(n / 1024)} KB`;
}
</script>

<template>
  <ul class="pfl">
    <li v-for="(f, i) in files" :key="`${fileIdOf(f)}-${i}`" class="pfl-item">
      <ElButton link type="primary" :icon="Document" :loading="opening === fileIdOf(f)" @click="open(f)">
        {{ f.name || `文件 #${fileIdOf(f)}` }}
      </ElButton>
      <span class="pfl-size">{{ sizeText(f.size) }}</span>
      <ElButton v-if="removable" link type="danger" size="small" @click="emit('remove', i)">删除</ElButton>
    </li>
    <li v-if="!files.length" class="pfl-empty">未上传</li>
  </ul>
</template>

<style scoped>
.pfl {
  margin: 0;
  padding: 0;
  list-style: none;
}

.pfl-item {
  display: flex;
  align-items: center;
  gap: 8px;
}

.pfl-size,
.pfl-empty {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
