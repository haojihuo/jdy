<script setup lang="ts">
import { ref } from 'vue';
import { ElButton, ElMessage, ElUpload } from 'element-plus';
import type { UploadRawFile } from 'element-plus';
import { fetchOssFileAccessUrl, uploadOssFile } from '@/service/api/oss';
import type { Evidence } from '@/service/api/market-govern';
import { MAX_EVIDENCE, evidenceProblem } from './govern-dict';
import { governError } from './govern-error';

defineOptions({ name: 'EvidenceUpload' });
const list = defineModel<Evidence[]>({ required: true });
const busy = defineModel<boolean>('busy', { default: false });
const progress = ref(0);

async function upload(file: UploadRawFile) {
  const bad = evidenceProblem(file, list.value.length);
  if (bad) {
    ElMessage.warning(bad);
    return;
  }
  busy.value = true;
  progress.value = 0;
  try {
    const rec = await uploadOssFile(file, 'market_govern', { onProgress: (p) => (progress.value = p) });
    const url = await fetchOssFileAccessUrl(rec.id);
    list.value = [...list.value, { file_id: rec.id, url, name: file.name, size: file.size }];
  } catch (e) {
    governError(e, `「${file.name}」没传上，请重试`);
  } finally {
    busy.value = false;
  }
}

/** 一次选多个就排队传 */
let queue: Promise<void> = Promise.resolve();
function before(file: UploadRawFile) {
  queue = queue.then(() => upload(file));
  return false;
}

const remove = (i: number) => {
  list.value = list.value.filter((_, x) => x !== i);
};
</script>

<template>
  <div class="evu">
    <ul v-if="list.length" class="evu__list">
      <li v-for="(f, i) in list" :key="f.file_id">
        <span>{{ f.name }}</span>
        <ElButton link type="danger" size="small" :aria-label="`删除 ${f.name}`" @click="remove(i)">删除</ElButton>
      </li>
    </ul>
    <ElUpload action="#" multiple :show-file-list="false" :before-upload="before" :disabled="busy">
      <ElButton size="small" :loading="busy" :disabled="list.length >= MAX_EVIDENCE">{{ busy ? `上传中 ${progress}%` : '添加文件' }}</ElButton>
    </ElUpload>
    <p class="evu__tip">选填，最多 {{ MAX_EVIDENCE }} 个：图片、PDF、Word、Excel、压缩包、视频</p>
  </div>
</template>

<style scoped>
.evu {
  width: 100%;
}

.evu__list {
  margin: 0 0 6px;
  padding: 0;
  list-style: none;
}

.evu__list li {
  display: flex;
  gap: 8px;
  align-items: center;
  line-height: 1.6;
}

.evu__list span {
  overflow-wrap: anywhere;
}

.evu__tip {
  margin: 4px 0 0;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}
</style>
