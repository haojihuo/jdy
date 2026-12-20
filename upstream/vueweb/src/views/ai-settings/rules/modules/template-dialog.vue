<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElCheckbox, ElDialog, ElIcon, ElInput, ElMessage, ElTag } from 'element-plus';
import { Search } from '@element-plus/icons-vue';
import {
  type AiRuleTemplateItem,
  type AiRuleTemplatesView,
  createRulesBatch,
  fetchRuleTemplates,
  rulesErrorMessage,
} from '@/service/api/ai-rules';
import {
  ALL_GROUP,
  filterTemplates,
  remainingSlots,
  selectable,
  templateTabs,
  toggleAll,
  toggleCode,
} from './template-model';

/** 从模板添加规则：一条一张卡，可以多选，一次加进来 */
defineOptions({ name: 'AiRuleTemplateDialog' });

const props = defineProps<{
  modelValue: boolean;
  /** 企业最多能有几条规则、现在有几条 */
  limit: number;
  existing: number;
}>();

const emit = defineEmits<{
  (e: 'update:modelValue', v: boolean): void;
  (e: 'added'): void;
}>();

const view = ref<AiRuleTemplatesView>({ groups: [], items: [] });
const loading = ref(false);
const error = ref('');
const group = ref(ALL_GROUP);
const keyword = ref('');
const picked = ref<Set<string>>(new Set());
const saving = ref(false);

const tabs = computed(() => templateTabs(view.value));
const shown = computed(() => filterTemplates(view.value.items, group.value, keyword.value));
const canPick = computed(() => selectable(shown.value));
const pickedHere = computed(() => canPick.value.filter((code) => picked.value.has(code)).length);
const allHere = computed(() => canPick.value.length > 0 && pickedHere.value === canPick.value.length);

const slots = computed(() => remainingSlots(props.limit, props.existing));
const tooMany = computed(() => picked.value.size > slots.value);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    view.value = await fetchRuleTemplates();
  } catch (e) {
    error.value = rulesErrorMessage(e, '模板没读出来，请稍后再试');
  } finally {
    loading.value = false;
  }
}

// 每次打开都重新拉一次：「已添加」会变
watch(
  () => props.modelValue,
  (open) => {
    if (!open) return;
    picked.value = new Set();
    group.value = ALL_GROUP;
    keyword.value = '';
    load();
  },
  { immediate: true },
);

function toggle(t: AiRuleTemplateItem) {
  if (t.added || saving.value) return;
  picked.value = toggleCode(picked.value, t.code);
}

async function submit() {
  if (!picked.value.size || tooMany.value || saving.value) return;
  saving.value = true;
  try {
    const { created, skipped } = await createRulesBatch([...picked.value]);
    ElMessage.success(skipped ? `已添加 ${created} 条，${skipped} 条之前就有，跳过了` : `已添加 ${created} 条规则`);
    emit('added');
    emit('update:modelValue', false);
  } catch (e) {
    ElMessage.error(rulesErrorMessage(e, '没加上，请稍后再试'));
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog
    :model-value="modelValue"
    class="rule-tpl"
    title="从模板添加规则"
    width="min(1080px, 94vw)"
    top="6vh"
    append-to-body
    :close-on-click-modal="picked.size === 0"
    @update:model-value="(v: boolean) => emit('update:modelValue', v)"
  >
    <div class="rule-tpl__body">
      <nav class="rule-tpl__nav" aria-label="模板分类">
        <button
          v-for="t in tabs"
          :key="t.key"
          type="button"
          class="rule-tpl__tab"
          :class="{ 'is-active': t.key === group }"
          :aria-pressed="t.key === group"
          @click="group = t.key"
        >
          <span class="min-w-0 flex-1 truncate text-left">{{ t.label }}</span>
          <span class="rule-tpl__num">{{ t.count }}</span>
        </button>
      </nav>

      <div class="min-w-0 flex flex-1 flex-col">
        <div class="mb-3 flex flex-wrap items-center gap-3">
          <ElInput v-model="keyword" clearable class="!w-260px" placeholder="搜索规则，比如：审批、负责人">
            <template #prefix><ElIcon><Search /></ElIcon></template>
          </ElInput>
          <ElCheckbox
            :model-value="allHere"
            :indeterminate="pickedHere > 0 && !allHere"
            :disabled="!canPick.length || saving"
            @update:model-value="(v) => (picked = toggleAll(picked, canPick, Boolean(v)))"
          >
            全选{{ keyword.trim() ? '搜到的' : group === ALL_GROUP ? '' : '本类' }}
          </ElCheckbox>
        </div>

        <div v-loading="loading" class="rule-tpl__list">
          <div v-if="error" class="py-10 text-center text-14px">
            <p class="m-0 mb-3 text-[var(--el-color-danger)]">{{ error }}</p>
            <ElButton size="small" @click="load">再试一次</ElButton>
          </div>
          <p v-else-if="!loading && !shown.length" class="m-0 py-10 text-center text-14px text-[var(--el-text-color-secondary)]">
            没有找到合适的模板，可以关掉这里自己新建一条。
          </p>
          <div v-else class="rule-tpl__grid">
            <div
              v-for="t in shown"
              :key="t.code"
              role="checkbox"
              :tabindex="t.added ? -1 : 0"
              :aria-checked="t.added || picked.has(t.code)"
              :aria-disabled="t.added"
              class="rule-tpl__card"
              :class="{ 'is-picked': picked.has(t.code), 'is-added': t.added }"
              @click="toggle(t)"
              @keydown.enter.prevent="toggle(t)"
              @keydown.space.prevent="toggle(t)"
            >
              <div class="flex items-start gap-2">
                <span class="min-w-0 flex-1 text-14px font-600 leading-snug">{{ t.title }}</span>
                <span v-if="t.added" class="shrink-0 text-12px">已添加</span>
                <span v-else class="rule-tpl__box" aria-hidden="true" />
              </div>
              <p class="rule-tpl__content">{{ t.content }}</p>
              <ElTag class="self-start" size="small" effect="plain" :type="t.added ? 'info' : t.enforced ? 'success' : 'info'">
                {{ t.enforced ? '程序自动检查' : '提醒 AI 遵守' }}
              </ElTag>
            </div>
          </div>
        </div>
      </div>
    </div>

    <template #footer>
      <div class="flex items-center gap-3">
        <span class="text-13px" :class="tooMany ? 'text-[var(--el-color-danger)]' : 'text-[var(--el-text-color-secondary)]'">
          <template v-if="tooMany">已选 {{ picked.size }} 条，最多还能添加 {{ slots }} 条，请去掉几条</template>
          <template v-else>已选 {{ picked.size }} 条</template>
        </span>
        <ElButton v-if="picked.size" link type="primary" :disabled="saving" @click="picked = new Set()">清空</ElButton>
        <!-- 单独包一层：相邻按钮自带的左边距会把 ml-auto 冲掉 -->
        <div class="ml-auto flex shrink-0">
          <ElButton @click="emit('update:modelValue', false)">取消</ElButton>
          <ElButton type="primary" :loading="saving" :disabled="!picked.size || tooMany" @click="submit">添加到我的规则</ElButton>
        </div>
      </div>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.rule-tpl__body {
  display: flex;
  height: min(620px, 66vh);
  gap: 20px;
}

.rule-tpl__nav {
  display: flex;
  width: 148px;
  flex-shrink: 0;
  flex-direction: column;
  gap: 2px;
  overflow-y: auto;
}

.rule-tpl__tab {
  display: flex;
  min-height: 34px;
  flex-shrink: 0;
  align-items: center;
  gap: 6px;
  padding: 0 10px;
  font-size: 13px;
  color: var(--el-text-color-regular);
  cursor: pointer;
  border: none;
  border-radius: 6px;
  background: transparent;

  &:hover {
    background: var(--el-fill-color-light);
  }

  &:focus-visible {
    outline: 2px solid var(--el-color-primary-light-5);
    outline-offset: -2px;
  }

  &.is-active {
    font-weight: 600;
    color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
  }
}

.rule-tpl__num {
  font-size: 12px;
  font-weight: 400;
  color: var(--el-text-color-secondary);
}

.rule-tpl__list {
  min-height: 0;
  flex: 1;
  padding: 1px 4px 4px 1px;
  overflow-y: auto;
}

.rule-tpl__grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
  gap: 10px;
}

.rule-tpl__card {
  display: flex;
  min-height: 118px;
  flex-direction: column;
  padding: 12px;
  cursor: pointer;
  border: 1px solid var(--el-border-color);
  border-radius: 8px;
  background: var(--el-bg-color);

  &:hover {
    border-color: var(--el-color-primary-light-3);
  }

  &:focus-visible {
    outline: 2px solid var(--el-color-primary-light-5);
    outline-offset: 1px;
  }

  &.is-picked {
    border-color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
  }

  &.is-added {
    color: var(--el-text-color-secondary);
    cursor: default;
    border-color: var(--el-border-color-lighter);
    background: var(--el-fill-color-light);
  }
}

.rule-tpl__content {
  flex: 1;
  margin: 4px 0 8px;
  font-size: 13px;
  line-height: 1.55;
  color: var(--el-text-color-secondary);
}

.rule-tpl__box {
  position: relative;
  width: 16px;
  height: 16px;
  flex-shrink: 0;
  margin-top: 2px;
  border: 1px solid var(--el-border-color-dark);
  border-radius: 3px;
  background: var(--el-bg-color);

  .is-picked & {
    border-color: var(--el-color-primary);
    background: var(--el-color-primary);

    &::after {
      position: absolute;
      top: 1px;
      left: 5px;
      width: 4px;
      height: 8px;
      content: '';
      border: solid #fff;
      border-width: 0 2px 2px 0;
      transform: rotate(45deg);
    }
  }
}

@media (max-width: 720px) {
  .rule-tpl__body {
    flex-direction: column;
    gap: 10px;
  }

  .rule-tpl__nav {
    width: 100%;
    flex-direction: row;
    overflow: auto hidden;
  }
}
</style>
