<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElIcon } from 'element-plus';
import { Loading } from '@element-plus/icons-vue';
import { type MenuGroup, type MenuItem, filterMenu } from './mention-text';

/** 打「/」出来的菜单。条目全由服务端给，这里只管找、选、显示；键盘由输入框转过来。 */
defineOptions({ name: 'AiStudioCapabilityMenu' });

const props = defineProps<{
  groups: MenuGroup[];
  query: string;
  loading: boolean;
  failed: boolean;
}>();
const emit = defineEmits<{ pick: [item: MenuItem]; retry: [] }>();

const shown = computed(() => filterMenu(props.groups, props.query));
const flat = computed(() => shown.value.flatMap((g) => g.items));
const usable = computed(() => flat.value.filter((i) => i.enabled));
const activeId = ref('');
const root = ref<HTMLElement>();

watch(
  usable,
  (items) => {
    if (!items.some((i) => i.id === activeId.value)) activeId.value = items[0]?.id ?? '';
  },
  { immediate: true },
);
watch(
  () => props.query,
  () => {
    activeId.value = usable.value[0]?.id ?? '';
    root.value?.scrollTo({ top: 0 });
  },
);

function move(step: number) {
  const items = usable.value;
  if (!items.length) return;
  const at = items.findIndex((i) => i.id === activeId.value);
  activeId.value = items[(at + step + items.length) % items.length].id;
  nextTick(() => root.value?.querySelector('.is-active')?.scrollIntoView({ block: 'nearest' }));
}

/** @returns 有没有选中东西 */
function choose(): boolean {
  const item = usable.value.find((i) => i.id === activeId.value);
  if (item) emit('pick', item);
  return Boolean(item);
}

defineExpose({
  move,
  choose,
  empty: computed(() => !props.loading && !props.failed && !flat.value.length),
});
</script>

<template>
  <div ref="root" class="cap" role="listbox" aria-label="能做什么">
    <div v-if="loading && !groups.length" class="cap__state">
      <ElIcon class="is-loading" :size="14"><Loading /></ElIcon>
      正在看您能用什么…
    </div>
    <div v-else-if="failed" class="cap__state">
      没读出来。
      <button type="button" @mousedown.prevent="emit('retry')">再试一次</button>
    </div>
    <div v-else-if="!flat.length" class="cap__state">
      没有叫「{{ query }}」的功能，按 Esc 关掉就当普通文字
    </div>

    <section v-for="g in shown" :key="g.key">
      <header class="cap__head">
        <b>{{ g.title }}</b>
        <span v-if="g.hint">{{ g.hint }}</span>
      </header>
      <button
        v-for="i in g.items"
        :key="i.id"
        type="button"
        role="option"
        class="cap__item"
        :class="{ 'is-active': i.id === activeId, 'is-off': !i.enabled }"
        :aria-selected="i.id === activeId"
        :aria-disabled="!i.enabled"
        @mousedown.prevent="i.enabled && emit('pick', i)"
        @mousemove="i.enabled && (activeId = i.id)"
      >
        <span class="cap__title">{{ i.title }}</span>
        <span class="cap__desc">{{ i.enabled ? i.desc : i.reason }}</span>
        <span v-if="i.cost && i.enabled" class="cap__cost">{{ i.cost }}</span>
      </button>
    </section>
  </div>
</template>

<style scoped lang="scss">
.cap {
  max-height: min(360px, 50vh);
  padding: 4px;
  overflow-y: auto;
}

.cap__state {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 12px 10px;
  color: var(--el-text-color-secondary);
  font-size: 13px;

  button {
    padding: 0;
    border: 0;
    background: none;
    color: var(--el-color-primary);
    font: inherit;
    cursor: pointer;
  }
}

.cap__head {
  padding: 8px 10px 4px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.5;

  b {
    margin-right: 8px;
    color: var(--el-text-color-regular);
    font-weight: 600;
  }
}

.cap__item {
  display: flex;
  width: 100%;
  align-items: baseline;
  gap: 10px;
  padding: 7px 10px;
  border: 0;
  border-radius: 6px;
  background: none;
  color: var(--el-text-color-primary);
  font-size: 13px;
  line-height: 1.5;
  text-align: left;
  cursor: pointer;

  &.is-active {
    background: var(--el-fill-color-light);
  }

  &.is-off {
    color: var(--el-text-color-placeholder);
    cursor: not-allowed;
  }
}

.cap__title {
  flex-shrink: 0;
}

.cap__desc {
  min-width: 0;
  flex: 1;
  overflow: hidden;
  color: var(--el-text-color-secondary);
  text-overflow: ellipsis;
  white-space: nowrap;

  .is-off & {
    color: inherit;
    white-space: normal;
  }
}

.cap__cost {
  flex-shrink: 0;
  color: var(--el-color-warning-dark-2);
  font-size: 12px;
}
</style>
