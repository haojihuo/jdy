<script setup lang="ts">
import { ElIcon } from 'element-plus';
import type { SurveyQuestionType } from '@/service/api/survey';
import { QUESTION_GROUPS, QUESTION_TYPES } from '@/views/survey/shared/question-types';
import { DND_TYPE_MIME } from '../dnd';

/** 左栏：题型库。点击 → 插入到当前选中题之后；拖到画布 → 插到指定位置 */
const emit = defineEmits<{ (e: 'add', type: SurveyQuestionType): void }>();

function onDragStart(ev: DragEvent, type: SurveyQuestionType) {
  ev.dataTransfer?.setData(DND_TYPE_MIME, type);
  ev.dataTransfer?.setData('text/plain', type);
  if (ev.dataTransfer) ev.dataTransfer.effectAllowed = 'copy';
}
</script>

<template>
  <aside class="tp">
    <div class="tp__hint">点击添加，或拖到右侧指定位置</div>
    <section v-for="g in QUESTION_GROUPS" :key="g.key" class="tp__group">
      <h4 class="tp__group-title">{{ g.label }}</h4>
      <div class="tp__items">
        <button
          v-for="t in QUESTION_TYPES.filter((x) => x.group === g.key)"
          :key="t.type"
          type="button"
          class="tp__item"
          draggable="true"
          @click="emit('add', t.type)"
          @dragstart="onDragStart($event, t.type)"
        >
          <ElIcon class="tp__icon"><component :is="t.icon" /></ElIcon>
          <span>{{ t.label }}</span>
        </button>
      </div>
    </section>
  </aside>
</template>

<style scoped lang="scss">
.tp {
  height: 100%;
  overflow: auto;
  padding: 12px;
}
.tp__hint {
  margin-bottom: 10px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
.tp__group {
  margin-bottom: 14px;
}
.tp__group-title {
  margin: 0 0 6px;
  font-size: 12px;
  font-weight: 500;
  color: var(--el-text-color-secondary);
}
.tp__items {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 6px;
}
.tp__item {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 7px 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-bg-color);
  color: var(--el-text-color-regular);
  font-size: 12.5px;
  text-align: left;
  cursor: grab;
  transition: all 0.15s;

  &:hover {
    border-color: var(--el-color-primary-light-5);
    background: var(--el-color-primary-light-9);
    color: var(--el-color-primary);
  }
  &:active {
    cursor: grabbing;
  }
}
.tp__icon {
  flex-shrink: 0;
  font-size: 15px;
}
</style>
