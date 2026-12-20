<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElDrawer, ElEmpty, ElIcon, ElTag, ElTooltip } from 'element-plus';
import { ArrowRight } from '@element-plus/icons-vue';
import type { AiStudioCompleteness, AiStudioMissingItem } from '@/service/api/ai-studio';

defineOptions({ name: 'AiStudioCompletenessBadge' });

const props = defineProps<{
  completeness: AiStudioCompleteness | null;
  busy: boolean;
}>();

const emit = defineEmits<{ (e: 'fill'): void }>();

const open = ref(false);

const score = computed(() => props.completeness?.score ?? 0);
const missing = computed(() => props.completeness?.missing ?? []);

/** 90 分是这套东西的及格线：客户拿去就能用，而不是还要自己补一半 */
const tagType = computed(() => {
  if (score.value >= 90) return 'success';
  return score.value >= 70 ? 'warning' : 'danger';
});

/**
 * 「缺 5 项」不说清缺的是什么，等于没说。
 *
 * 明细一直都在抽屉里，但这个标签和旁边「AI 托管」「安全生产专家」几个纯展示
 * 标签长得一模一样，没人会想到它能点。提示语直接把动作写出来。
 */
const tip = computed(() => {
  const total = props.completeness?.total ?? 0;
  const count = props.completeness?.missing_count ?? 0;

  return count
    ? `对照同行常见做法共比对 ${total} 项，点击查看缺的 ${count} 项`
    : `对照同行常见做法共比对 ${total} 项，一项不缺`;
});

const KIND_LABELS: Record<AiStudioMissingItem['kind'], string> = {
  module: '整个模块',
  form: '表单',
  field: '字段',
};

/** 模块缺得最狠，排最前面：补模块常常顺带把它底下的表单和字段一起补上 */
const sorted = computed(() => {
  const weight: Record<AiStudioMissingItem['kind'], number> = { module: 0, form: 1, field: 2 };
  return [...missing.value].sort((a, b) => weight[a.kind] - weight[b.kind]);
});
</script>

<template>
  <template v-if="completeness">
    <ElTooltip placement="bottom" :content="tip">
      <ElTag
        size="small"
        effect="plain"
        :type="tagType"
        class="cursor-pointer"
        @click="open = true"
      >
        完整度 {{ score }}%
        <template v-if="completeness.missing_count">
          · 缺 {{ completeness.missing_count }} 项
        </template>
        <ElIcon class="ml-0.5 align-middle"><ArrowRight /></ElIcon>
      </ElTag>
    </ElTooltip>

    <ElDrawer v-model="open" title="对照同行常见做法还差什么" size="420px">
      <ElEmpty
        v-if="!missing.length"
        :image-size="80"
        description="对照同行常见做法一项不缺，可以放心发布"
      />

      <template v-else>
        <p class="m-0 mb-3 text-13px text-[var(--el-text-color-secondary)] leading-relaxed">
          这些是同行常见做法里有、当前系统里没有的东西。它们不会挡住发布 ——
          用不到的直接忽略就行，但如果这套系统要拿去应付检查，建议补齐。
        </p>

        <ul class="m-0 mb-4 list-none p-0">
          <li
            v-for="item in sorted"
            :key="item.kind + item.key"
            class="mb-2 border-b border-[var(--el-border-color-lighter)] border-b-solid pb-2 text-13px last:border-b-0"
          >
            <div class="flex items-center gap-2">
              <ElTag size="small" effect="plain" type="info">{{ KIND_LABELS[item.kind] }}</ElTag>
              <span class="font-600">{{ item.label }}</span>
            </div>
            <div class="mt-1 text-12px text-[var(--el-text-color-secondary)] leading-relaxed">
              {{ item.reason }}
            </div>
          </li>
        </ul>

        <ElButton type="primary" :loading="busy" @click="emit('fill')">让专家补齐</ElButton>
        <span class="ml-2 text-12px text-[var(--el-text-color-secondary)]">
          补完会重跑一遍字段与审批流
        </span>
      </template>
    </ElDrawer>
  </template>
</template>
