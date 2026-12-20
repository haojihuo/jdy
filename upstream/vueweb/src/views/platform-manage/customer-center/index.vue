<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import CustomerList from './components/customer-list.vue';
import CustomerDetail from './components/customer-detail.vue';
import ScoreRules from './components/score-rules.vue';
import { type TabKey, isTabKey, parseCompanyId } from './customer-center-utils';
import './customer-center.scss';

/**
 * 平台管理 → 企业客户 → 客户中心（W5；方案 product/21 §2，A2 §3.1/§3.2）。
 *
 * 一个路由（platform-manage_customer-center，requiresServerMenu）同时承载列表和详情：
 *   /platform-manage/customer-center                    列表
 *   /platform-manage/customer-center?cid=123&tab=build  客户 123 的详情，「搭建内容」页签
 * 用 query 而不是子路由：准入仍只认这一个 key（与 M1 分组页 / 三级菜单的准入机制一致），侧栏高亮不变，刷新与分享都保留。
 * 列表用 v-show 保活（返回列表时筛选、页码、滚动都在）。
 *   /platform-manage/customer-center?view=score-rules   画像评分规则版本页（X3；同样不新增路由 key）
 */
defineOptions({ name: 'PlatformManageCustomerCenter' });

const route = useRoute();
const router = useRouter();

const companyId = computed(() => parseCompanyId(route.query.cid));
const tab = computed<TabKey>(() => (isTabKey(route.query.tab) ? route.query.tab : 'overview'));
const rulesView = computed(() => !companyId.value && route.query.view === 'score-rules');

function openRules() {
  void router.push({ query: { ...route.query, view: 'score-rules' } });
}

function closeRules() {
  const { view: _view, ...rest } = route.query;
  void router.push({ query: rest });
}

function open(id: number) {
  void router.push({ query: { ...route.query, cid: String(id), tab: 'overview' } });
}

function back() {
  const { cid: _cid, tab: _tab, ...rest } = route.query;
  void router.push({ query: rest });
}

function changeTab(t: TabKey) {
  void router.replace({ query: { ...route.query, tab: t } });
}
</script>

<template>
  <div class="cc-page">
    <CustomerList v-show="!companyId && !rulesView" @open="open" @rules="openRules" />
    <ScoreRules v-if="rulesView" @back="closeRules" />
    <CustomerDetail v-if="companyId" :key="companyId" :company-id="companyId" :tab="tab" @back="back" @update:tab="changeTab" />
  </div>
</template>
