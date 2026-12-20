<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { ElIcon, ElInput, ElMessage, ElTooltip } from 'element-plus';
import { Paperclip, Top } from '@element-plus/icons-vue';
import type { GuideAskMode } from '@/service/api/ai-guide';
import type { GuideFile, GuideFileRules } from '@/service/api/ai-guide-config';
import type { StudioUpload } from '@/views/ai-studio/composables/use-studio';
import AttachmentChip from '@/views/ai-studio/modules/chat/attachment-chip.vue';
import {
  THIRD_PARTY_NOTICE,
  imageFilename,
  pastedFiles,
  shouldBecomeAttachment,
} from '@/views/ai-studio/modules/chat/composer-rules';
import FileNotes from './file-notes.vue';
import { fileNotes } from './guide-files';
import { QUESTION_MAX, isSendKey } from './guide-turn';
import { sendKeyHint } from '@/utils/jdy2-send-key';

/**
 * 输入框：未发送的附件在框内最上面一行，下面一排是上传、分析需求、发送（附件卡和规矩同 AI 工作台）。
 * 回车换行，Ctrl（苹果上 ⌘）+回车发送；回答过程中可以先打下一句。
 */
const props = defineProps<{
  sending: boolean;
  files: GuideFile[];
  uploads: StudioUpload[];
  rules: GuideFileRules;
  /** 配置功能没开时只能问教程，提示文字跟着变 */
  canConfig: boolean;
  /** 长文字交给外面存成附件；返回 false 表示存不了，照常粘贴 */
  savePasted: (text: string) => boolean;
}>();
const emit = defineEmits<{
  send: [mode: GuideAskMode];
  stop: [];
  files: [files: File[]];
  removeFile: [id: number];
  retryFile: [id: number];
  restorePaste: [id: number];
  removeUpload: [key: string];
  retryUpload: [key: string];
}>();
const text = defineModel<string>({ required: true });
const inputRef = ref<InstanceType<typeof ElInput> | null>(null);
const fileRef = ref<HTMLInputElement | null>(null);

const hasFiles = computed(() => props.files.length > 0 || props.uploads.length > 0);
const notes = computed(() => fileNotes(props.files, 'draft'));
const uploading = computed(() => props.uploads.some((u) => u.state === 'uploading'));
const hasContent = computed(
  () => Boolean(text.value.trim()) || props.files.some((f) => f.status !== 'failed'),
);
const sendable = computed(() => hasContent.value && !uploading.value && !props.sending);
const sendTip = computed(() =>
  uploading.value ? '附件还在上传，传完就能发送' : `发送（${sendKeyHint()}）`,
);
const accept = computed(() => props.rules.ext.map((e) => `.${e.replace(/^\./, '')}`).join(','));
const uploadTip = computed(() =>
  props.rules.enabled
    ? `上传图片、Excel、Word、PDF 或文本，单个不超过 ${props.rules.maxMb} MB，也可以直接拖进来或粘贴。${THIRD_PARTY_NOTICE}`
    : props.rules.reason || '现在不能传附件',
);

function send(mode: GuideAskMode) {
  if (sendable.value) emit('send', mode);
}

function onKeydown(e: Event | KeyboardEvent) {
  if (!(e instanceof KeyboardEvent) || !isSendKey(e)) return;
  e.preventDefault();
  send('auto');
}

function onPick(e: Event) {
  const input = e.target as HTMLInputElement;
  const files = Array.from(input.files ?? []);
  input.value = '';
  if (files.length) emit('files', files);
}

function onPaste(e: ClipboardEvent) {
  const files = pastedFiles(e.clipboardData);
  if (files.length) {
    e.preventDefault();
    // 截图粘进来都叫 image.png，换个分得清的名字
    emit(
      'files',
      files.map((f, i) => {
        const name = imageFilename(f.name, f.type, i);
        return name === f.name ? f : new File([f], name, { type: f.type });
      }),
    );
    return;
  }
  const pasted = e.clipboardData?.getData('text/plain') ?? '';
  if (shouldBecomeAttachment(pasted) && props.savePasted(pasted)) {
    e.preventDefault();
    ElMessage.info('文字较长，已放进附件，不用的话可以恢复到输入框');
  }
}

function focus() {
  nextTick(() => {
    inputRef.value?.focus();
    const el = inputRef.value?.textarea;
    el?.setSelectionRange(el.value.length, el.value.length);
  });
}

/** 接在已有内容后面，不覆盖正在写的话 */
function append(value: string) {
  text.value = text.value.trim() ? `${text.value.trimEnd()}\n${value}` : value;
  focus();
}

defineExpose({ focus, append });
</script>

<template>
  <div class="composer" @paste="onPaste">
    <div v-if="hasFiles" class="composer__files">
      <AttachmentChip
        v-for="f in files"
        :key="f.id"
        :attachment="f"
        editable
        @remove="emit('removeFile', f.id)"
        @retry="emit('retryFile', f.id)"
        @restore="emit('restorePaste', f.id)"
      />
      <AttachmentChip
        v-for="u in uploads"
        :key="u.key"
        :upload="u"
        :editable="u.state === 'failed'"
        @remove="emit('removeUpload', u.key)"
        @retry="emit('retryUpload', u.key)"
        @restore="append(u.text ?? ''), emit('removeUpload', u.key)"
      />
    </div>
    <div v-if="hasFiles" class="composer__notice">{{ THIRD_PARTY_NOTICE }}</div>
    <FileNotes class="composer__notes" :notes="notes" @retry="emit('retryFile', $event)" />

    <ElInput
      ref="inputRef"
      v-model="text"
      type="textarea"
      :autosize="{ minRows: 2, maxRows: 10 }"
      :maxlength="QUESTION_MAX"
      resize="none"
      :aria-label="canConfig ? '问题或想改的配置' : '问题'"
      :placeholder="canConfig ? '直接说想改什么，或者问一个功能怎么用' : '问一个功能怎么用，或者说说你的业务'"
      @keydown="onKeydown"
    />

    <div class="composer__bar">
      <input ref="fileRef" type="file" multiple hidden :accept="accept" @change="onPick" />
      <ElTooltip :content="uploadTip" placement="top-start" :show-after="300" popper-class="guide-tip">
        <span>
          <button
            type="button"
            class="composer__btn is-icon"
            aria-label="上传附件"
            :disabled="!rules.enabled"
            @click="fileRef?.click()"
          >
            <ElIcon :size="18"><Paperclip /></ElIcon>
          </button>
        </span>
      </ElTooltip>
      <ElTooltip content="拆开需求逐条对照系统功能，给出搭建方案" placement="top" :show-after="300">
        <span>
          <button
            type="button"
            class="composer__btn"
            :disabled="!sendable || !text.trim()"
            @click="send('analysis')"
          >
            分析需求
          </button>
        </span>
      </ElTooltip>
      <div class="composer__right">
        <button v-if="sending" type="button" class="composer__btn" @click="emit('stop')">
          停止
        </button>
        <ElTooltip :content="sendTip" placement="top-end" :show-after="300">
          <span>
            <button
              type="button"
              class="composer__send"
              aria-label="发送"
              :disabled="!sendable"
              @click="send('auto')"
            >
              <ElIcon :size="18"><Top /></ElIcon>
            </button>
          </span>
        </ElTooltip>
      </div>
    </div>
    <div class="composer__keytip">{{ sendKeyHint() }}</div>
  </div>
</template>

<!-- 提示框挂在 body 上，scoped 够不着 -->
<style lang="scss">
.guide-tip {
  max-width: 280px;
  line-height: 1.6;
}
</style>

<style scoped lang="scss">
.composer {
  border: 1px solid var(--el-border-color);
  border-radius: 14px;
  background: var(--el-bg-color);
  transition: border-color 0.15s;

  &:focus-within {
    border-color: var(--el-color-primary);
  }

  :deep(.el-textarea__inner) {
    padding: 10px 14px 4px;
    background: transparent;
    box-shadow: none;
    line-height: 1.6;
  }
}

.composer__files {
  display: flex;
  gap: 8px;
  padding: 10px 12px 0;
  overflow-x: auto;
  scrollbar-width: thin;
}

.composer__notes {
  padding: 6px 14px 0;
}

.composer__notice {
  padding: 6px 14px 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.composer__keytip {
  padding: 0 12px 6px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
  text-align: right;
}

.composer__bar {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 4px 8px 8px;
}

.composer__btn {
  display: inline-flex;
  align-items: center;
  height: 30px;
  padding: 0 9px;
  border: 0;
  border-radius: 8px;
  background: none;
  color: var(--el-text-color-regular);
  font-size: 13px;
  white-space: nowrap;
  cursor: pointer;

  &:hover:not(:disabled) {
    background: var(--el-fill-color-light);
  }

  &:focus-visible {
    outline: 2px solid var(--el-color-primary);
  }

  &.is-icon {
    padding: 0 6px;
  }

  &:disabled {
    color: var(--el-text-color-placeholder);
    cursor: not-allowed;
  }
}

.composer__right {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-left: auto;
}

.composer__send {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  border: 0;
  border-radius: 50%;
  background: var(--el-color-primary);
  color: #fff;
  cursor: pointer;

  &:hover:not(:disabled) {
    background: var(--el-color-primary-light-3);
  }

  &:focus-visible {
    outline: 2px solid var(--el-color-primary);
    outline-offset: 2px;
  }

  &:disabled {
    background: var(--el-fill-color-dark);
    color: var(--el-text-color-placeholder);
    cursor: not-allowed;
  }
}
</style>
