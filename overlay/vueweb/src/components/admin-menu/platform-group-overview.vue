<script setup lang="ts">
import { computed } from 'vue';
import { ElCard, ElEmpty } from 'element-plus';
import type { RouteKey } from '@elegant-router/types';
import { useRouteStore } from '@/store/modules/route';
import { useRouterPush } from '@/hooks/common/router';
import { PLATFORM_PAGE_DESCRIPTIONS, getPlatformGroupDef, platformGroupEntries } from './platform-group-menu';

/**
 * 平台后台 M1：「平台管理」分组概览页（10 个分组 + 其他共用）。
 * 卡片只列网关实际下发给当前用户、并经前端清洗留下的组内页面（routeStore.menus），顺序同侧栏；点卡片进入页面。
 */
defineOptions({ name: 'PlatformGroupOverview' });

const props = defineProps<{ groupKey: string }>();

const routeStore = useRouteStore();
const { routerPushByKey } = useRouterPush();

const def = computed(() => getPlatformGroupDef(props.groupKey));
const entries = computed(() =>
  platformGroupEntries(routeStore.menus, props.groupKey).map((m) => ({
    key: String(m.routeKey ?? m.key),
    label: String(m.label ?? m.routeKey ?? m.key),
    icon: m.icon,
    desc: PLATFORM_PAGE_DESCRIPTIONS[String(m.routeKey ?? m.key)] ?? '',
  })),
);

function open(key: string) {
  routerPushByKey(key as RouteKey);
}
</script>

<template>
  <div class="platform-group-overview">
    <ElCard class="card-wrapper" shadow="never">
      <div class="pgo-head">
        <h2 class="pgo-title">{{ def?.title ?? '平台管理' }}</h2>
        <p v-if="def?.summary" class="pgo-summary">{{ def.summary }}</p>
      </div>
      <div v-if="entries.length" class="pgo-grid">
        <button v-for="e in entries" :key="e.key" type="button" class="pgo-card" @click="open(e.key)">
          <span class="pgo-icon"><component :is="e.icon" v-if="e.icon" /></span>
          <span class="pgo-text">
            <span class="pgo-label">{{ e.label }}</span>
            <span v-if="e.desc" class="pgo-desc">{{ e.desc }}</span>
          </span>
        </button>
      </div>
      <ElEmpty v-else description="这个分组下暂时没有你可以使用的页面" />
    </ElCard>
  </div>
</template>

<style scoped>
.platform-group-overview {
  min-height: 100%;
}
.pgo-head {
  margin-bottom: 16px;
}
.pgo-title {
  margin: 0;
  font-size: 18px;
  font-weight: 600;
}
.pgo-summary {
  margin: 6px 0 0;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.pgo-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
  gap: 12px;
}
.pgo-card {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  padding: 14px 16px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-bg-color);
  text-align: left;
  cursor: pointer;
  transition:
    border-color 0.15s,
    box-shadow 0.15s;
}
.pgo-card:hover,
.pgo-card:focus-visible {
  border-color: var(--el-color-primary);
  box-shadow: 0 2px 8px rgb(0 0 0 / 6%);
  outline: none;
}
.pgo-icon {
  display: inline-flex;
  flex: none;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  border-radius: 6px;
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
}
.pgo-text {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}
.pgo-label {
  font-size: 14px;
  font-weight: 500;
  color: var(--el-text-color-primary);
}
.pgo-desc {
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}
</style>
