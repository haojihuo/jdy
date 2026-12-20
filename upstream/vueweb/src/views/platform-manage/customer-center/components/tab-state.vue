<script setup lang="ts">
import { ElAlert, ElButton, ElEmpty } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { serviceName } from '../customer-center-utils';

/**
 * 页签外壳：加载中 / 「暂不可用」降级 / 部分数据源失败提示 / 正常内容（默认插槽）。
 * 一个页签不可用不影响其他页签（custops 扇出单服务超时 2s）。
 */
defineOptions({ name: 'CustomerCenterTabState' });

defineProps<{
  loading: boolean;
  loaded: boolean;
  reason: string | null;
  failed?: string[];
  fetchedAt?: string | null;
}>();

const emit = defineEmits<{ retry: [] }>();

function sourceName(s: string) {
  return serviceName(s);
}
</script>

<template>
  <div v-loading="loading" class="cc-tab-state">
    <template v-if="loaded && reason">
      <ElEmpty class="cc-tab-unavailable" :image-size="80">
        <template #description>
          <div class="cc-unavailable-title">暂不可用</div>
          <div class="cc-unavailable-reason">{{ reason }}</div>
        </template>
        <ElButton :icon="Refresh" @click="emit('retry')">重试</ElButton>
      </ElEmpty>
    </template>
    <template v-else-if="loaded">
      <ElAlert
        v-if="failed && failed.length"
        type="warning"
        show-icon
        :closable="false"
        class="mb-12px"
        :title="`部分数据暂不可用：${failed.map(sourceName).join('、')}（对应区块显示「暂不可用」，其他照常）`"
      />
      <slot />
      <div v-if="fetchedAt" class="cc-fetched-at">数据时间 {{ fetchedAt }}</div>
    </template>
    <div v-else class="cc-tab-placeholder" />
  </div>
</template>

<style scoped lang="scss">
.cc-tab-state {
  min-height: 160px;
}

.cc-tab-placeholder {
  height: 160px;
}

.cc-unavailable-title {
  font-size: 15px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.cc-unavailable-reason {
  margin-top: 4px;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.cc-fetched-at {
  margin-top: 10px;
  text-align: right;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
</style>
