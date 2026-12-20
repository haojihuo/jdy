<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElIcon } from 'element-plus';
import { Plus } from '@element-plus/icons-vue';
import type { SurveyQuestionType } from '@/service/api/survey';
import { QUESTION_TYPES, questionNumbers } from '@/views/survey/shared/question-types';
import type { EditorApi } from '../composables/use-editor';
import { DND_MOVE_MIME, DND_TYPE_MIME } from '../dnd';
import QuestionCard from './question-card.vue';

/** 中栏画布：问卷头（标题 / 描述可编辑）+ 题目列表（拖拽排序、从题型库拖入）+ 结束页卡 */
const props = defineProps<{ editor: EditorApi; headerSelected: boolean; endingSelected: boolean }>();
const emit = defineEmits<{ (e: 'select-header'): void; (e: 'select-ending'): void }>();

const { schema } = props.editor;
const numbers = computed(() => questionNumbers(schema.questions));
const validTypes = new Set(QUESTION_TYPES.map((t) => t.type));

// ---------- 拖拽 ----------
const dropIndex = ref<number | null>(null);
const dragging = ref<string | null>(null);
/** 只有按住把手的卡片才 draggable，否则标题里选文字会触发拖拽 */
const armed = ref<string | null>(null);

function onCardDragStart(ev: DragEvent, id: string) {
  if (armed.value !== id) {
    ev.preventDefault();
    return;
  }
  dragging.value = id;
  ev.dataTransfer?.setData(DND_MOVE_MIME, id);
  if (ev.dataTransfer) ev.dataTransfer.effectAllowed = 'move';
}
function onCardDragEnd() {
  dragging.value = null;
  dropIndex.value = null;
  armed.value = null;
}
function disarm() {
  armed.value = null;
}

function hasPayload(ev: DragEvent) {
  const types = ev.dataTransfer?.types ?? [];
  return types.includes(DND_TYPE_MIME) || types.includes(DND_MOVE_MIME);
}

/** 根据鼠标在卡片上下半区决定插入位置 */
function onDragOver(ev: DragEvent, index: number) {
  if (!hasPayload(ev)) return;
  ev.preventDefault();
  const rect = (ev.currentTarget as HTMLElement).getBoundingClientRect();
  const below = ev.clientY > rect.top + rect.height / 2;
  dropIndex.value = below ? index + 1 : index;
  if (ev.dataTransfer) ev.dataTransfer.dropEffect = ev.dataTransfer.types.includes(DND_MOVE_MIME) ? 'move' : 'copy';
}
function onListDragOver(ev: DragEvent) {
  if (!hasPayload(ev)) return;
  ev.preventDefault();
  if (dropIndex.value === null) dropIndex.value = schema.questions.length;
}
function onDrop(ev: DragEvent) {
  if (!hasPayload(ev)) return;
  ev.preventDefault();
  const to = dropIndex.value ?? schema.questions.length;
  const moveId = ev.dataTransfer?.getData(DND_MOVE_MIME);
  const type = ev.dataTransfer?.getData(DND_TYPE_MIME) as SurveyQuestionType | '';
  if (moveId) {
    const from = schema.questions.findIndex((q) => q.id === moveId);
    if (from >= 0) props.editor.moveQuestion(from, to);
  } else if (type && validTypes.has(type)) {
    props.editor.addQuestion(type, to);
  }
  dropIndex.value = null;
  dragging.value = null;
}
function onDragLeave(ev: DragEvent) {
  const el = ev.currentTarget as HTMLElement;
  if (!el.contains(ev.relatedTarget as Node | null)) dropIndex.value = null;
}

function hasLogic(id: string) {
  const q = schema.questions.find((x) => x.id === id);
  return Boolean(q && (q.logic.show || q.logic.jumps.length));
}

function editHeader(field: 'title' | 'description', ev: Event) {
  schema[field] = (ev.target as HTMLElement).innerText.trim();
}
</script>

<template>
  <div class="cv" :style="{ '--c': schema.theme.color }">
    <div class="cv__paper" :class="`cv__paper--${schema.theme.layout}`">
      <!-- 问卷头 -->
      <header class="cv__head" :class="{ 'is-selected': headerSelected }" @mousedown="emit('select-header')">
        <div v-if="schema.cover" class="cv__cover" :style="{ backgroundImage: `url(${schema.cover})` }" />
        <h1
          class="cv__title"
          :class="{ 'is-empty': !schema.title }"
          contenteditable="true"
          spellcheck="false"
          data-placeholder="问卷标题"
          @blur="editHeader('title', $event)"
          @keydown.enter.prevent="($event.target as HTMLElement).blur()"
          v-text="schema.title"
        />
        <p
          class="cv__desc"
          :class="{ 'is-empty': !schema.description }"
          contenteditable="true"
          spellcheck="false"
          data-placeholder="点击添加问卷说明（调查目的、填写须知等）"
          @blur="editHeader('description', $event)"
          v-text="schema.description"
        />
      </header>

      <!-- 题目列表 -->
      <div class="cv__list" @dragover="onListDragOver" @drop="onDrop" @dragleave="onDragLeave">
        <div v-if="!schema.questions.length" class="cv__empty" :class="{ 'is-over': dropIndex !== null }">
          <ElIcon class="text-28px mb-6px"><Plus /></ElIcon>
          <p>从左侧题型库点击或拖入题目</p>
        </div>

        <template v-for="(q, i) in schema.questions" :key="q.id">
          <div v-if="dropIndex === i" class="cv__drop-line" />
          <div
            class="cv__item"
            :class="{ 'is-dragging': dragging === q.id }"
            :draggable="armed === q.id"
            @dragstart="onCardDragStart($event, q.id)"
            @dragend="onCardDragEnd"
            @dragover="onDragOver($event, i)"
            @mouseup="disarm"
          >
            <QuestionCard
              :q="q"
              :number="numbers.get(q.id)"
              :selected="editor.selectedId.value === q.id"
              :show-number="schema.theme.showNumber"
              :color="schema.theme.color"
              :is-first="i === 0"
              :is-last="i === schema.questions.length - 1"
              :has-logic="hasLogic(q.id)"
              :exam="Boolean(schema.exam?.enabled)"
              @select="editor.selectedId.value = q.id"
              @remove="editor.removeQuestion(q.id)"
              @duplicate="editor.duplicateQuestion(q.id)"
              @move="editor.moveBy(q.id, $event)"
              @update:title="q.title = $event"
              @grip="armed = q.id"
            />
          </div>
        </template>
        <div v-if="dropIndex === schema.questions.length && schema.questions.length" class="cv__drop-line" />
      </div>

      <!-- 结束页 -->
      <footer class="cv__ending" :class="{ 'is-selected': endingSelected }" @mousedown="emit('select-ending')">
        <div class="cv__ending-tag">结束页</div>
        <div class="cv__ending-msg">{{ schema.ending.message || '（结束语）' }}</div>
        <div v-if="schema.ending.redirectUrl" class="cv__ending-redirect">{{ schema.ending.redirectSeconds }} 秒后跳转：{{ schema.ending.redirectUrl }}</div>
      </footer>
    </div>
  </div>
</template>

<style scoped lang="scss">
.cv {
  height: 100%;
  overflow: auto;
  padding: 20px 24px 80px;
  background: var(--el-fill-color-light);
}
.cv__paper {
  max-width: 760px;
  margin: 0 auto;

  &--flat {
    padding: 0 20px 20px;
    border-radius: 14px;
    background: var(--el-bg-color);

    :deep(.qc) {
      border-radius: 0;
      box-shadow: none;
      border-top: 1px solid var(--el-border-color-lighter);
    }
  }
}
.cv__head {
  padding: 18px 20px 14px;
  margin-bottom: 14px;
  border: 1px solid transparent;
  border-radius: 14px;
  border-top: 6px solid var(--c);
  background: var(--el-bg-color);
  box-shadow: 0 1px 2px rgb(15 23 42 / 4%);
  cursor: pointer;

  &.is-selected {
    border-color: var(--c);
  }
}
.cv__cover {
  height: 140px;
  margin: -18px -20px 14px;
  border-radius: 8px 8px 0 0;
  background-position: center;
  background-size: cover;
}
.cv__title {
  margin: 0 0 6px;
  outline: none;
  font-size: 22px;
  font-weight: 700;
  line-height: 1.4;
}
.cv__desc {
  margin: 0;
  outline: none;
  font-size: 13.5px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
  white-space: pre-wrap;
}
.cv__title.is-empty::before,
.cv__desc.is-empty::before {
  content: attr(data-placeholder);
  color: var(--el-text-color-placeholder);
  font-weight: 400;
}
.cv__list {
  display: flex;
  flex-direction: column;
  gap: 10px;
  min-height: 80px;
}
.cv__item {
  &.is-dragging {
    opacity: 0.4;
  }
}
.cv__empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 40px 0;
  border: 2px dashed var(--el-border-color);
  border-radius: 12px;
  color: var(--el-text-color-placeholder);
  font-size: 13px;

  p {
    margin: 0;
  }
  &.is-over {
    border-color: var(--c);
    background: var(--el-color-primary-light-9);
  }
}
.cv__drop-line {
  height: 3px;
  margin: -4px 8px;
  border-radius: 999px;
  background: var(--c);
}
.cv__ending {
  position: relative;
  margin-top: 18px;
  padding: 18px 20px;
  border: 1px dashed var(--el-border-color);
  border-radius: 14px;
  background: var(--el-bg-color);
  text-align: center;
  cursor: pointer;

  &.is-selected {
    border-color: var(--c);
    border-style: solid;
  }
}
.cv__ending-tag {
  position: absolute;
  top: -10px;
  left: 16px;
  padding: 1px 8px;
  border-radius: 999px;
  background: var(--el-fill-color);
  font-size: 11px;
  color: var(--el-text-color-secondary);
}
.cv__ending-msg {
  font-size: 15px;
  font-weight: 500;
}
.cv__ending-redirect {
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
