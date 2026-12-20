<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElCard, ElTabPane, ElTabs } from 'element-plus';
import FlowList from './components/flow-list.vue';
import FlowDesigner from './components/flow-designer.vue';
import BindingsPanel from './components/bindings-panel.vue';

/**
 * 平台管理 → 伙伴流程（routeKey platform-manage_partner-flows，契约 §8 C 行）。
 *   无参数        流程列表 + 绑定配置
 *   ?id=<编码>    画布设计器（P2 §8.2；在普通布局里铺满内容区，不另建 blank 路由，免得再改上游路由文件）
 * 菜单由网关只对平台管理员下发（requiresServerMenu 由路由 meta 补丁加，见交接单）；接口侧 /admin/** 由网关再校验一次。
 */
defineOptions({ name: 'PlatformManagePartnerFlows' });

const route = useRoute();
const router = useRouter();

const code = computed(() => (typeof route.query.id === 'string' && route.query.id ? route.query.id : null));
const tab = computed({
  get: () => (route.query.tab === 'bindings' ? 'bindings' : 'flows'),
  set: (v: string) => router.replace({ query: { tab: v === 'bindings' ? 'bindings' : undefined } }),
});

function open(c: string) {
  router.push({ query: { id: c } });
}

function back() {
  router.push({ query: {} });
}
</script>

<template>
  <div class="partner-flows">
    <FlowDesigner v-if="code" :key="code" :code="code" @back="back" />
    <ElCard v-else shadow="never">
      <div class="pf-head">
        <h1 class="pf-title">伙伴流程</h1>
        <p class="pf-sub">入驻、加身份、升降级、续费、退出等流程的画布设计与版本发布；发布后在途申请仍按旧版本跑完。</p>
      </div>
      <ElTabs v-model="tab">
        <ElTabPane label="流程" name="flows">
          <FlowList @open="open" />
        </ElTabPane>
        <ElTabPane label="绑定" name="bindings" lazy>
          <BindingsPanel />
        </ElTabPane>
      </ElTabs>
    </ElCard>
  </div>
</template>

<style scoped>
.pf-head {
  margin-bottom: 4px;
}

.pf-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.pf-sub {
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
</style>
