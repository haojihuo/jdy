<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { searchPeople } from '@/service/api/ai-composer';
import type { Person } from './mention-text';

/** 打「@」出来的同事列表。边打边到服务端找，一次只取几位；看不看得到由组织权限决定。 */
defineOptions({ name: 'AiStudioPeoplePicker' });

const props = defineProps<{ query: string }>();
const emit = defineEmits<{ pick: [person: Person] }>();

const items = ref<Person[]>([]);
const more = ref(false);
const state = ref<'loading' | 'ready' | 'failed'>('loading');
const index = ref(0);
const root = ref<HTMLElement>();
let timer: number | undefined;
let running: AbortController | null = null;

async function load() {
  running?.abort();
  const mine = new AbortController();
  running = mine;
  try {
    const r = await searchPeople(props.query, mine.signal);
    if (mine !== running) return;
    items.value = r.items;
    more.value = r.more;
    index.value = 0;
    state.value = 'ready';
  } catch {
    if (mine !== running || mine.signal.aborted) return;
    items.value = [];
    state.value = 'failed';
  }
}
watch(
  () => props.query,
  (_, before) => {
    window.clearTimeout(timer);
    // 旧结果先留在屏幕上，但不能再被回车选中
    state.value = 'loading';
    timer = window.setTimeout(load, before === undefined ? 0 : 180);
  },
  { immediate: true },
);
onBeforeUnmount(() => {
  window.clearTimeout(timer);
  running?.abort();
});

function move(step: number) {
  if (!items.value.length) return;
  index.value = (index.value + step + items.value.length) % items.value.length;
  nextTick(() => root.value?.querySelector('.is-active')?.scrollIntoView({ block: 'nearest' }));
}

function choose(): boolean {
  const p = state.value === 'ready' ? items.value[index.value] : undefined;
  if (p) emit('pick', p);
  return Boolean(p) || state.value === 'loading';
}

defineExpose({
  move,
  choose,
  empty: computed(() => state.value === 'ready' && !items.value.length),
});
</script>

<template>
  <div ref="root" class="people" role="listbox" aria-label="选同事">
    <div class="people__tip">选中的人会写进审批流，系统不会因此给对方发消息</div>
    <button
      v-for="(p, i) in items"
      :key="p.iam_user_id"
      type="button"
      role="option"
      class="people__item"
      :class="{ 'is-active': i === index && state === 'ready' }"
      :aria-selected="i === index"
      @mousedown.prevent="emit('pick', p)"
      @mousemove="index = i"
    >
      <span class="people__face">{{ p.name.slice(-1) }}</span>
      <span>{{ p.name }}</span>
      <span class="people__dept"
        >{{ p.department || '没有部门'
        }}{{ p.label.split('·').length > 2 ? ` · ${p.label.split('·').pop()}` : '' }}</span
      >
    </button>
    <div v-if="state === 'loading' && !items.length" class="people__state">正在找…</div>
    <div v-else-if="state === 'failed'" class="people__state">暂时查不到同事，请稍后再试</div>
    <div v-else-if="state === 'ready' && !items.length" class="people__state">
      没有找到「{{ query }}」，可能不在本企业或已停用
    </div>
    <div v-else-if="more && state === 'ready'" class="people__state">
      还有更多，再打几个字缩小范围
    </div>
  </div>
</template>

<style scoped lang="scss">
.people {
  max-height: min(320px, 50vh);
  padding: 4px;
  overflow-y: auto;
}

.people__tip,
.people__state {
  padding: 6px 10px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.people__item {
  display: flex;
  width: 100%;
  align-items: center;
  gap: 8px;
  padding: 6px 10px;
  border: 0;
  border-radius: 6px;
  background: none;
  color: var(--el-text-color-primary);
  font-size: 13px;
  text-align: left;
  cursor: pointer;

  &.is-active {
    background: var(--el-fill-color-light);
  }
}

.people__face {
  display: flex;
  width: 24px;
  height: 24px;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
  font-size: 12px;
}

.people__dept {
  min-width: 0;
  overflow: hidden;
  color: var(--el-text-color-secondary);
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
