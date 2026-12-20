<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { ElButton, ElDialog, ElIcon, ElInput, ElMessage, ElTag } from 'element-plus';
import { CopyDocument, Download, Link, Lock, Unlock } from '@element-plus/icons-vue';
import type { SurveyBrief } from '@/service/api/survey';
import { fetchSurveyQrcode, surveyErrorMessage } from '@/service/api/survey';

/** 分享：短链 + 二维码（服务端生成 PNG），复制 / 下载 */
const props = defineProps<{ modelValue: boolean; survey: SurveyBrief | null }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: boolean): void }>();

const qr = ref<string | null>(null);
const loading = ref(false);

function revoke() {
  if (qr.value) URL.revokeObjectURL(qr.value);
  qr.value = null;
}

watch(
  () => [props.modelValue, props.survey?.id] as const,
  async ([open, id]) => {
    revoke();
    if (!open || !id) return;
    loading.value = true;
    try {
      qr.value = await fetchSurveyQrcode(id, 480);
    } catch (e) {
      ElMessage.error(surveyErrorMessage(e, '二维码生成失败'));
    } finally {
      loading.value = false;
    }
  },
  { immediate: true },
);

onBeforeUnmount(revoke);

async function copyLink() {
  if (!props.survey) return;
  try {
    await navigator.clipboard.writeText(props.survey.share_url);
    ElMessage.success('链接已复制');
  } catch {
    ElMessage.warning('复制失败，请手动选择复制');
  }
}

function downloadQr() {
  if (!qr.value || !props.survey) return;
  const a = document.createElement('a');
  a.href = qr.value;
  a.download = `${props.survey.title}-二维码.png`;
  document.body.appendChild(a);
  a.click();
  a.remove();
}

function openLink() {
  if (props.survey) window.open(props.survey.share_url, '_blank');
}
</script>

<template>
  <ElDialog
    :model-value="modelValue"
    title="分享问卷"
    width="520px"
    append-to-body
    destroy-on-close
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div v-if="survey" class="share">
      <div class="share__head">
        <div class="share__title">{{ survey.title }}</div>
        <ElTag v-if="survey.access === 'login'" size="small" type="warning" effect="plain">
          <ElIcon class="mr-2px"><Lock /></ElIcon>
          需登录填写
        </ElTag>
        <ElTag v-else size="small" type="success" effect="plain">
          <ElIcon class="mr-2px"><Unlock /></ElIcon>
          公开填写
        </ElTag>
      </div>
      <p v-if="survey.status !== 'published'" class="share__warn">
        当前状态为「{{ { draft: '草稿', paused: '已暂停', ended: '已结束' }[survey.status] }}」，扫码后暂时不能填写；发布后链接不变。
      </p>

      <div class="share__qr">
        <img v-if="qr" :src="qr" alt="二维码" />
        <div v-else class="share__qr-ph">{{ loading ? '生成中…' : '二维码不可用' }}</div>
      </div>

      <ElInput :model-value="survey.share_url" readonly class="share__link">
        <template #prefix><ElIcon><Link /></ElIcon></template>
      </ElInput>

      <div class="share__actions">
        <ElButton type="primary" :icon="CopyDocument" @click="copyLink">复制链接</ElButton>
        <ElButton :icon="Download" :disabled="!qr" @click="downloadQr">下载二维码</ElButton>
        <ElButton text @click="openLink">在新窗口打开</ElButton>
      </div>
    </div>
  </ElDialog>
</template>

<style scoped lang="scss">
.share {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 14px;
}
.share__head {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
}
.share__title {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  font-size: 16px;
  font-weight: 600;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.share__warn {
  width: 100%;
  margin: -6px 0 0;
  padding: 8px 10px;
  border-radius: 8px;
  background: var(--el-color-warning-light-9);
  color: var(--el-color-warning-dark-2);
  font-size: 12.5px;
}
.share__qr {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 220px;
  height: 220px;
  padding: 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 12px;
  background: #fff;

  img {
    width: 100%;
    height: 100%;
    image-rendering: pixelated;
  }
}
.share__qr-ph {
  font-size: 13px;
  color: var(--el-text-color-placeholder);
}
.share__link {
  width: 100%;
}
.share__actions {
  display: flex;
  gap: 8px;
}
</style>
