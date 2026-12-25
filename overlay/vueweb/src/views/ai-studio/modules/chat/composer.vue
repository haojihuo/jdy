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
import {
  ArrowDown,
  Check,
  Close,
  MagicStick,
  Microphone,
  Paperclip,
  Top,
  UserFilled,
} from '@element-plus/icons-vue';
import type { AiAttachment } from '@/service/api/ai-context';
import type {
  AiStudioEditMode,
  AiStudioEditModeValue,
  AiStudioModelOption,
} from '@/service/api/ai-studio';
import type { AiTool } from '@/service/api/ai-tools';
import { fetchComposerMenu, fetchSessionMentions } from '@/service/api/ai-composer';
import { fetchSessionExperts, saveSessionExperts } from '@/service/api/ai-expert';
import { aiErrorCode, createBlankStudioSession } from '@/service/api/ai-studio';
import { resolveAiError } from '@/service/api/ai-generator';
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
import ApproverGap from './capability/approver-gap.vue';
import CapabilityMenu from './capability/capability-menu.vue';
import PeoplePicker from './capability/people-picker.vue';
import {
  type MentionTag,
  type MenuGroup,
  type MenuItem,
  type Person,
  findTrigger,
  insertPerson,
  rebase,
  segments,
  snapCaret,
  trimmed,
} from './capability/mention-text';
import { remember, setHistory, tagsOf } from './capability/mention-store';
import { useComposerVoice } from './capability/use-composer-voice';
import { extName } from '@/utils/ext-name';
import NoSecret from '@/views/ai-tools/shared/no-secret.vue';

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
  /** 「/」菜单里要工作台配合的：跳到自检、打开发布确认、打开资料抽屉、专家换了要刷新 */
  act: [action: { type: string; [key: string]: unknown }];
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

// ---------- @ 的人 ----------

/** 文字里哪几段是人。只在 onText 里跟着文字一起动 */
const tags = ref<MentionTag[]>(tagsOf(draft.value));
const parts = computed(() => (tags.value.length ? segments(draft.value, tags.value) : []));
const mirrorRef = ref<HTMLElement>();
const caret = ref(draft.value.length);
let lastCaret = caret.value;
const area = () => inputRef.value?.textarea as HTMLTextAreaElement | undefined;

function put(text: string, at: number, next: MentionTag[]) {
  draft.value = text;
  tags.value = next;
  caret.value = at;
  lastCaret = at;
  nextTick(() => {
    const el = area();
    if (!el) return;
    el.focus();
    el.setSelectionRange(at, at);
    syncScroll();
  });
}

function onText(text: string) {
  const before = draft.value;
  const at = area()?.selectionStart ?? text.length;
  const e = rebase(before, text, tags.value, at);
  if (e.text !== text) {
    put(e.text, e.caret, e.tags); // 删到了人名里：把剩下的半截也去掉
    return;
  }
  draft.value = text;
  tags.value = e.tags;
  caret.value = at;
  lastCaret = at;
}

/** 光标不停在人名中间；选中一段时不管 */
function onSelect() {
  const el = area();
  if (!el || document.activeElement !== el || el.selectionStart !== el.selectionEnd) return;
  const at = snapCaret(tags.value, el.selectionStart, lastCaret);
  if (at !== el.selectionStart) el.setSelectionRange(at, at);
  caret.value = at;
  lastCaret = at;
}

function syncScroll() {
  const el = area();
  if (el && mirrorRef.value) mirrorRef.value.scrollTop = el.scrollTop;
}

onMounted(() => {
  document.addEventListener('selectionchange', onSelect);
  area()?.addEventListener('scroll', syncScroll, { passive: true });
  fetchSessionMentions(props.sessionId)
    .then((r) => setHistory(r.messages))
    .catch(() => undefined); // 读不到就只是历史里不标颜色
});
onBeforeUnmount(() => document.removeEventListener('selectionchange', onSelect));

// ---------- / 和 @ 弹出来的单子 ----------

/** 按了 Esc、或者是粘贴进来的，这个符号就不再弹 */
const muted = ref(-1);
const focused = ref(false);
const menuRef = ref<InstanceType<typeof CapabilityMenu>>();
const peopleRef = ref<InstanceType<typeof PeoplePicker>>();

const trigger = computed(() => {
  const t = focused.value ? findTrigger(draft.value, caret.value) : null;
  return t && t.at !== muted.value && !tags.value.some((x) => x.at === t.at) ? t : null;
});
const menuOpen = computed(() => trigger.value?.sign === '/');
const peopleOpen = computed(() => trigger.value?.sign === '@');
const popup = computed(() =>
  menuOpen.value ? menuRef.value : peopleOpen.value ? peopleRef.value : undefined,
);
watch(draft, (text) => {
  if (muted.value >= 0 && !/[/@]/.test(text[muted.value] ?? '')) muted.value = -1;
});

const menuGroups = ref<MenuGroup[]>([]);
const menuState = ref<'idle' | 'loading' | 'failed'>('idle');
async function loadMenu() {
  menuState.value = 'loading';
  try {
    menuGroups.value = (await fetchComposerMenu(props.sessionId)).groups;
    menuState.value = 'idle';
  } catch {
    menuState.value = 'failed';
  }
}
watch(menuOpen, (open) => {
  if (!open) return;
  // 每次打开都重新问：发布状态、自检、专家随时在变
  void loadMenu();
  emit('needTools');
});

/** 去掉正在打的「/词」或「@词」 */
function dropTrigger() {
  const t = trigger.value;
  if (!t) return;
  const end = t.at + 1 + t.query.length;
  const e = rebase(
    draft.value,
    draft.value.slice(0, t.at) + draft.value.slice(end),
    tags.value,
    t.at,
  );
  put(e.text, e.caret, e.tags);
}

function insertAtCaret(text: string, openPeople = false) {
  const mark = text.indexOf('|');
  const body = text.replace('|', '');
  const at = Math.min(caret.value, draft.value.length);
  const next = draft.value.slice(0, at) + body + draft.value.slice(at);
  const to = at + (mark < 0 ? body.length : mark);
  put(next, to, rebase(draft.value, next, tags.value, at + body.length).tags);
  if (openPeople) muted.value = -1;
}

/** 点按钮等于打一个符号：前面紧挨着字母数字时补个空格，不然会被当成网址 / 邮箱 */
function typeSign(sign: '/' | '@') {
  const before = draft.value.slice(0, caret.value);
  const gap =
    sign === '/'
      ? before !== '' && !/[\s，。；：、！？]$/.test(before)
      : /[\w.%+\-/]$/.test(before);
  muted.value = -1;
  focused.value = true;
  insertAtCaret(`${gap ? ' ' : ''}${sign}|`);
}

function pickPerson(person: Person) {
  const t = trigger.value;
  if (!t) return;
  const e = insertPerson(draft.value, tags.value, t.at, t.at + 1 + t.query.length, person);
  put(e.text, e.caret, e.tags);
}

async function pickItem(item: MenuItem) {
  const a = item.action;
  dropTrigger();
  switch (a.type) {
    case 'insert':
      nextTick(() => insertAtCaret(String(a.text ?? ''), a.mention === true));
      break;
    case 'tool': {
      const tool = props.tools.find((t) => t.id === a.tool_id);
      if (tool) pickTool(tool);
      else ElMessage.info(`${extName.item}还在读取，请再选一次`);
      break;
    }
    case 'expert':
      await pickExpert(Number(a.expert_id), String(a.name), a.mode === 'join');
      break;
    case 'upload':
      fileRef.value?.click();
      break;
    case 'voice':
      void voice.start();
      break;
    case 'create':
    case 'open':
      await openPage(a);
      break;
    default:
      emit('act', a);
  }
}

/** 先开新标签再等接口：等完再开会被浏览器当成弹窗拦掉 */
async function openPage(a: MenuItem['action']) {
  const base = window.location.href.split('?')[0];
  if (a.type === 'open') {
    window.open(
      a.page === 'session'
        ? `${base}?session=${Number(a.session_id)}`
        : base.replace(/ai-studio.*$/, 'platform-manage/guide-chat'),
      '_blank',
    );
    return;
  }
  const tab = window.open('', '_blank');
  try {
    const session = await createBlankStudioSession();
    const to = `${base}?session=${session.id}`;
    if (tab) tab.location.href = to;
    else window.location.href = to;
  } catch (error) {
    tab?.close();
    ElMessage.error(
      aiErrorCode(error) === 'AI_SERVICE_UNREACHABLE'
        ? 'AI 现在连不上，系统没有建成，请稍后再试。'
        : resolveAiError(error, '没能新建系统，请稍后再试一次'),
    );
  }
}

// ---------- 选专家 ----------

interface ExpertChip {
  name: string;
  join: boolean;
  before: { lead_id: number | null; member_ids: number[] };
}
/** 刚选的专家：选了马上生效，在这条话发出去之前可以点 × 退回原来的 */
const expertChip = ref<ExpertChip | null>(null);
const expertBusy = ref(false);

async function pickExpert(id: number, name: string, join: boolean) {
  if (expertBusy.value) return;
  expertBusy.value = true;
  try {
    const { team } = await fetchSessionExperts(props.sessionId);
    const before = {
      lead_id: team.lead?.expert_id ?? null,
      member_ids: team.members.map((m) => m.expert_id),
    };
    await saveSessionExperts(
      props.sessionId,
      join
        ? { ...before, member_ids: [...before.member_ids, id] }
        : { lead_id: id, member_ids: before.member_ids.filter((m) => m !== id) },
    );
    expertChip.value = { name, join, before: expertChip.value?.before ?? before };
    emit('act', { type: 'experts' });
  } catch (error) {
    ElMessage.error(resolveAiError(error, '没能选上这位专家，请稍后再试'));
  } finally {
    expertBusy.value = false;
    focus();
  }
}

async function undoExpert() {
  const chip = expertChip.value;
  if (!chip || expertBusy.value) return;
  expertBusy.value = true;
  try {
    await saveSessionExperts(props.sessionId, chip.before);
    expertChip.value = null;
    emit('act', { type: 'experts' });
  } catch (error) {
    ElMessage.error(resolveAiError(error, '没能退回，请到「资料与设置 → 参与专家」里改'));
  } finally {
    expertBusy.value = false;
  }
}

// ---------- 语音 ----------

const voice = useComposerVoice((text) => insertAtCaret(text));
const voiceState = voice.state;

// ---------- 挂小工具 ----------

watch(
  () => props.selectionFormKey,
  (key) => {
    if (toolChip.value && key) toolChip.value = { ...toolChip.value, formKey: key };
  },
);

function pickTool(tool: AiTool, formKey = '') {
  toolChip.value = {
    tool,
    formKey: formKey || props.selectionFormKey || toolChip.value?.formKey || '',
  };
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
  const said = trimmed(draft.value, tags.value);
  const text = said.text;
  const tool = toolChip.value;
  voice.stop();
  // 挂了小工具时发出去的话后面还会接一句，人跟着原话走（见 use-ai-tool-picker 的 composeBindInstruction）
  remember(text, said.tags);
  // 先清空再交出去：发送要等好一会儿才有结果，没发出去时内容在气泡上，不在这里
  draft.value = '';
  tags.value = [];
  caret.value = 0;
  toolChip.value = null;
  expertChip.value = null;
  flushDraft();
  emit('send', text, tool);
}

function onKeydown(evt: Event | KeyboardEvent) {
  if (!(evt instanceof KeyboardEvent)) return;
  const e = evt;

  // 正在用输入法拼字时，回车和上下键都是输入法的
  if (popup.value && !e.isComposing && e.keyCode !== 229) {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      popup.value.move(e.key === 'ArrowDown' ? 1 : -1);
      return;
    }
    if (
      (e.key === 'Enter' && !e.shiftKey && !e.ctrlKey && !e.metaKey && !e.altKey) ||
      (e.key === 'Tab' && !e.shiftKey)
    ) {
      // 单子里没有能选的，回车就是换行
      if (popup.value.choose()) e.preventDefault();
      return;
    }
    if (e.key === 'Escape') {
      e.preventDefault();
      e.stopPropagation();
      muted.value = trigger.value?.at ?? -1;
      return;
    }
  }

  if (isSendKey(e)) {
    e.preventDefault();
    send();
  }
}

// ---------- 附件 ----------

const accept = computed(() =>
  props.attachmentRules.ext.map((e) => `.${e.replace(/^\./, '')}`).join(','),
);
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
    return;
  }
  // 粘进来的内容末尾带 / 或 @ 不弹单子
  window.setTimeout(() => {
    const t = findTrigger(draft.value, caret.value);
    if (t && text.includes(draft.value.slice(t.at, caret.value))) muted.value = t.at;
  });
}

// ---------- 模型 ----------

const currentModel = computed(
  () => props.models.find((m) => m.key === model.value) ?? props.models[0],
);
const canThink = computed(() => currentModel.value?.deep_think !== false);
const thinkTip = computed(() => {
  if (!canThink.value) return '这个模型不支持深度思考';
  return deepThink.value
    ? '深度思考已开：想得更细，但更慢，也更费 AI 额度'
    : '深度思考已关：回答更快';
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
  put(text, text.length, tagsOf(text));
}

/** 接在已有内容后面（恢复粘贴的文字、把没发出去的话放回来） */
function appendText(text: string) {
  const head = draft.value.trim() ? `${draft.value.trimEnd()}\n` : '';
  put(head + text, head.length + text.length, [
    ...tags.value,
    ...tagsOf(text).map((t) => ({ ...t, at: t.at + head.length })),
  ]);
}

defineExpose({ focus, setText, appendText, pickTool, hasText: () => Boolean(draft.value.trim()) });
</script>

<template>
  <div class="composer" data-dock-avoid>
    <ApproverGap :session-id="sessionId" @fixed="emit('act', { type: 'refresh' })" />
    <div v-if="menuOpen || peopleOpen" class="composer__picker">
      <CapabilityMenu
        v-if="menuOpen"
        ref="menuRef"
        :groups="menuGroups"
        :query="trigger?.query ?? ''"
        :loading="menuState === 'loading'"
        :failed="menuState === 'failed'"
        @pick="pickItem"
        @retry="loadMenu"
      />
      <PeoplePicker v-else ref="peopleRef" :query="trigger?.query ?? ''" @pick="pickPerson" />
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
          @restore="(appendText(u.text ?? ''), emit('removeUpload', u.key))"
        />
      </div>

      <div v-if="attachments.length || uploads.length" class="composer__notice">
        {{ THIRD_PARTY_NOTICE }}
      </div>

      <div v-if="selectionLabel || toolChip || expertChip" class="composer__scope">
        <span
          v-if="expertChip"
          class="composer__tag"
          :title="
            expertChip.join
              ? '后面的修改会参考这位专家的行业经验'
              : 'AI 会按这位专家的行业经验来问和搭'
          "
        >
          <ElIcon :size="12"><UserFilled /></ElIcon>
          <span class="composer__tag-text"
            >{{ expertChip.join ? '已请来' : '已换成' }}「{{ expertChip.name }}」{{
              expertChip.join ? '一起参与' : ''
            }}</span
          >
          <button
            type="button"
            aria-label="不选这位专家了"
            :disabled="expertBusy"
            @click="undoExpert"
          >
            <ElIcon :size="12"><Close /></ElIcon>
          </button>
        </span>
        <span v-if="selectionLabel" class="composer__tag">
          <span class="composer__tag-text">针对 {{ selectionLabel }}</span>
          <button type="button" aria-label="取消选中" @click="emit('unselect')">
            <ElIcon :size="12"><Close /></ElIcon>
          </button>
        </span>
        <template v-if="toolChip">
          <span class="composer__tag">
            <ElIcon :size="12"><MagicStick /></ElIcon>
            <span class="composer__tag-text">挂上「{{ toolChip.tool.name }}」</span>
            <button type="button" aria-label="不挂了" @click="toolChip = null">
              <ElIcon :size="12"><Close /></ElIcon>
            </button>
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

      <div class="composer__text">
        <!-- 垫在输入框后面的一层：字是透明的，只给 @ 的人垫颜色 -->
        <div v-if="parts.length" ref="mirrorRef" class="composer__mirror" aria-hidden="true">
          <template v-for="(p, i) in parts" :key="i"
            ><mark v-if="p.person">{{ p.text }}</mark
            ><template v-else>{{ p.text }}</template></template
          >
          <br />
        </div>
        <ElInput
          ref="inputRef"
          :model-value="draft"
          type="textarea"
          resize="none"
          :autosize="{ minRows: 2, maxRows: 9 }"
          :placeholder="placeholder"
          aria-label="对话内容"
          @update:model-value="onText"
          @keydown="onKeydown"
          @focus="focused = true"
          @blur="focused = false"
        />
      </div>

      <NoSecret class="composer__safe" />

      <div class="composer__bar">
        <input ref="fileRef" type="file" multiple hidden :accept="accept" @change="onPick" />
        <ElTooltip
          :content="uploadTip"
          placement="top"
          :show-after="300"
          popper-class="jdy2-studio-tip"
        >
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

        <ElDropdown
          v-if="models.length > 1"
          trigger="click"
          placement="top-start"
          @command="(key: string) => (model = key)"
        >
          <button type="button" class="composer__btn" aria-label="选择模型">
            <span class="composer__model">{{
              currentModel?.key === 'auto' ? '自动选模型' : currentModel?.label
            }}</span>
            <ElIcon :size="12"><ArrowDown /></ElIcon>
          </button>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem v-for="m in models" :key="m.key" :command="m.key">
                <div class="composer__option">
                  <ElIcon
                    :size="14"
                    :style="{ visibility: m.key === currentModel?.key ? 'visible' : 'hidden' }"
                    ><Check
                  /></ElIcon>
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
          <button v-if="stoppable" type="button" class="composer__btn" @click="emit('stop')">
            停止生成
          </button>
          <ElTooltip :content="sendTip" placement="top-end" :show-after="300">
            <span>
              <button
                type="button"
                class="composer__send"
                aria-label="发送"
                :disabled="!sendable"
                @click="send"
              >
                <ElIcon :size="18"><Top /></ElIcon>
              </button>
            </span>
          </ElTooltip>
        </div>
      </div>
      <div class="composer__keytip">
        <span v-if="voiceState !== 'idle'" class="composer__voice" role="status">
          <ElIcon :size="14"><Microphone /></ElIcon>
          {{
            voiceState === 'starting'
              ? '正在打开麦克风…'
              : voiceState === 'listening'
                ? '正在听，请说话'
                : '正在转成文字…'
          }}
          <button v-if="voiceState === 'listening'" type="button" @click="voice.stop()">
            完成
          </button>
        </span>
        <span v-else class="composer__signs">
          <template v-if="!draft">输入</template>
          <button
            type="button"
            aria-label="看看能做什么"
            title="看看能做什么"
            @mousedown.prevent="typeSign('/')"
          >
            /
          </button>
          <template v-if="!draft">看看能做什么，输入</template>
          <button
            type="button"
            aria-label="找同事"
            title="找同事（只用来指定人，不会给对方发消息）"
            @mousedown.prevent="typeSign('@')"
          >
            @
          </button>
          <template v-if="!draft">找人</template>
        </span>
        <span>{{ sendKeyHint() }}</span>
      </div>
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
  flex-wrap: wrap; /* 窄了放不下就换行，不把发送按钮挤出框外 */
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
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 4px 12px;
  padding: 0 14px 8px;
}

.composer__text {
  position: relative;
}

/* 自己占一行，不挤下面的按钮 */
.composer .composer__safe {
  margin: 0;
  padding: 0 14px;
  color: var(--el-text-color-secondary);
}

.composer__mirror {
  position: absolute;
  inset: 0;
  padding: 10px 14px 4px;
  overflow: hidden;
  color: transparent;
  font-size: 14px;
  line-height: 1.6;
  white-space: pre-wrap;
  overflow-wrap: break-word;
  pointer-events: none;

  mark {
    border-radius: 4px;
    background: var(--el-color-primary-light-8);
    color: transparent;
  }
}

.composer__signs,
.composer__voice {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  color: var(--el-text-color-secondary);

  button {
    min-width: 24px;
    height: 22px;
    padding: 0 6px;
    border: 1px solid var(--el-border-color);
    border-radius: 6px;
    background: var(--el-bg-color);
    color: var(--el-text-color-regular);
    font: inherit;
    cursor: pointer;

    &:hover {
      border-color: var(--el-color-primary);
      color: var(--el-color-primary);
    }
  }
}

.composer__voice {
  color: var(--el-color-primary);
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
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: var(--el-bg-color-overlay);
  box-shadow: var(--el-box-shadow-light);
}

.composer button:focus-visible {
  outline: 2px solid var(--el-color-primary);
  outline-offset: 1px;
}
</style>
