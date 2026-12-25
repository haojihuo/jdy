<script setup lang="ts">
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElButton, ElCard, ElTabPane, ElTabs } from 'element-plus';
import { partnerStage } from '@/components/partner/partner-center-menu';
import { useRouteStore } from '@/store/modules/route';
import { PURPOSES } from '@/service/api/partner-flow';
import RoleCards from './components/role-cards.vue';
import FreeApply from './components/free-apply.vue';
import MyApplications from './components/my-applications.vue';
import ApplicationDetail from './components/application-detail.vue';

/**
 * 成为合作伙伴（routeKey partner-join，一级单页，不设 requiresServerMenu —— 契约 Z15）。
 *
 * 地址参数：
 *   ?no=<申请号>                       直接打开某个申请（待办、站内信链接用）
 *   ?tab=mine                          打开「我的申请」
 *   ?purpose=<用途>&membership=<身份>   从伙伴中心跳来办理续费 / 升级 / 降级 / 加身份 / 退出（P2 §3.5）
 * 服务商体系 V2（product/20 V6）：入驻改为「免费申请」（FreeApply：等级介绍 + 申请 PARTNER/基础档），不再选档位、不缴费；
 * 从伙伴中心带 ?purpose= 跳来的退出 / 资料变更等仍走 RoleCards。
 * 页面状态都放在 query 里，刷新、复制链接、浏览器后退都能回到同一处。
 * 能不能申请、能办理什么全部以后端为准；没有登录企业或无权限时后端返回 STAFF_FORBIDDEN，页面按错误提示显示。
 */
defineOptions({ name: 'PartnerJoin' });

const route = useRoute();
const router = useRouter();

/** 申请单号：本页用 ?no=；J 的「我的身份与套餐」和通知链接用 ?instance=，两者等价 */
const no = computed(() => {
  const q = route.query.no || route.query.instance;
  return typeof q === 'string' && q ? q : null;
});
const purpose = computed(() => {
  const p = route.query.purpose;
  return typeof p === 'string' && p in PURPOSES ? (p as Api.PartnerFlow.Purpose) : null;
});
const membership = computed(() => (typeof route.query.membership === 'string' ? route.query.membership : null));
const tab = computed({
  get: () => (route.query.tab === 'mine' ? 'mine' : 'roles'),
  set: (v: string) => {
    router.replace({ query: { ...route.query, tab: v === 'mine' ? 'mine' : undefined, no: undefined, instance: undefined } });
  },
});

const listRef = ref<InstanceType<typeof MyApplications>>();

function open(instanceNo: string) {
  router.push({ query: { ...route.query, no: instanceNo, instance: undefined } });
}

function back() {
  if (window.history.state?.back) router.back();
  else router.replace({ query: { ...route.query, no: undefined, instance: undefined } });
}

/** 入驻中左侧栏只有「申请入驻 / 查看进度」，资料和团队从申请单里进（按网关下发的权限显示） */
const routeStore = useRouteStore();
const PREPARE = [
  { name: 'partner-center_profile', label: '资料与主页' },
  { name: 'partner-center_team', label: '团队成员' },
];
const prepareLinks = computed(() =>
  partnerStage(routeStore.menus) === 'onboarding'
    ? PREPARE.filter((x) => routeStore.hasAuthoritativeMenuRoute(x.name))
    : [],
);

const title = computed(() => (purpose.value && purpose.value !== 'onboard' ? `伙伴${PURPOSES[purpose.value].label}` : '成为合作伙伴'));
</script>

<template>
  <div class="partner-join">
    <div v-if="prepareLinks.length" class="pj-prepare">
      <span>入驻期间可以先准备：</span>
      <ElButton v-for="x in prepareLinks" :key="x.name" link type="primary" @click="router.push({ name: x.name as never })">
        {{ x.label }}
      </ElButton>
    </div>
    <ElCard v-if="no" shadow="never" class="pj-card">
      <ApplicationDetail :no="no" @back="back" @changed="listRef?.reload()" />
    </ElCard>
    <ElCard v-else shadow="never" class="pj-card">
      <div class="pj-hero">
        <div>
          <h1 class="pj-title">{{ title }}</h1>
          <p class="pj-sub">
            {{
              purpose && purpose !== 'onboard'
                ? '按步骤提交资料，平台审核通过后生效。'
                : '免费加入：填写资料、签署合作协议、平台审核通过即可成为合作伙伴，推广越多等级越高、分成越多。'
            }}
          </p>
        </div>
      </div>
      <ElTabs v-model="tab">
        <ElTabPane :label="purpose && purpose !== 'onboard' ? '办理' : '免费申请'" name="roles">
          <RoleCards v-if="purpose && purpose !== 'onboard'" :purpose="purpose" :membership-id="membership" @open="open" />
          <FreeApply v-else @open="open" />
        </ElTabPane>
        <ElTabPane label="我的申请" name="mine" lazy>
          <MyApplications ref="listRef" @open="open" />
        </ElTabPane>
      </ElTabs>
    </ElCard>
  </div>
</template>

<style scoped>
.partner-join {
  min-height: 100%;
}

.pj-card {
  border-radius: 10px;
}

.pj-prepare {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 12px;
  margin-bottom: 12px;
  padding: 10px 16px;
  border-radius: 10px;
  font-size: 13px;
  color: var(--el-text-color-regular);
  background: var(--el-color-primary-light-9);
}

.pj-hero {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  padding: 4px 0 8px;
  margin-bottom: 4px;
}

.pj-title {
  margin: 0;
  font-size: 20px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.pj-sub {
  margin: 6px 0 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
</style>
