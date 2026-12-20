<script setup lang="ts">
import { computed, ref } from 'vue';
import axios from 'axios';
import { ElButton, ElMessage, ElUpload } from 'element-plus';
import type { UploadRequestOptions } from 'element-plus';
import { errorText } from '@/service/api/partner-score';
import { uploadOssFile } from '@/service/api/oss';
import type { UploadedFile } from './complaint-text';

/** 投诉附件：传到本企业的私有文件里，单子上只存文件编号；提交后由后台只开放给平台和被投诉的服务商 */
defineOptions({ name: 'ComplaintEvidenceUpload' });
const props = withDefaults(defineProps<{ modelValue: UploadedFile[]; max?: number }>(), { max: 10 });
const emit = defineEmits<{ 'update:modelValue': [UploadedFile[]]; busy: [boolean] }>();

/** 文件代理最多能打开 20 MB，再大平台和服务商都看不了 */
const MAX_MB = 20;
const ACCEPT = '.jpg,.jpeg,.png,.gif,.webp,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.zip,.mp4';

const uploading = ref(0);
const full = computed(() => props.modelValue.length + uploading.value >= props.max);
// 同时传几个文件时 props 可能还没更新，用本地数组累加
let latest = props.modelValue;

async function upload(opts: UploadRequestOptions) {
  const { file } = opts;
  if (full.value) {
    ElMessage.warning(`最多 ${props.max} 个附件`);
    return;
  }
  if (!ACCEPT.split(',').some((ext) => file.name.toLowerCase().endsWith(ext))) {
    ElMessage.warning(`「${file.name}」这种文件不能上传，请换成图片、PDF、Office 文档或压缩包`);
    return;
  }
  if (file.size > MAX_MB * 1024 * 1024) {
    ElMessage.warning(`「${file.name}」超过 ${MAX_MB} MB，请压缩后再传`);
    return;
  }
  if (!uploading.value) latest = props.modelValue;
  uploading.value += 1;
  emit('busy', true);
  try {
    const rec = await uploadOssFile(file, 'partner-complaint', { visibility: 'private' });
    latest = [...latest, { id: String(rec.id), name: file.name }];
    emit('update:modelValue', latest);
  } catch (e) {
    const msg = axios.isAxiosError(e) ? (e.response?.data as { message?: string } | undefined)?.message : '';
    ElMessage.error(`「${file.name}」没有传上去：${msg && /[一-龥]/.test(msg) ? msg : errorText(e, '请稍后再试')}`);
  } finally {
    uploading.value -= 1;
    if (!uploading.value) emit('busy', false);
  }
}

function remove(id: string) {
  latest = latest.filter((f) => f.id !== id);
  emit('update:modelValue', latest);
}
</script>

<template>
  <div class="evidence-upload">
    <ElUpload :show-file-list="false" :http-request="upload" :accept="ACCEPT" multiple :disabled="full">
      <ElButton :loading="uploading > 0" :disabled="full">{{ uploading ? '正在上传…' : '上传附件' }}</ElButton>
    </ElUpload>
    <div class="hint">聊天截图、合同、交付的文件都可以。最多 {{ max }} 个，每个不超过 {{ MAX_MB }} MB。</div>
    <ul v-if="modelValue.length" class="files">
      <li v-for="f in modelValue" :key="f.id">
        <span class="name" :title="f.name">{{ f.name }}</span>
        <ElButton link type="danger" size="small" :aria-label="`移除 ${f.name}`" @click="remove(f.id)">移除</ElButton>
      </li>
    </ul>
  </div>
</template>

<style scoped>
.evidence-upload {
  width: 100%;
}
.hint {
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.6;
}
.files {
  margin: 4px 0 0;
  padding: 0;
  list-style: none;
}
.files li {
  display: flex;
  align-items: center;
  gap: 8px;
  line-height: 26px;
}
.name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
