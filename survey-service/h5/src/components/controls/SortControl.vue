<script setup lang="ts">
import { computed } from 'vue';
import type { Question } from '../../types';

/**
 * 排序题：点选式排序（手机上比拖拽可靠）——
 * 上方「已排序」列表按点击顺序编号，可点 ↑↓ 微调或 × 撤回；下方「待选」区点一下加入末尾。
 * 值：rowId[]（全部项目排完才算有效，与后端一致）
 */
const props = defineProps<{ q: Question; modelValue: string[] | undefined }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: string[] | undefined): void }>();

const rows = computed(() => props.q.rows ?? []);
const picked = computed(() => props.modelValue ?? []);
const pickedRows = computed(() => picked.value.map((id) => rows.value.find((r) => r.id === id)).filter(Boolean) as { id: string; label: string }[]);
const rest = computed(() => rows.value.filter((r) => !picked.value.includes(r.id)));

function set(v: string[]) {
  emit('update:modelValue', v.length ? v : undefined);
}
function add(id: string) {
  set([...picked.value, id]);
}
function remove(i: number) {
  const v = [...picked.value];
  v.splice(i, 1);
  set(v);
}
function move(i: number, d: number) {
  const j = i + d;
  if (j < 0 || j >= picked.value.length) return;
  const v = [...picked.value];
  [v[i], v[j]] = [v[j], v[i]];
  set(v);
}
</script>

<template>
  <div class="sort">
    <div class="sort__hint">按重要程度依次点选，第 1 个最重要</div>
    <TransitionGroup name="sort" tag="ol" class="sort__picked">
      <li v-for="(r, i) in pickedRows" :key="r.id" class="sort__item is-picked">
        <span class="sort__num">{{ i + 1 }}</span>
        <span class="sort__label">{{ r.label }}</span>
        <button type="button" class="sort__btn" :disabled="i === 0" aria-label="上移" @click="move(i, -1)">↑</button>
        <button type="button" class="sort__btn" :disabled="i === pickedRows.length - 1" aria-label="下移" @click="move(i, 1)">↓</button>
        <button type="button" class="sort__btn sort__btn--x" aria-label="移除" @click="remove(i)">×</button>
      </li>
    </TransitionGroup>
    <div v-if="rest.length" class="sort__rest">
      <div v-if="pickedRows.length" class="sort__rest-title">待排序</div>
      <button v-for="r in rest" :key="r.id" type="button" class="sort__item" @click="add(r.id)">
        <span class="sort__num sort__num--empty">+</span>
        <span class="sort__label">{{ r.label }}</span>
      </button>
    </div>
    <div v-else class="sort__done">已全部排序 ✓</div>
  </div>
</template>

<style scoped>
.sort__hint {
  margin-bottom: 8px;
  font-size: 12.5px;
  color: var(--text-3);
}
.sort__picked {
  margin: 0;
  padding: 0;
  list-style: none;
}
.sort__item {
  display: flex;
  width: 100%;
  align-items: center;
  gap: 10px;
  margin-bottom: 8px;
  padding: 10px 12px;
  border: 1.5px solid var(--line);
  border-radius: var(--radius-sm);
  background: var(--card);
  text-align: left;
  font-size: 15px;
}
.sort__item.is-picked {
  border-color: var(--c);
  background: var(--c-soft);
}
.sort__num {
  display: flex;
  flex-shrink: 0;
  width: 26px;
  height: 26px;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  background: var(--c);
  color: #fff;
  font-size: 13px;
  font-weight: 700;
}
.sort__num--empty {
  background: var(--line);
  color: var(--text-2);
}
.sort__label {
  flex: 1;
}
.sort__btn {
  display: flex;
  width: 30px;
  height: 30px;
  align-items: center;
  justify-content: center;
  border-radius: 8px;
  background: var(--card);
  color: var(--text-2);
  font-size: 15px;
}
.sort__btn:disabled {
  opacity: 0.3;
}
.sort__btn--x {
  color: var(--danger);
}
.sort__rest-title {
  margin: 10px 0 6px;
  font-size: 12.5px;
  color: var(--text-3);
}
.sort__done {
  margin-top: 2px;
  font-size: 13px;
  color: var(--success);
}
.sort-move {
  transition: transform 0.2s;
}
</style>
