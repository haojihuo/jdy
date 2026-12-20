<script setup lang="ts">
import { computed } from 'vue';
import { ElIcon } from 'element-plus';
import { Close, Document, Loading, Memo, Picture, RefreshRight } from '@element-plus/icons-vue';
import type { AiAttachment } from '@/service/api/ai-context';
import type { StudioUpload } from '../../composables/use-studio';
import { sizeText } from './composer-rules';

/** 一个附件的小卡。输入框里和我的气泡下面用的是同一个，只是气泡下面的不能删。 */
defineOptions({ name: 'AiStudioAttachmentChip' });

const props = defineProps<{
  attachment?: AiAttachment;
  upload?: StudioUpload;
  /** 还没发出去：能删、能重试、粘贴的文字能放回输入框 */
  editable?: boolean;
}>();
const emit = defineEmits<{ remove: []; retry: []; restore: [] }>();

const name = computed(() => props.attachment?.filename ?? props.upload?.name ?? '');
const size = computed(() => {
  const a = props.attachment;
  if (a?.kind === 'paste' && a.chars) return `${a.chars} 字`;
  return sizeText(a ? (a.size_bytes ?? a.size ?? 0) : (props.upload?.size ?? 0));
});
const pasted = computed(() => props.attachment?.kind === 'paste' || props.upload?.text !== undefined);
const busy = computed(() =>
  props.upload ? props.upload.state === 'uploading' : ['pending', 'processing'].includes(props.attachment?.status ?? ''),
);
const failed = computed(() => props.upload?.state === 'failed' || props.attachment?.status === 'failed');
const note = computed(() => {
  if (props.upload) return failed.value ? props.upload.error || '没传上去' : '正在上传';
  if (failed.value) return props.attachment?.error || '没读出来';
  return busy.value ? '正在读取' : size.value;
});
const restorable = computed(() => props.editable && pasted.value && !busy.value);
</script>

<template>
  <div class="chip" :class="{ 'is-failed': failed }" :title="`${name}（${note}）`">
    <ElIcon :size="18" class="chip__icon" :class="{ 'is-spin': busy }">
      <Loading v-if="busy" />
      <Memo v-else-if="pasted" />
      <Picture v-else-if="attachment?.kind === 'image'" />
      <Document v-else />
    </ElIcon>
    <div class="chip__main">
      <div class="chip__name">{{ name }}</div>
      <div class="chip__note">
        <button v-if="restorable" type="button" class="chip__link" @click="emit('restore')">恢复到输入框</button>
        <template v-else>{{ note }}</template>
      </div>
    </div>
    <button v-if="editable && failed" type="button" class="chip__btn" aria-label="重试" title="重试" @click="emit('retry')">
      <ElIcon :size="14"><RefreshRight /></ElIcon>
    </button>
    <button v-if="editable" type="button" class="chip__btn" aria-label="移除" title="移除" @click="emit('remove')">
      <ElIcon :size="14"><Close /></ElIcon>
    </button>
  </div>
</template>

<style scoped lang="scss">
.chip {
  display: flex;
  width: 190px;
  flex-shrink: 0;
  align-items: center;
  gap: 8px;
  padding: 6px 6px 6px 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-fill-color-light);
  text-align: left;

  &.is-failed {
    border-color: var(--el-color-danger-light-5);
  }
}

.chip__icon {
  flex-shrink: 0;
  color: var(--el-color-primary);

  &.is-spin {
    animation: chip-spin 1s linear infinite;
  }

  .chip.is-failed & {
    color: var(--el-color-danger);
  }
}

.chip__main {
  min-width: 0;
  flex: 1;
}

.chip__name,
.chip__note {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.chip__name {
  font-size: 13px;
  line-height: 18px;
  color: var(--el-text-color-primary);
}

.chip__note {
  font-size: 12px;
  line-height: 16px;
  color: var(--el-text-color-secondary);

  .chip.is-failed & {
    color: var(--el-color-danger);
  }
}

.chip__link,
.chip__btn {
  padding: 0;
  border: 0;
  background: none;
  font: inherit;
  cursor: pointer;
}

.chip__link {
  color: var(--el-color-primary);
}

.chip__btn {
  display: flex;
  width: 22px;
  height: 22px;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border-radius: 4px;
  color: var(--el-text-color-secondary);

  &:hover {
    background: var(--el-fill-color-dark);
    color: var(--el-text-color-primary);
  }
}

@keyframes chip-spin {
  to {
    transform: rotate(360deg);
  }
}
</style>
