<script setup lang="ts">
import { computed } from 'vue';
import type { Option, Question } from '../../types';

/** 单选 / 多选：大触控卡片；allowInput 选项选中后展开填写框 */
const props = defineProps<{ q: Question; modelValue: string | string[] | undefined; others: Record<string, string> }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: string | string[] | undefined): void; (e: 'update:others', v: Record<string, string>): void }>();

const multi = computed(() => props.q.type === 'checkbox');

const options = computed<Option[]>(() => {
  const list = props.q.options ?? [];
  if (!props.q.props?.randomize) return list;
  // 稳定随机：按 option id 哈希排序，刷新不乱跳
  return [...list].sort((a, b) => hash(a.id + props.q.id) - hash(b.id + props.q.id));
});

function hash(s: string) {
  let h = 0;
  for (let i = 0; i < s.length; i += 1) h = (h * 31 + s.charCodeAt(i)) | 0;
  return h;
}

function isChecked(id: string) {
  return multi.value ? Array.isArray(props.modelValue) && props.modelValue.includes(id) : props.modelValue === id;
}

function toggle(id: string) {
  if (multi.value) {
    const cur = Array.isArray(props.modelValue) ? [...props.modelValue] : [];
    const i = cur.indexOf(id);
    if (i >= 0) cur.splice(i, 1);
    else {
      const max = Number(props.q.props?.max ?? 0);
      if (max > 0 && cur.length >= max) return;
      cur.push(id);
    }
    emit('update:modelValue', cur);
  } else {
    emit('update:modelValue', props.modelValue === id ? undefined : id);
  }
}

function setOther(id: string, v: string) {
  emit('update:others', { ...props.others, [id]: v });
}

const hint = computed(() => {
  if (!multi.value) return '';
  const min = Number(props.q.props?.min ?? 0);
  const max = Number(props.q.props?.max ?? 0);
  if (min && max) return `请选择 ${min}～${max} 项`;
  if (min) return `至少选择 ${min} 项`;
  if (max) return `最多选择 ${max} 项`;
  return '可多选';
});
</script>

<template>
  <div class="choice">
    <div v-if="hint" class="choice__hint">{{ hint }}</div>
    <div v-for="o in options" :key="o.id" class="choice__item" :class="{ 'is-on': isChecked(o.id) }" role="button" @click="toggle(o.id)">
      <span class="choice__mark" :class="multi ? 'choice__mark--box' : 'choice__mark--dot'">
        <svg v-if="isChecked(o.id)" viewBox="0 0 16 16" width="12" height="12"><path d="M3 8.5l3 3 7-7" fill="none" stroke="#fff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" /></svg>
      </span>
      <div class="choice__body">
        <img v-if="o.image" :src="o.image" class="choice__img" alt="" />
        <span class="choice__label">{{ o.label }}</span>
        <input
          v-if="o.allowInput && isChecked(o.id)"
          class="choice__input"
          :value="others[o.id] ?? ''"
          placeholder="请填写"
          maxlength="500"
          @click.stop
          @input="setOther(o.id, ($event.target as HTMLInputElement).value)"
        />
      </div>
    </div>
  </div>
</template>

<style scoped>
.choice {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.choice__hint {
  margin-top: -4px;
  font-size: 12.5px;
  color: var(--text-3);
}
.choice__item {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  padding: 13px 14px;
  border: 1.5px solid var(--line);
  border-radius: var(--radius-sm);
  background: var(--card);
  transition: border-color 0.15s, background 0.15s, transform 0.1s;
  cursor: pointer;
  user-select: none;
}
.choice__item:active {
  transform: scale(0.99);
}
.choice__item.is-on {
  border-color: var(--c);
  background: var(--c-soft);
}
.choice__mark {
  display: flex;
  flex-shrink: 0;
  width: 22px;
  height: 22px;
  align-items: center;
  justify-content: center;
  margin-top: 1px;
  border: 2px solid var(--line-2);
  background: var(--card);
  transition: all 0.15s;
}
.choice__mark--dot {
  border-radius: 50%;
}
.choice__mark--box {
  border-radius: 6px;
}
.is-on .choice__mark {
  border-color: var(--c);
  background: var(--c);
}
.choice__body {
  flex: 1;
  min-width: 0;
}
.choice__label {
  display: block;
  font-size: 15.5px;
  line-height: 1.45;
  word-break: break-word;
}
.choice__img {
  display: block;
  max-width: 100%;
  max-height: 180px;
  margin-bottom: 8px;
  border-radius: 8px;
  object-fit: cover;
}
.choice__input {
  margin-top: 8px;
  padding: 9px 12px;
  font-size: 14.5px;
}
</style>
