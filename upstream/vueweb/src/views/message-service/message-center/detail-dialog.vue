<script setup lang="ts">
import { computed, ref } from 'vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import { resolveImageUrl } from '../api/message-task';
import { resolvePushLevel } from '../shared/push-level';
import type { MessageItem } from '../types/message';

defineOptions({ name: 'MessageCenterDetailDialog' });

export type { MessageItem };

const props = defineProps<{
  message: MessageItem | null;
}>();

const visible = defineModel<boolean>({ required: true });
const dialogFullscreen = ref(false);

const emit = defineEmits<{
  confirm: [message: MessageItem];
  process: [message: MessageItem];
}>();

const levelMeta = computed(() => {
  const level = resolvePushLevel(props.message?.level);
  const map: Record<string, { label: string; className: string }> = {
    normal: { label: '普通', className: 'message-center-tag--level-normal' },
    important: { label: '重要', className: 'message-center-tag--level-important' },
    urgent: { label: '紧急', className: 'message-center-tag--level-urgent' },
  };

  return map[level] ?? map.normal;
});

const processRequirementText = computed(() => {
  if (!props.message) {
    return '-';
  }

  const requirements: string[] = [];

  if (props.message.actionUrl) {
    requirements.push('需跳转处理');
  }

  if (props.message.needConfirm) {
    requirements.push('需确认');
  }

  if (!requirements.length) {
    return '阅读即可';
  }

  return requirements.join('，');
});

const hasActionUrl = computed(() => Boolean(props.message?.actionUrl?.trim()));
const needsAction = computed(() => processRequirementText.value !== '阅读即可');
/** 配置要求确认且尚未确认 → 必须出「确认已读」 */
const showConfirmButton = computed(
  () => Boolean(props.message?.needConfirm) && !props.message?.confirmed,
);

const coverImageUrl = computed(() => {
  const raw = props.message?.imageUrl?.trim();
  if (!raw) return '';
  if (raw.startsWith('http') || raw.startsWith('data:') || raw.startsWith('blob:')) {
    return raw;
  }
  if (raw.startsWith('/src/') || raw.startsWith('/assets/')) {
    return raw;
  }
  return resolveImageUrl(raw);
});

const coverPreviewList = computed(() => (coverImageUrl.value ? [coverImageUrl.value] : []));
const coverAboveBody = computed(() => props.message?.imagePosition !== 'below');

const DETAIL_DIALOG_TOP = '4vh';

function formatTime(value?: string) {
  if (!value) {
    return '-';
  }

  const date = new Date(value);
  if (Number.isNaN(date.getTime())) {
    return value;
  }

  return date.toLocaleString();
}

function handleConfirm() {
  if (!props.message) {
    return;
  }

  emit('confirm', props.message);
  visible.value = false;
}

function handleProcess() {
  if (!props.message?.actionUrl?.trim()) {
    return;
  }

  emit('process', props.message);
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    v-model:fullscreen="dialogFullscreen"
    :title="message?.title || '消息详情'"
    :top="DETAIL_DIALOG_TOP"
    width="720px"
    footer-align="right"
    class="message-center-detail-dialog"
  >
    <div v-if="message" class="message-center-detail">
      <header class="message-center-detail__meta">
        <div class="message-center-detail__tags">
          <span
            v-if="message.level !== 'normal'"
            class="message-center-tag message-center-tag--level"
            :class="levelMeta.className"
          >
            {{ levelMeta.label }}
          </span>
          <span v-if="showConfirmButton" class="message-center-tag message-center-tag--pending">
            待确认
          </span>
        </div>
        <p class="message-center-detail__meta-line">
          <span>{{ message.source }}</span>
          <span class="message-center-detail__meta-sep">·</span>
          <span>{{ formatTime(message.sendTime) }}</span>
        </p>
      </header>

      <figure v-if="coverImageUrl && coverAboveBody" class="message-center-detail__cover">
        <ElImage
          :src="coverImageUrl"
          :alt="message.title"
          :preview-src-list="coverPreviewList"
          fit="contain"
          class="message-center-detail__cover-img"
          preview-teleported
        />
        <span class="message-center-detail__cover-hint">点击查看大图</span>
      </figure>

      <article class="message-center-detail__body">{{ message.content }}</article>

      <figure v-if="coverImageUrl && !coverAboveBody" class="message-center-detail__cover">
        <ElImage
          :src="coverImageUrl"
          :alt="message.title"
          :preview-src-list="coverPreviewList"
          fit="contain"
          class="message-center-detail__cover-img"
          preview-teleported
        />
        <span class="message-center-detail__cover-hint">点击查看大图</span>
      </figure>

      <section v-if="needsAction" class="message-center-detail__action-hint">
        <span class="message-center-detail__action-hint-label">处理要求</span>
        <span class="message-center-detail__action-hint-text">{{ processRequirementText }}</span>
      </section>

      <p v-if="message.needConfirm" class="message-center-detail__session-note">
        确认后将标记为已确认，刷新后仍保留。
      </p>
    </div>

    <template #footer>
      <ElButton v-if="hasActionUrl" type="primary" @click="handleProcess">跳转处理</ElButton>
      <ElButton
        v-if="showConfirmButton"
        :type="hasActionUrl ? 'default' : 'primary'"
        @click="handleConfirm"
      >
        确认已读
      </ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
@use './styles.scss';
</style>

<style lang="scss">
.message-center-detail-dialog.standard-dialog.el-dialog {
  display: flex;
  flex-direction: column;
  overflow: hidden;

  .el-dialog__body {
    flex: 1 1 auto;
    min-height: 0;
    overflow: hidden;
  }

  &:not(.is-fullscreen) {
    width: min(720px, calc(100vw - 48px)) !important;
    max-height: calc(100vh - 8vh);
    margin-right: auto;
    margin-left: auto;
    margin-bottom: 4vh;

    .el-dialog__body {
      display: block;
      overflow-x: hidden;
      overflow-y: auto;
    }
  }

  &.is-fullscreen {
    height: 100% !important;
    max-height: none;
    margin: 0 !important;

    .el-dialog__body {
      flex: 1;
      min-height: 0;
      max-height: none;
      overflow-y: auto;
    }

    .message-center-detail__cover-img,
    .message-center-detail__cover-img :deep(.el-image__inner) {
      max-height: 280px;
    }
  }
}

.message-center-detail-dialog .standard-dialog__title {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  font-size: 17px;
  font-weight: 600;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
