<script setup lang="ts">
import { computed } from 'vue';
import { ElTag } from 'element-plus';
import { INSTANCE_STATUS, RUN_STATUS } from '@/service/api/partner-flow';

/**
 * 申请实例 / 节点运行的状态标签。
 * J 包 components/partner/** 的状态标签管的是伙伴身份状态（契约 Z14），流程实例状态是 P2 §4.2 另一套，所以 C 包自留这个小组件。
 */
defineOptions({ name: 'PartnerFlowStatusTag' });

const props = defineProps<{ status: string | null | undefined; kind?: 'instance' | 'run' }>();

const meta = computed(() => {
  const s = String(props.status ?? '');
  const map = (props.kind === 'run' ? RUN_STATUS : INSTANCE_STATUS) as Record<string, { label: string; type: 'primary' | 'success' | 'warning' | 'info' | 'danger' }>;
  return map[s] ?? { label: s || '-', type: 'info' as const };
});
</script>

<template>
  <ElTag size="small" :type="meta.type" effect="light">{{ meta.label }}</ElTag>
</template>
