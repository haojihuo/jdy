<script setup lang="ts">
import { computed } from 'vue';
import { ElTag, ElTooltip } from 'element-plus';
import { flagMeta, statusMeta } from './delegation-dict';

/** 委托单状态 + 标记（逾期、首次进入超时、冲突风险） */
defineOptions({ name: 'DelegationStatusTag' });

const props = withDefaults(defineProps<{ status: string; flags?: string[] }>(), { flags: () => [] });

const meta = computed(() => statusMeta(props.status));
const flags = computed(() => (props.flags ?? []).map((f) => ({ key: f, ...flagMeta(f) })));
</script>

<template>
  <span class="inline-flex flex-wrap items-center gap-4px">
    <ElTooltip :disabled="!meta.desc" :content="meta.desc" placement="top">
      <ElTag :type="meta.type" size="small" effect="light" round>{{ meta.label }}</ElTag>
    </ElTooltip>
    <ElTooltip v-for="f in flags" :key="f.key" :disabled="!f.desc" :content="f.desc" placement="top">
      <ElTag :type="f.type" size="small" effect="plain" round>{{ f.label }}</ElTag>
    </ElTooltip>
  </span>
</template>
