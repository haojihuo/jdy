<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import SubjectList from './modules/subject-list.vue';
import SubjectDetail from './modules/subject-detail.vue';
import AdminReviewsPanel from './modules/admin-reviews-panel.vue';

/**
 * 平台端「伙伴列表」（routeKey platform-manage_partner-list，契约 §8 J 行）。
 * 同一路由两种模式：无 ?id 是列表；?id=<主体 id> 是详情（身份、标记、钱包、礼包、审计、待复核）。
 * 用 query 而不是另开隐藏路由：详情直接可分享链接，E 包违约账单页也按 ?partner=<id> 回链到这里。
 */
defineOptions({ name: 'PlatformManagePartnerList' });

const route = useRoute();
const router = useRouter();

const subjectId = computed(() => {
  const n = Number(route.query.id);
  return Number.isFinite(n) && n > 0 ? n : null;
});

function openDetail(id: number) {
  router.replace({ query: { ...route.query, id: String(id) } }).catch(() => undefined);
}

function back() {
  const q = { ...route.query };
  delete q.id;
  router.replace({ query: q }).catch(() => undefined);
}
</script>

<template>
  <div class="partner-list-page">
    <SubjectDetail v-if="subjectId" :key="subjectId" :subject-id="subjectId" @back="back" />
    <!-- Y：全部待审单（含不挂身份的资金复核）+ 资金审核岗不足 2 人的提示 -->
    <AdminReviewsPanel v-if="!subjectId" />
    <!-- v-show：从详情返回时保留列表的筛选和页码 -->
    <SubjectList v-show="!subjectId" @open="openDetail" />
  </div>
</template>
