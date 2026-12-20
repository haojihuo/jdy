<script setup lang="ts">
import { reactive, ref } from 'vue';
import type { UploadRequestOptions } from 'element-plus';
import { ElAlert, ElButton, ElMessage, ElTag, ElUpload } from 'element-plus';
import { Download, Upload } from '@element-plus/icons-vue';
import { uploadOssFile } from '@/service/api/oss';
import {
  fetchPartnerFileUrl,
  newIdempotencyKey,
  registerPartnerFile,
  saveNodeDraft,
  showPartnerError,
  submitNode,
} from '@/service/api/partner-flow';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { safeOpenUrl } from '@/utils/jdy2-safe-url';
import FileList from '../file-list.vue';

/**
 * 「上传文件 / 合同」节点的固定页面（P2 §3.3 upload）：每个槽位一行「下载模板 / 上传回传 / 预览」。
 * 一期不接电子签（Q12）：下载合同模板 → 盖章扫描 → 上传 → 平台审核。
 */
defineOptions({ name: 'PartnerNodeUpload' });

const props = defineProps<{ no: string; page: Api.PartnerFlow.NodePage }>();
const emit = defineEmits<{ done: [] }>();

const slots = props.page.config?.slots ?? [];
const data = reactive<Record<string, Api.PartnerFlow.FileRef[]>>({});
/** 引擎存 {slots: {key: [{id,name,size,type}]}}（兼容旧的平铺格式） */
const saved = ((props.page.data as Record<string, any> | undefined)?.slots ?? props.page.data ?? {}) as Record<string, unknown>;
slots.forEach((s) => {
  const v = saved[s.key];
  data[s.key] = Array.isArray(v) ? (v as Api.PartnerFlow.FileRef[]) : [];
});

const uploading = ref<string | null>(null);
const downloading = ref<string | null>(null);
const saving = ref(false);
const submitting = ref(false);
let rev = props.page.rev;

async function download(slot: Api.PartnerFlow.UploadSlot) {
  if (!slot.template_file_id) return;
  downloading.value = slot.key;
  try {
    const url = await fetchPartnerFileUrl(slot.template_file_id);
    if (!url || !safeOpenUrl(url)) ElMessage.warning('模板地址不可用');
  } catch (e) {
    showPartnerError(e, '下载模板失败');
  } finally {
    downloading.value = null;
  }
}

async function upload(slot: Api.PartnerFlow.UploadSlot, opts: UploadRequestOptions) {
  const maxMb = slot.max_mb ?? 20;
  if (opts.file.size > maxMb * 1024 * 1024) {
    ElMessage.warning(`单个文件不能超过 ${maxMb} MB`);
    return;
  }
  if (slot.accept) {
    const ext = `.${(opts.file.name.split('.').pop() ?? '').toLowerCase()}`;
    const allowed = slot.accept.split(',').map((s) => s.trim().toLowerCase());
    if (!allowed.some((a) => a === ext || (a.endsWith('/*') && opts.file.type.startsWith(a.slice(0, -1))))) {
      ElMessage.warning(`只支持 ${slot.accept}`);
      return;
    }
  }
  uploading.value = slot.key;
  try {
    const rec = await uploadOssFile(opts.file, 'partner-apply', { visibility: 'private' });
    await registerPartnerFile(rec.id, props.no);
    const item = { id: rec.id, name: rec.origin_filename || opts.file.name, size: rec.size ?? opts.file.size, type: opts.file.type || undefined };
    data[slot.key] = slot.multiple ? [...data[slot.key], item] : [item];
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '上传失败'));
  } finally {
    uploading.value = null;
  }
}

function remove(key: string, idx: number) {
  data[key].splice(idx, 1);
}

async function saveDraft() {
  saving.value = true;
  try {
    const r = await saveNodeDraft(props.no, props.page.run_id, { slots: JSON.parse(JSON.stringify(data)) }, rev);
    if (r?.rev !== undefined) rev = r.rev;
    ElMessage.success('已暂存');
  } catch (e) {
    showPartnerError(e, '暂存失败');
  } finally {
    saving.value = false;
  }
}

async function submit() {
  const missing = slots.filter((s) => s.required && !data[s.key]?.length).map((s) => s.name);
  if (missing.length) {
    ElMessage.warning(`请上传：${missing.join('、')}`);
    return;
  }
  submitting.value = true;
  try {
    await submitNode(props.no, props.page.run_id, { slots: JSON.parse(JSON.stringify(data)) }, rev, newIdempotencyKey());
    ElMessage.success('已提交');
    emit('done');
  } catch (e) {
    showPartnerError(e, '提交失败');
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <div class="pnu">
    <p v-if="page.description" class="pnu-desc">{{ page.description }}</p>
    <ElAlert v-if="page.config?.stamp_hint" type="warning" :closable="false" show-icon :title="page.config.stamp_hint" class="mb-12px" />

    <div v-for="s in slots" :key="s.key" class="pnu-slot">
      <div class="pnu-slot__head">
        <span class="pnu-slot__name">{{ s.name }}</span>
        <ElTag v-if="s.required" size="small" type="danger" effect="plain">必传</ElTag>
        <span class="pnu-muted">{{ s.accept || '任意格式' }}，≤ {{ s.max_mb ?? 20 }} MB{{ s.multiple ? '，可多个' : '' }}</span>
      </div>
      <div v-if="s.hint" class="pnu-muted">{{ s.hint }}</div>
      <div class="pnu-slot__ops">
        <ElButton v-if="s.template_file_id" :icon="Download" :loading="downloading === s.key" @click="download(s)">
          下载模板{{ s.template_name ? `「${s.template_name}」` : '' }}
        </ElButton>
        <ElUpload v-if="page.editable" :show-file-list="false" :accept="s.accept" :http-request="(o: UploadRequestOptions) => upload(s, o)">
          <ElButton type="primary" plain :icon="Upload" :loading="uploading === s.key">{{ data[s.key].length && !s.multiple ? '重新上传' : '上传' }}</ElButton>
        </ElUpload>
      </div>
      <FileList :files="data[s.key]" :removable="page.editable" @remove="(i: number) => remove(s.key, i)" />
    </div>

    <div v-if="page.editable" class="pnu-actions">
      <ElButton :loading="saving" @click="saveDraft">暂存</ElButton>
      <ElButton type="primary" :loading="submitting" @click="submit">提交</ElButton>
    </div>
  </div>
</template>

<style scoped>
.pnu-desc {
  margin: 0 0 12px;
  font-size: 13px;
  line-height: 1.6;
  white-space: pre-wrap;
  color: var(--el-text-color-regular);
}

.pnu-slot {
  padding: 12px 14px;
  margin-bottom: 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
}

.pnu-slot__head {
  display: flex;
  align-items: center;
  gap: 8px;
}

.pnu-slot__name {
  font-weight: 600;
}

.pnu-slot__ops {
  display: flex;
  gap: 8px;
  margin: 8px 0 4px;
}

.pnu-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pnu-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  padding-top: 12px;
}
</style>
