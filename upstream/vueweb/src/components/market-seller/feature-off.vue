<script setup lang="ts">
import { ElButton, ElResult } from 'element-plus';

/**
 * 功能开关关闭（FEATURE_DISABLED）或后端接口还没就绪（NOT_READY）时的占位。
 * 契约 §0.2：开关关闭时读接口照常、写接口 403；菜单由 menu-context 隐藏，但直接输地址进来要给一句人话。
 */
defineOptions({ name: 'SellerFeatureOff' });

withDefaults(defineProps<{ feature?: string; notReady?: boolean; desc?: string }>(), { feature: '该功能', notReady: false, desc: '' });
const emit = defineEmits<{ retry: [] }>();
</script>

<template>
  <ElResult :icon="notReady ? 'info' : 'warning'" :title="notReady ? `${feature}准备中` : `${feature}暂未开放`">
    <template #sub-title>
      <p class="feature-off__desc">
        {{ desc || (notReady ? '后端接口还在联调，上线后这里会自动可用。' : '平台会按计划逐步开放市场功能，开放后会通知你。') }}
      </p>
    </template>
    <template #extra>
      <ElButton @click="emit('retry')">重新加载</ElButton>
    </template>
  </ElResult>
</template>

<style scoped lang="scss">
.feature-off__desc {
  margin: 0;
  color: var(--el-text-color-secondary);
}
</style>
