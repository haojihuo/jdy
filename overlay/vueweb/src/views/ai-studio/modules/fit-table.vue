<script setup lang="ts">
import { ref } from 'vue';
import { ElButton, ElInput, ElMessage, ElOption, ElPopover, ElSelect, ElTag, ElTooltip } from 'element-plus';
import { type AiFitItem, type AiFitSolution, type AiFitView, overrideFitItem, rulesErrorMessage } from '@/service/api/ai-rules';

/**
 * 能力匹配表（契约 17 · A8，AG2）：需求点 / 方案 / 理由 / 把握。每一行可以改判；
 * 改成「自定义页面」会多出一份需求书（在自定义页面卡片里），改走会删掉还没建到系统里的那份。
 */
defineOptions({ name: 'AiStudioFitTable' });

const props = defineProps<{
  sessionId: number;
  fit: AiFitView;
  readonly?: boolean;
}>();

const emit = defineEmits<{ (e: 'changed', view: AiFitView): void }>();

const editing = ref('');
const draft = ref<{ solution: AiFitSolution; reason: string; page_name: string }>({ solution: 'form', reason: '', page_name: '' });
const saving = ref(false);

function tagType(s: AiFitSolution) {
  if (s === 'custom_page') return 'warning';
  if (s === 'unsupported') return 'danger';
  return 'success';
}

function confidence(c: number) {
  return `${Math.round(c * 100)}%`;
}

function open(item: AiFitItem) {
  editing.value = item.point_key;
  draft.value = { solution: item.solution, reason: item.override_reason ?? '', page_name: item.page?.name ?? '' };
}

async function save(item: AiFitItem) {
  saving.value = true;
  try {
    const view = await overrideFitItem(props.sessionId, item.point_key, {
      solution: draft.value.solution,
      reason: draft.value.reason || null,
      page_name: draft.value.solution === 'custom_page' ? draft.value.page_name || null : null,
    });
    editing.value = '';
    emit('changed', view);
    ElMessage.success('已改判');
  } catch (e) {
    ElMessage.error(rulesErrorMessage(e, '改判失败'));
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <div class="ai-fit-table">
    <div v-if="fit.summary" class="mb-2 text-12px text-[var(--el-text-color-secondary)] leading-relaxed">{{ fit.summary }}</div>
    <div
      v-for="item in fit.items"
      :key="item.point_key"
      class="ai-fit-table__row flex items-start gap-2 py-1.5 text-12px"
    >
      <div class="min-w-0 flex-1">
        <div class="text-13px leading-snug">{{ item.point }}</div>
        <div class="mt-0.5 text-[var(--el-text-color-secondary)] leading-snug">{{ item.reason }}</div>
        <div v-if="item.overridden" class="mt-0.5 text-[var(--el-color-warning)]">
          人工改判（原判：{{ fit.solutions.find(s => s.value === item.original_solution)?.label ?? item.original_solution }}）
        </div>
      </div>
      <div class="shrink-0 text-right">
        <ElPopover
          :visible="editing === item.point_key"
          placement="left"
          :width="260"
          trigger="click"
        >
          <template #reference>
            <ElTag
              :type="tagType(item.solution)"
              size="small"
              :class="{ 'cursor-pointer': !readonly }"
              @click="!readonly && open(item)"
            >
              {{ item.solution_label }}
            </ElTag>
          </template>
          <div class="flex flex-col gap-2">
            <ElSelect v-model="draft.solution" size="small">
              <ElOption v-for="s in fit.solutions" :key="s.value" :label="s.label" :value="s.value" />
            </ElSelect>
            <ElInput
              v-if="draft.solution === 'custom_page'"
              v-model="draft.page_name"
              size="small"
              maxlength="30"
              placeholder="页面名称（菜单上显示）"
            />
            <ElInput v-model="draft.reason" size="small" maxlength="200" placeholder="改判理由（可不填）" />
            <div class="flex justify-end gap-1">
              <ElButton size="small" @click="editing = ''">取消</ElButton>
              <ElButton size="small" type="primary" :loading="saving" @click="save(item)">确定</ElButton>
            </div>
          </div>
        </ElPopover>
        <ElTooltip content="模型对这条判断的把握" placement="left">
          <div class="mt-0.5 text-11px text-[var(--el-text-color-secondary)]">{{ confidence(item.confidence) }}</div>
        </ElTooltip>
      </div>
    </div>
  </div>
</template>

<style scoped>
.ai-fit-table__row + .ai-fit-table__row {
  border-top: 1px dashed var(--el-border-color-lighter);
}
</style>
