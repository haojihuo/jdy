<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { ElIcon, ElInput } from 'element-plus';
import { EditPen } from '@element-plus/icons-vue';

/** 顶栏的系统名：点一下就能改。回车或点到别处保存，Esc 放弃 */
defineOptions({ name: 'AiStudioSystemTitle' });

const props = defineProps<{
  name: string;
  /** 还没起过名字 */
  untitled: boolean;
  readonly?: boolean;
  save: (name: string) => Promise<boolean>;
}>();

const MAX = 50;

const editing = ref(false);
const saving = ref(false);
const draft = ref('');
const input = ref<InstanceType<typeof ElInput>>();

const hint = computed(() => (props.untitled ? '点这里起个名字，不起的话 AI 会帮你起' : '点一下改名'));

async function begin() {
  if (props.readonly || editing.value) return;
  draft.value = props.untitled ? '' : props.name;
  editing.value = true;
  await nextTick();
  input.value?.focus();
  input.value?.select();
}

async function commit() {
  if (!editing.value || saving.value) return;
  const next = draft.value.trim().slice(0, MAX);
  // 清空等于不改：系统不能没有名字
  if (!next || next === props.name) {
    editing.value = false;
    return;
  }
  saving.value = true;
  const ok = await props.save(next).catch(() => false);
  saving.value = false;
  // 没存成就留在编辑态，他打的字还在
  if (ok) editing.value = false;
  else nextTick(() => input.value?.focus());
}

function onKeydown(e: Event | KeyboardEvent) {
  if (!(e instanceof KeyboardEvent)) return;
  if (e.key === 'Escape') {
    editing.value = false;
    return;
  }
  // 中文输入法选词时的回车不算
  if (e.key === 'Enter' && !e.isComposing && e.keyCode !== 229) {
    e.preventDefault();
    commit();
  }
}
</script>

<template>
  <ElInput
    v-if="editing"
    ref="input"
    v-model="draft"
    class="sys-title__input"
    size="default"
    :maxlength="MAX"
    :disabled="saving"
    placeholder="给系统起个名字"
    aria-label="系统名称"
    @blur="commit"
    @keydown="onKeydown"
  />
  <span v-else-if="readonly" class="sys-title__text max-w-280px truncate">{{ name }}</span>
  <button v-else type="button" class="sys-title" :title="hint" @click="begin">
    <span class="sys-title__text" :class="{ 'is-untitled': untitled }">{{ name }}</span>
    <ElIcon :size="14" class="sys-title__icon"><EditPen /></ElIcon>
    <span v-if="untitled" class="sys-title__tip">点这里起个名字</span>
  </button>
</template>

<style scoped lang="scss">
.sys-title {
  display: inline-flex;
  min-width: 0;
  align-items: center;
  gap: 6px;
  height: 32px;
  padding: 0 8px;
  color: var(--el-text-color-primary);
  cursor: pointer;
  border: none;
  border-radius: 6px;
  background: transparent;

  &:hover {
    background: var(--el-fill-color-light);
  }

  &:focus-visible {
    outline: 2px solid var(--el-color-primary-light-5);
  }
}

.sys-title__text {
  max-width: 280px;
  overflow: hidden;
  font-size: 16px;
  font-weight: 600;
  white-space: nowrap;
  text-overflow: ellipsis;

  &.is-untitled {
    color: var(--el-text-color-secondary);
  }
}

.sys-title__icon {
  flex-shrink: 0;
  color: var(--el-text-color-placeholder);
}

.sys-title__tip {
  flex-shrink: 0;
  font-size: 12px;
  color: var(--el-color-primary);
  white-space: nowrap;
}

.sys-title__input {
  width: 260px;
}

@media (max-width: 1100px) {
  .sys-title__text {
    max-width: 160px;
  }

  .sys-title__tip {
    display: none;
  }
}
</style>
