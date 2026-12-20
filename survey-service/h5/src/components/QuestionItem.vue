<script setup lang="ts">
import type { Question, UploadedFile } from '../types';
import ChoiceControl from './controls/ChoiceControl.vue';
import ContactControl from './controls/ContactControl.vue';
import DateControl from './controls/DateControl.vue';
import FileControl from './controls/FileControl.vue';
import MatrixControl from './controls/MatrixControl.vue';
import NpsControl from './controls/NpsControl.vue';
import RatingControl from './controls/RatingControl.vue';
import SelectControl from './controls/SelectControl.vue';
import SliderControl from './controls/SliderControl.vue';
import SortControl from './controls/SortControl.vue';
import TextControl from './controls/TextControl.vue';
import BlankControl from './controls/BlankControl.vue';
import JudgeControl from './controls/JudgeControl.vue';
import NumberControl from './controls/NumberControl.vue';
import ScaleControl from './controls/ScaleControl.vue';
import SignatureControl from './controls/SignatureControl.vue';

/** 一道题：题号 + 标题 + 说明 + 对应控件 + 错误提示 */
defineProps<{
  q: Question;
  number: number | undefined;
  showNumber: boolean;
  modelValue: any;
  others: Record<string, string>;
  error: string | null;
  upload: ((questionId: string, file: File) => Promise<UploadedFile>) | null;
  maxFileMb: number;
  /** 考试模式下本题分值（0 / 不传则不显示） */
  score?: number;
}>();
const emit = defineEmits<{ (e: 'update:modelValue', v: any): void; (e: 'update:others', v: Record<string, string>): void }>();
</script>

<template>
  <section :id="`q-${q.id}`" class="qi" :class="[`qi--${q.type}`, { 'has-error': !!error }]">
    <template v-if="q.type === 'section'">
      <h3 v-if="q.title" class="qi__section-title">{{ q.title }}</h3>
      <p v-if="q.props?.content" class="qi__section-body">{{ q.props.content }}</p>
    </template>

    <template v-else>
      <header class="qi__head">
        <span v-if="showNumber && number" class="qi__num">{{ number }}</span>
        <h3 class="qi__title">
          {{ q.title }}
          <span v-if="q.required" class="qi__req" aria-label="必答">*</span>
        </h3>
        <span v-if="score" class="qi__score">{{ score }} 分</span>
      </header>
      <p v-if="q.description" class="qi__desc">{{ q.description }}</p>

      <div class="qi__body">
        <ChoiceControl v-if="q.type === 'radio' || q.type === 'checkbox'" :q="q" :model-value="modelValue" :others="others" @update:model-value="emit('update:modelValue', $event)" @update:others="emit('update:others', $event)" />
        <SelectControl v-else-if="q.type === 'select'" :q="q" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
        <TextControl v-else-if="q.type === 'text' || q.type === 'textarea'" :q="q" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
        <DateControl v-else-if="q.type === 'date'" :q="q" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
        <RatingControl v-else-if="q.type === 'rating'" :q="q" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
        <NpsControl v-else-if="q.type === 'nps'" :q="q" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
        <SliderControl v-else-if="q.type === 'slider'" :q="q" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
        <MatrixControl v-else-if="q.type === 'matrix_radio' || q.type === 'matrix_checkbox'" :q="q" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
        <SortControl v-else-if="q.type === 'sort'" :q="q" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
        <FileControl v-else-if="q.type === 'file'" :q="q" :model-value="modelValue" :upload="upload" :max-file-mb="maxFileMb" @update:model-value="emit('update:modelValue', $event)" />
        <ContactControl v-else-if="q.type === 'contact'" :q="q" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
        <JudgeControl v-else-if="q.type === 'judge'" :q="q" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
        <ScaleControl v-else-if="q.type === 'scale'" :q="q" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
        <NumberControl v-else-if="q.type === 'number'" :q="q" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
        <BlankControl v-else-if="q.type === 'blank'" :q="q" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" />
        <SignatureControl v-else-if="q.type === 'signature'" :q="q" :model-value="modelValue" :upload="upload" @update:model-value="emit('update:modelValue', $event)" />
      </div>

      <Transition name="err">
        <p v-if="error" class="qi__error">
          <svg viewBox="0 0 16 16" width="14" height="14"><circle cx="8" cy="8" r="7" fill="currentColor" /><path d="M8 4.5v4M8 11v.5" stroke="#fff" stroke-width="1.6" stroke-linecap="round" /></svg>
          {{ error }}
        </p>
      </Transition>
    </template>
  </section>
</template>

<style scoped>
.qi {
  scroll-margin-top: 72px;
}
.qi__head {
  display: flex;
  align-items: flex-start;
  gap: 8px;
}
.qi__num {
  display: flex;
  flex-shrink: 0;
  min-width: 24px;
  height: 24px;
  align-items: center;
  justify-content: center;
  margin-top: 1px;
  padding: 0 6px;
  border-radius: 7px;
  background: var(--c-soft);
  color: var(--c);
  font-size: 13px;
  font-weight: 700;
}
.qi__title {
  flex: 1;
  margin: 0;
  font-size: 16.5px;
  font-weight: 600;
  line-height: 1.5;
  word-break: break-word;
}
.qi__req {
  margin-left: 2px;
  color: var(--danger);
}
.qi__score {
  flex-shrink: 0;
  margin-top: 2px;
  padding: 1px 8px;
  border-radius: 999px;
  background: color-mix(in srgb, #f59e0b 14%, transparent);
  color: #b45309;
  font-size: 12px;
  font-weight: 600;
  line-height: 20px;
}
.qi__desc {
  margin: 6px 0 0 0;
  font-size: 13.5px;
  line-height: 1.55;
  color: var(--text-2);
  white-space: pre-wrap;
}
.qi__body {
  margin-top: 14px;
}
.qi__error {
  display: flex;
  align-items: center;
  gap: 5px;
  margin: 10px 0 0;
  font-size: 13px;
  color: var(--danger);
}
.has-error :deep(input),
.has-error :deep(textarea) {
  border-color: var(--danger);
}
.qi__section-title {
  margin: 0 0 6px;
  font-size: 17px;
  font-weight: 700;
}
.qi__section-body {
  margin: 0;
  font-size: 14.5px;
  line-height: 1.7;
  color: var(--text-2);
  white-space: pre-wrap;
}
.err-enter-active,
.err-leave-active {
  transition: opacity 0.15s, transform 0.15s;
}
.err-enter-from,
.err-leave-to {
  opacity: 0;
  transform: translateY(-4px);
}
</style>
