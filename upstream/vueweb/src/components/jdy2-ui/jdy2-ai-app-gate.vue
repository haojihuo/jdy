<script setup lang="ts">
import { computed } from 'vue';
import { type AiAppNeed, useAiApps } from '@/jdy2/ai-app/access';

/**
 * R1 AI 应用权限的入口开关：有权限才渲染里面的按钮 / 菜单项（取不到权限时不渲染）。
 * 用在上游页面的模板补丁里（CUBE 系统设置的「AI生成系统」、栏目树的「新建自定义页面」），不用改上游的 <script>。
 *   <Jdy2AiAppGate need="studio"> … </Jdy2AiAppGate>
 */
defineOptions({ name: 'Jdy2AiAppGate' });

const props = defineProps<{ need: AiAppNeed }>();
const can = useAiApps();
const show = computed(() => can(props.need));
</script>

<template>
  <slot v-if="show" />
</template>
