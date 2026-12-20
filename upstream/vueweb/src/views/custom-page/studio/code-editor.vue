<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { type PaintLanguage, paintLines } from './code-paint';

/**
 * 一个够用的代码编辑框：行号、上色、出错的行有标记、能跳到某一行、Tab 缩进、Ctrl+S 保存。
 * 平台里没有现成的代码编辑组件，也不为这一处引入很重的编辑器：输入就是一个 <textarea>，
 * 上色的那一层垫在它下面（字体、行高、内边距一模一样，输入框的字是透明的，只露出光标和选区）。
 */
defineOptions({ name: 'CustomPageCodeEditor' });

const props = withDefaults(
  defineProps<{
    modelValue: string;
    language?: PaintLanguage;
    readonly?: boolean;
    /** 有问题的行号（从 1 开始） */
    errorLines?: number[];
    label?: string;
  }>(),
  { language: 'vue', readonly: false, errorLines: () => [], label: '代码' },
);

const emit = defineEmits<{
  'update:modelValue': [value: string];
  save: [];
}>();

const LINE_HEIGHT = 20;
/** 太长的文件不上色（每次按键都要重切一遍），照样能改 */
const PAINT_MAX_CHARS = 200000;

const areaRef = ref<HTMLTextAreaElement | null>(null);
const paintRef = ref<HTMLElement | null>(null);
const gutterRef = ref<HTMLElement | null>(null);
const activeLine = ref(0);

const lineCount = computed(() => props.modelValue.split('\n').length);
const painted = computed(() =>
  props.modelValue.length <= PAINT_MAX_CHARS ? paintLines(props.modelValue, props.language) : null,
);
const numbers = computed(() => Array.from({ length: lineCount.value }, (_, i) => i + 1).join('\n'));
const errorMarks = computed(() => [...new Set(props.errorLines)].filter((n) => n >= 1 && n <= lineCount.value));
const gutterWidth = computed(() => `${Math.max(3, String(lineCount.value).length) * 8 + 28}px`);

function syncScroll() {
  const area = areaRef.value;
  if (!area) return;
  if (paintRef.value) {
    paintRef.value.scrollTop = area.scrollTop;
    paintRef.value.scrollLeft = area.scrollLeft;
  }
  if (gutterRef.value) gutterRef.value.scrollTop = area.scrollTop;
}

function trackCaret() {
  const area = areaRef.value;
  if (!area) return;
  activeLine.value = area.value.slice(0, area.selectionStart).split('\n').length;
}

function onInput(event: Event) {
  emit('update:modelValue', (event.target as HTMLTextAreaElement).value);
  trackCaret();
}

/** 在光标处换一段字，尽量走浏览器自己的输入（这样 Ctrl+Z 还能撤销） */
function replaceRange(range: [number, number], text: string, select: [number, number]) {
  const area = areaRef.value;
  if (!area) return;
  const [start, end] = range;
  area.setSelectionRange(start, end);
  let done = false;
  try {
    done = document.execCommand('insertText', false, text);
  } catch {
    done = false;
  }
  if (!done) {
    area.setRangeText(text, start, end, 'end');
    emit('update:modelValue', area.value);
  }
  area.setSelectionRange(select[0], select[1]);
}

function onKeydown(event: KeyboardEvent) {
  const area = areaRef.value;
  if (!area) return;
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
    event.preventDefault();
    if (!props.readonly) emit('save');
    return;
  }
  if (props.readonly) return;
  // Esc：把焦点让出去（Tab 在这里是缩进，键盘用户靠它离开编辑框）
  if (event.key === 'Escape') {
    area.blur();
    return;
  }
  const value = area.value;
  const start = area.selectionStart;
  const end = area.selectionEnd;

  if (event.key === 'Tab') {
    event.preventDefault();
    const lineStart = value.lastIndexOf('\n', start - 1) + 1;
    if (start === end && !event.shiftKey) {
      replaceRange([start, end], '  ', [start + 2, start + 2]);
      return;
    }
    // 选了几行：整体缩进 / 退回
    const block = value.slice(lineStart, end);
    const lines = block.split('\n');
    const next = lines.map((line) => (event.shiftKey ? line.replace(/^ {1,2}/, '') : `  ${line}`)).join('\n');
    const firstDelta = next.split('\n')[0].length - lines[0].length;
    replaceRange([lineStart, end], next, [Math.max(lineStart, start + firstDelta), lineStart + next.length]);
    return;
  }

  if (event.key === 'Enter' && !event.shiftKey && !event.ctrlKey && !event.metaKey && !event.isComposing) {
    // 换行时带上这一行的缩进
    const lineStart = value.lastIndexOf('\n', start - 1) + 1;
    const indent = /^[ \t]*/.exec(value.slice(lineStart, start))?.[0] ?? '';
    if (!indent) return;
    event.preventDefault();
    const at = start + 1 + indent.length;
    replaceRange([start, end], `\n${indent}`, [at, at]);
  }
}

/** 跳到第几行并选中它 */
async function goto(line: number, column = 1) {
  await nextTick();
  const area = areaRef.value;
  if (!area) return;
  const lines = area.value.split('\n');
  const target = Math.min(Math.max(1, line), lines.length);
  let offset = 0;
  for (let i = 0; i < target - 1; i += 1) offset += lines[i].length + 1;
  const from = offset + Math.min(Math.max(0, column - 1), lines[target - 1].length);
  area.focus({ preventScroll: true });
  area.setSelectionRange(from, offset + lines[target - 1].length);
  area.scrollTop = Math.max(0, (target - 1) * LINE_HEIGHT - area.clientHeight / 3);
  activeLine.value = target;
  syncScroll();
}

watch(
  () => props.modelValue,
  () => nextTick(syncScroll),
);

defineExpose({ goto });
</script>

<template>
  <div class="pg-code" :class="{ 'is-readonly': readonly, 'is-plain': !painted }" :style="{ '--pg-code-gutter': gutterWidth }">
    <div ref="gutterRef" class="pg-code__gutter" aria-hidden="true">
      <div class="pg-code__gutter-inner" :style="{ height: `${lineCount * LINE_HEIGHT + 60}px` }">
        <pre class="pg-code__numbers">{{ numbers }}</pre>
        <i
          v-if="activeLine > 0"
          class="pg-code__active"
          :style="{ top: `${(activeLine - 1) * LINE_HEIGHT + 12}px` }"
        />
        <i
          v-for="n in errorMarks"
          :key="n"
          class="pg-code__mark"
          :style="{ top: `${(n - 1) * LINE_HEIGHT + 12}px` }"
        />
      </div>
    </div>
    <div class="pg-code__stage">
      <!-- 这一段不能随手换行缩进：<pre> 里的空白会原样显示出来 -->
      <!-- prettier-ignore -->
      <pre v-if="painted" ref="paintRef" class="pg-code__paint" aria-hidden="true"><span v-for="(line, index) in painted" :key="index" v-memo="[line.key, errorMarks.includes(index + 1)]" class="pg-code__line" :class="{ 'is-error': errorMarks.includes(index + 1) }"><span v-for="(token, t) in line.tokens" :key="t" :class="token.kind ? `pg-code__${token.kind}` : undefined">{{ token.text }}</span>{{ '\n' }}</span></pre>
      <textarea
        ref="areaRef"
        class="pg-code__input"
        :value="modelValue"
        :readonly="readonly"
        :aria-label="label"
        spellcheck="false"
        autocapitalize="off"
        autocomplete="off"
        autocorrect="off"
        wrap="off"
        @input="onInput"
        @scroll="syncScroll"
        @keydown="onKeydown"
        @keyup="trackCaret"
        @click="trackCaret"
      />
    </div>
  </div>
</template>

<style lang="scss">
.pg-code {
  --pg-code-font: ui-monospace, 'SFMono-Regular', 'Cascadia Mono', Menlo, Consolas, 'Liberation Mono', monospace;

  position: relative;
  display: flex;
  flex: 1;
  min-width: 0;
  min-height: 0;
  overflow: hidden;
  font-family: var(--pg-code-font);
  font-size: 13px;
  line-height: 20px;
  background: #fff;

  &.is-readonly {
    background: #fafbfc;
  }
}

.pg-code__gutter {
  flex: none;
  width: var(--pg-code-gutter);
  overflow: hidden;
  color: #8a93a2;
  text-align: right;
  user-select: none;
  background: #f7f8fa;
  border-right: 1px solid #e3e7ee;
}

.pg-code__gutter-inner {
  position: relative;
}

.pg-code__numbers {
  position: relative;
  z-index: 1;
  margin: 0;
  padding: 12px 12px 12px 0;
  font: inherit;
  font-variant-numeric: tabular-nums;
  background: none;
}

.pg-code__active {
  position: absolute;
  right: 0;
  left: 0;
  height: 20px;
  background: #e9edf3;
}

.pg-code__mark {
  position: absolute;
  left: 8px;
  z-index: 2;
  width: 6px;
  height: 6px;
  margin-top: 7px;
  background: var(--el-color-danger);
  border-radius: 50%;
}

.pg-code__stage {
  position: relative;
  flex: 1;
  min-width: 0;
}

.pg-code__paint,
.pg-code__input {
  position: absolute;
  inset: 0;
  box-sizing: border-box;
  margin: 0;
  padding: 12px 16px;
  font: inherit;
  tab-size: 2;
  letter-spacing: 0;
  white-space: pre;
  border: 0;
}

.pg-code__paint {
  /* 输入框有滚动条、能滚到的地方比这一层多一条滚动条的宽度，右边和下面多垫一点才跟得上 */
  padding-right: 48px;
  padding-bottom: 48px;
  overflow: hidden;
  color: #1a2233;
  pointer-events: none;
  background: none;
}

.pg-code__line {
  display: block;
  min-width: max-content;

  &.is-error {
    background: var(--el-color-danger-light-9);
  }
}

.pg-code__input {
  width: 100%;
  height: 100%;
  overflow: auto;
  color: transparent;
  resize: none;
  background: transparent;
  outline: none;
  caret-color: #1a2233;
  scrollbar-color: #c5ccd6 transparent;
  scrollbar-width: thin;

  &::selection {
    color: transparent;
    background: var(--el-color-primary-light-7);
  }

  &:focus-visible {
    box-shadow: inset 0 0 0 2px var(--el-color-primary-light-5);
  }
}

.pg-code.is-plain .pg-code__input {
  color: #1a2233;
}

.pg-code__comment {
  color: #7d8796;
}

.pg-code__string {
  color: #17703d;
}

.pg-code__keyword,
.pg-code__tag {
  color: var(--el-color-primary-dark-2);
}

.pg-code__number,
.pg-code__attr {
  color: #8f5206;
}
</style>
