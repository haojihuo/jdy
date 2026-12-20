<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import {
  ElDropdown,
  ElDropdownItem,
  ElDropdownMenu,
  ElIcon,
  ElInput,
  ElMessage,
  ElOption,
  ElSelect,
  ElTooltip,
} from 'element-plus';
import { ArrowDown, Check, Close, MagicStick, Paperclip, Top } from '@element-plus/icons-vue';
import type { AiAttachment } from '@/service/api/ai-context';
import type { AiStudioEditMode, AiStudioEditModeValue, AiStudioModelOption } from '@/service/api/ai-studio';
import type { AiTool } from '@/service/api/ai-tools';
import type { ToolPickChip } from '../../composables/use-ai-tool-picker';
import type { StudioUpload } from '../../composables/use-studio';
import { EDIT_MODE_DISABLED_TIP, EDIT_MODE_LABEL, EDIT_MODE_TIP } from '../plan-preview/plan-model';
import AttachmentChip from './attachment-chip.vue';
import { sendKeyHint } from '@/utils/jdy2-send-key';
import {
  TEXT_MAX,
  THIRD_PARTY_NOTICE,
  charCount,
  imageFilename,
  isSendKey,
  loadDraft,
  pastedFiles,
  saveDraft,
  shouldBecomeAttachment,
} from './composer-rules';

/**
 * 输入框。未发送的附件在框内最上面一行，横着滚，不占对话区；
 * 下面一排是上传、模型、深度思考和发送。写到一半的话自动存在本地。
 */
defineOptions({ name: 'AiStudioComposer' });

const props = defineProps<{
  sessionId: number;
  placeholder: string;
  /** 能不能发（不能发时照样能写） */
  canSend: boolean;
  /** 不能发的原因，放在按钮的提示里 */
  blockedReason: string;
  stoppable: boolean;
  attachments: AiAttachment[];
  uploads: StudioUpload[];
  attachmentRules: { enabled: boolean; reason: string; ext: string[]; maxMb: number };
  models: AiStudioModelOption[];
  selectionLabel: string;
  /** 能不能用 AI 小工具：不能用时 / 就是普通字符，不弹任何东西 */
  toolsEnabled: boolean;
  tools: AiTool[];
  forms: Array<{ key: string; name: string }>;
  selectionFormKey: string;
  /** 长文字交给外面存成附件；返回 false 表示存不了，照常粘贴 */
  savePasted: (text: string) => boolean;
  /** 改法开关「直接改 / 先看方案」（计划模式）；没有就不显示 */
  editMode?: AiStudioEditMode | null;
  /** 开关当前显示的值（点了还没回来时先动） */
  modeValue?: AiStudioEditModeValue;
  modeBusy?: boolean;
}>();
const emit = defineEmits<{
  send: [text: string, tool: ToolPickChip | null];
  stop: [];
  files: [files: File[]];
  unselect: [];
  needTools: [];
  removeAttachment: [id: number];
  retryAttachment: [id: number];
  restorePaste: [id: number];
  removeUpload: [key: string];
  retryUpload: [key: string];
  switchMode: [mode: AiStudioEditModeValue];
}>();

const model = defineModel<string>('model', { required: true });
const deepThink = defineModel<boolean>('deepThink', { required: true });

const draft = ref(loadDraft(localStorage, props.sessionId));
const toolChip = ref<ToolPickChip | null>(null);
const inputRef = ref<InstanceType<typeof ElInput>>();
const fileRef = ref<HTMLInputElement>();

// ---------- 草稿 ----------

let saveTimer: number | undefined;
function flushDraft() {
  window.clearTimeout(saveTimer);
  saveDraft(localStorage, props.sessionId, draft.value);
}
watch(draft, () => {
  window.clearTimeout(saveTimer);
  saveTimer = window.setTimeout(flushDraft, 300);
});
onMounted(() => window.addEventListener('pagehide', flushDraft));
onBeforeUnmount(() => {
  window.removeEventListener('pagehide', flushDraft);
  flushDraft();
});

// ---------- / 选 AI 小工具 ----------

const pickerIndex = ref(0);
/** 按了 Esc 就别再弹，直到换一个词 */
const dismissed = ref('');

const slash = computed<string | null>(() => {
  if (!props.toolsEnabled) return null;
  const m = /(?:^|\s)\/([^\s/]*)$/.exec(draft.value);
  return m && draft.value !== dismissed.value ? m[1] : null;
});
const pickerItems = computed(() => {
  if (slash.value === null) return [];
  const q = slash.value.toLowerCase();
  return props.tools
    .filter((t) => !q || t.name.toLowerCase().includes(q) || (t.description ?? '').toLowerCase().includes(q))
    .slice(0, 8);
});
/** 一个能选的都没有就不弹：不提醒用户去用一个他用不了的东西 */
const pickerOpen = computed(() => pickerItems.value.length > 0);

watch(slash, (now, before) => {
  if (now !== null && before === null) {
    pickerIndex.value = 0;
    emit('needTools');
  }
});
watch(pickerItems, (items) => {
  if (pickerIndex.value >= items.length) pickerIndex.value = 0;
});
watch(
  () => props.selectionFormKey,
  (key) => {
    if (toolChip.value && key) toolChip.value = { ...toolChip.value, formKey: key };
  },
);

function pickTool(tool: AiTool, formKey = '') {
  draft.value = draft.value.replace(/(^|\s)\/[^\s/]*$/, '$1').trimEnd();
  toolChip.value = { tool, formKey: formKey || props.selectionFormKey || toolChip.value?.formKey || '' };
  focus();
}

// ---------- 发送 ----------

const uploading = computed(() => props.uploads.some((u) => u.state === 'uploading'));
const hasContent = computed(
  () =>
    Boolean(draft.value.trim()) ||
    props.attachments.some((a) => a.status !== 'failed') ||
    toolChip.value !== null,
);
const sendable = computed(() => props.canSend && hasContent.value && !uploading.value);
const sendTip = computed(() => {
  if (!props.canSend) return props.blockedReason;
  if (uploading.value) return '附件还在上传，传完就能发送';
  return `发送（${sendKeyHint()}）`;
});

function send() {
  if (!sendable.value) return;
  if (charCount(draft.value) > TEXT_MAX) {
    ElMessage.warning(`一次最多说 ${TEXT_MAX} 字，多出来的可以放进文件里上传`);
    return;
  }
  const text = draft.value.trim();
  const tool = toolChip.value;
  // 先清空再交出去：发送要等好一会儿才有结果，没发出去时内容在气泡上，不在这里
  draft.value = '';
  toolChip.value = null;
  flushDraft();
  emit('send', text, tool);
}

function onKeydown(evt: Event | KeyboardEvent) {
  if (!(evt instanceof KeyboardEvent)) return;
  const e = evt;

  if (pickerOpen.value && !e.isComposing && e.keyCode !== 229) {
    const count = pickerItems.value.length;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      pickerIndex.value = (pickerIndex.value + (e.key === 'ArrowDown' ? 1 : count - 1)) % count;
      return;
    }
    if ((e.key === 'Enter' && !e.shiftKey && !e.ctrlKey && !e.metaKey) || e.key === 'Tab') {
      e.preventDefault();
      pickTool(pickerItems.value[pickerIndex.value]);
      return;
    }
    if (e.key === 'Escape') {
      e.preventDefault();
      dismissed.value = draft.value;
      return;
    }
  }

  if (isSendKey(e)) {
    e.preventDefault();
    send();
  }
}

// ---------- 附件 ----------

const accept = computed(() => props.attachmentRules.ext.map((e) => `.${e.replace(/^\./, '')}`).join(','));
const uploadTip = computed(() =>
  props.attachmentRules.enabled
    ? `上传图片或文档，单个不超过 ${props.attachmentRules.maxMb} MB，也可以直接拖进来。${THIRD_PARTY_NOTICE}`
    : props.attachmentRules.reason,
);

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
    emit(
      'files',
      files.map((f, i) => {
        const name = imageFilename(f.name, f.type, i);
        return name === f.name ? f : new File([f], name, { type: f.type });
      }),
    );
    return;
  }

  const text = e.clipboardData?.getData('text/plain') ?? '';
  if (shouldBecomeAttachment(text) && props.savePasted(text)) {
    e.preventDefault();
    ElMessage.info('文字较长，已放进附件，不用的话可以恢复到输入框');
  }
}

// ---------- 模型 ----------

const currentModel = computed(() => props.models.find((m) => m.key === model.value) ?? props.models[0]);
const canThink = computed(() => currentModel.value?.deep_think !== false);
const thinkTip = computed(() => {
  if (!canThink.value) return '这个模型不支持深度思考';
  return deepThink.value ? '深度思考已开：想得更细，但更慢，也更费 AI 额度' : '深度思考已关：回答更快';
});

// ---------- 改法开关 ----------

const MODES: AiStudioEditModeValue[] = ['direct', 'plan'];
function modeTip(mode: AiStudioEditModeValue): string {
  return props.editMode?.applicable ? EDIT_MODE_TIP[mode] : EDIT_MODE_DISABLED_TIP;
}

// ---------- 给外面用的 ----------

function focus() {
  nextTick(() => inputRef.value?.focus());
}

function setText(text: string) {
  draft.value = text;
  focus();
}

/** 接在已有内容后面（恢复粘贴的文字、把没发出去的话放回来） */
function appendText(text: string) {
  draft.value = draft.value.trim() ? `${draft.value.trimEnd()}\n${text}` : text;
  focus();
}

defineExpose({ focus, setText, appendText, pickTool, hasText: () => Boolean(draft.value.trim()) });
</script>

<template>
  <div class="composer" data-dock-avoid>
    <div v-if="pickerOpen" class="composer__picker" role="listbox" aria-label="AI 小工具">
      <button
        v-for="(tool, i) in pickerItems"
        :key="tool.id"
        type="button"
        role="option"
        :aria-selected="i === pickerIndex"
        class="composer__tool"
        :class="{ 'is-active': i === pickerIndex }"
        @mousedown.prevent="pickTool(tool)"
        @mouseenter="pickerIndex = i"
      >
        <b>{{ tool.name }}</b>
        <span>{{ tool.description }}</span>
      </button>
    </div>

    <div class="composer__box" @paste="onPaste">
      <div v-if="attachments.length || uploads.length" class="composer__files">
        <AttachmentChip
          v-for="a in attachments"
          :key="a.id"
          :attachment="a"
          editable
          @remove="emit('removeAttachment', a.id)"
          @retry="emit('retryAttachment', a.id)"
          @restore="emit('restorePaste', a.id)"
        />
        <AttachmentChip
          v-for="u in uploads"
          :key="u.key"
          :upload="u"
          :editable="u.state === 'failed'"
          @remove="emit('removeUpload', u.key)"
          @retry="emit('retryUpload', u.key)"
          @restore="appendText(u.text ?? ''), emit('removeUpload', u.key)"
        />
      </div>

      <div v-if="attachments.length || uploads.length" class="composer__notice">{{ THIRD_PARTY_NOTICE }}</div>

      <div v-if="selectionLabel || toolChip" class="composer__scope">
        <span v-if="selectionLabel" class="composer__tag">
          <span class="composer__tag-text">针对 {{ selectionLabel }}</span>
          <button type="button" aria-label="取消选中" @click="emit('unselect')"><ElIcon :size="12"><Close /></ElIcon></button>
        </span>
        <template v-if="toolChip">
          <span class="composer__tag">
            <ElIcon :size="12"><MagicStick /></ElIcon>
            <span class="composer__tag-text">挂上「{{ toolChip.tool.name }}」</span>
            <button type="button" aria-label="不挂了" @click="toolChip = null"><ElIcon :size="12"><Close /></ElIcon></button>
          </span>
          <ElSelect
            v-if="!selectionFormKey"
            v-model="toolChip.formKey"
            size="small"
            clearable
            placeholder="挂到哪张表单"
            class="composer__form"
          >
            <ElOption v-for="f in forms" :key="f.key" :label="f.name" :value="f.key" />
          </ElSelect>
        </template>
      </div>

      <ElInput
        ref="inputRef"
        v-model="draft"
        type="textarea"
        resize="none"
        :autosize="{ minRows: 2, maxRows: 9 }"
        :placeholder="placeholder"
        aria-label="对话内容"
        @keydown="onKeydown"
      />

      <div class="composer__bar">
        <input ref="fileRef" type="file" multiple hidden :accept="accept" @change="onPick" />
        <ElTooltip :content="uploadTip" placement="top" :show-after="300" popper-class="jdy2-studio-tip">
          <span>
            <button
              type="button"
              class="composer__btn is-icon"
              aria-label="上传附件"
              :disabled="!attachmentRules.enabled"
              @click="fileRef?.click()"
            >
              <ElIcon :size="18"><Paperclip /></ElIcon>
            </button>
          </span>
        </ElTooltip>

        <div
          v-if="editMode"
          class="composer__mode"
          :class="{ 'is-disabled': !editMode.applicable }"
          role="group"
          aria-label="改法"
        >
          <ElTooltip
            v-for="m in MODES"
            :key="m"
            :content="modeTip(m)"
            placement="top"
            :show-after="300"
            popper-class="jdy2-studio-tip"
          >
            <span>
              <button
                type="button"
                class="composer__mode-btn"
                :class="{ 'is-on': modeValue === m, 'is-plan': m === 'plan' }"
                :aria-pressed="modeValue === m"
                :disabled="!editMode.applicable || modeBusy"
                @click="emit('switchMode', m)"
              >
                {{ EDIT_MODE_LABEL[m] }}
              </button>
            </span>
          </ElTooltip>
        </div>

        <ElDropdown v-if="models.length > 1" trigger="click" placement="top-start" @command="(key: string) => (model = key)">
          <button type="button" class="composer__btn" aria-label="选择模型">
            <span class="composer__model">{{ currentModel?.key === 'auto' ? '自动选模型' : currentModel?.label }}</span>
            <ElIcon :size="12"><ArrowDown /></ElIcon>
          </button>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem v-for="m in models" :key="m.key" :command="m.key">
                <div class="composer__option">
                  <ElIcon :size="14" :style="{ visibility: m.key === currentModel?.key ? 'visible' : 'hidden' }"><Check /></ElIcon>
                  <div>
                    <div>{{ m.label }}</div>
                    <div v-if="m.hint" class="composer__hint">{{ m.hint }}</div>
                  </div>
                </div>
              </ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>

        <ElTooltip :content="thinkTip" placement="top" :show-after="300">
          <button
            type="button"
            class="composer__btn is-toggle"
            :class="{ 'is-on': deepThink && canThink }"
            :aria-pressed="deepThink && canThink"
            :disabled="!canThink"
            @click="deepThink = !deepThink"
          >
            深度思考
          </button>
        </ElTooltip>

        <div class="composer__right">
          <button v-if="stoppable" type="button" class="composer__btn" @click="emit('stop')">停止生成</button>
          <ElTooltip :content="sendTip" placement="top-end" :show-after="300">
            <span>
              <button type="button" class="composer__send" aria-label="发送" :disabled="!sendable" @click="send">
                <ElIcon :size="18"><Top /></ElIcon>
              </button>
            </span>
          </ElTooltip>
        </div>
      </div>
      <div class="composer__keytip">{{ sendKeyHint() }}</div>
    </div>
  </div>
</template>

<!-- 提示框挂在 body 上，scoped 够不着 -->
<style lang="scss">
.jdy2-studio-tip {
  max-width: 280px;
  line-height: 1.6;
}
</style>

<style scoped lang="scss">
.composer {
  position: relative;
  padding: 0 14px 14px;
}

.composer__box {
  border: 1px solid var(--el-border-color);
  border-radius: 14px;
  background: var(--el-bg-color);
  transition: border-color 0.15s;

  &:focus-within {
    border-color: var(--el-color-primary);
  }

  :deep(.el-textarea__inner) {
    padding: 10px 14px 4px;
    border: 0;
    background: transparent;
    box-shadow: none;
    font-size: 14px;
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

.composer__notice {
  padding: 6px 14px 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.composer__scope {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  padding: 10px 12px 0;
}

.composer__tag {
  display: inline-flex;
  max-width: 100%;
  align-items: center;
  gap: 4px;
  padding: 2px 4px 2px 8px;
  border-radius: 6px;
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
  font-size: 12px;
  line-height: 20px;

  button {
    display: flex;
    padding: 3px;
    border: 0;
    border-radius: 4px;
    background: none;
    color: inherit;
    cursor: pointer;

    &:hover {
      background: var(--el-color-primary-light-7);
    }
  }
}

.composer__tag-text {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.composer__form {
  width: 150px;
}

.composer__bar {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 4px 8px 8px;
}

.composer__btn {
  display: inline-flex;
  height: 30px;
  align-items: center;
  gap: 4px;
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

  &.is-icon {
    padding: 0 6px;
  }

  /* 能开关的东西要长得像能点：关着时也有边框 */
  &.is-toggle {
    margin-left: 4px;
    border: 1px solid var(--el-border-color);
  }

  &.is-on {
    border-color: var(--el-color-primary-light-5);
    background: var(--el-color-primary-light-9);
    color: var(--el-color-primary);
  }

  &:disabled {
    color: var(--el-text-color-placeholder);
    cursor: not-allowed;
  }
}

.composer__mode {
  display: inline-flex;
  margin: 0 4px;
  padding: 2px;
  border: 1px solid var(--el-border-color);
  border-radius: 14px;
  background: var(--el-fill-color-light);

  &.is-disabled {
    opacity: 0.6;
  }
}

.composer__mode-btn {
  height: 24px;
  padding: 0 10px;
  border: 0;
  border-radius: 11px;
  background: transparent;
  color: var(--el-text-color-regular);
  font-size: 12px;
  white-space: nowrap;
  cursor: pointer;

  &.is-on {
    background: var(--el-bg-color);
    box-shadow: 0 1px 2px rgb(0 0 0 / 12%);
    color: var(--el-text-color-primary);
    font-weight: 600;
  }

  &.is-on.is-plan {
    color: #6d28d9;
  }

  &:disabled {
    cursor: not-allowed;
  }
}

.composer__model {
  max-width: 96px;
  overflow: hidden;
  text-overflow: ellipsis;
}

.composer__right {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-left: auto;
}

.composer__send {
  display: flex;
  width: 34px;
  height: 34px;
  align-items: center;
  justify-content: center;
  border: 0;
  border-radius: 50%;
  background: var(--el-color-primary);
  color: #fff;
  cursor: pointer;

  &:hover:not(:disabled) {
    background: var(--el-color-primary-light-3);
  }

  &:disabled {
    background: var(--el-fill-color-dark);
    color: var(--el-text-color-placeholder);
    cursor: not-allowed;
  }
}

.composer__option {
  display: flex;
  max-width: 260px;
  align-items: flex-start;
  gap: 8px;
  padding: 2px 0;
  line-height: 1.5;
  white-space: normal;

  .el-icon {
    margin-top: 3px;
    color: var(--el-color-primary);
  }
}

.composer__keytip {
  padding: 0 4px 2px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
  text-align: right;
}

.composer__hint {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.composer__picker {
  position: absolute;
  right: 14px;
  bottom: calc(100% - 4px);
  left: 14px;
  z-index: 20;
  max-height: 280px;
  padding: 4px;
  overflow-y: auto;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: var(--el-bg-color-overlay);
  box-shadow: var(--el-box-shadow-light);
}

.composer__tool {
  display: flex;
  width: 100%;
  gap: 8px;
  padding: 7px 10px;
  border: 0;
  border-radius: 6px;
  background: none;
  color: var(--el-text-color-primary);
  font-size: 13px;
  text-align: left;
  cursor: pointer;

  b {
    flex-shrink: 0;
    font-weight: 600;
  }

  span {
    min-width: 0;
    overflow: hidden;
    color: var(--el-text-color-secondary);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &.is-active {
    background: var(--el-fill-color-light);
  }
}

.composer button:focus-visible {
  outline: 2px solid var(--el-color-primary);
  outline-offset: 1px;
}
</style>
