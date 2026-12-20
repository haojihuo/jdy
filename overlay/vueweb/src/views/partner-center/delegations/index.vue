<script setup lang="ts">
import { onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ElButton, ElCard, ElPagination, ElResult, ElTabPane, ElTable, ElTableColumn, ElTabs } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { fetchDelegationFeatures, fetchWorkbenchDelegations, isFeatureDisabled } from '@/service/api/partner-delegation';
import { usePartnerError } from '@/components/partner/use-partner-error';
import { countdown, fmtTime, kindsText } from '@/components/delegation/delegation-dict';
import DelegationStatusTag from '@/components/delegation/delegation-status-tag.vue';
import WorkbenchDrawer from './components/workbench-drawer.vue';

/**
 * 合作伙伴中心 → 委托工作台（routeKey partner-center_delegations，契约 §8 F 行）。
 * 待接受（倒计时）/ 进行中 / 待审核 / 已完成；点开详情接受、指派、进入、提交。地址带 ?id= 直接打开（待办链接用）。
 */
defineOptions({ name: 'PartnerCenterDelegations' });

const route = useRoute();
const { handlePartnerError } = usePartnerError();

const tab = ref<'pending' | 'active' | 'review' | 'done'>('pending');
const rows = ref<Api.PartnerDelegation.Delegation[]>([]);
const total = ref(0);
const loading = ref(false);
const q = reactive({ page: 1, page_size: 20 });
const detailId = ref<number | null>(null);
const now = ref(Date.now());
/** 委托开关（JDY2_PARTNER_DELEGATION_ENABLED）关着：整页显示「暂未开放」，不去调会报 FEATURE_DISABLED 的接口 */
const disabled = ref(false);
let timer: number | undefined;

async function load() {
  loading.value = true;
  try {
    const r = await fetchWorkbenchDelegations({ tab: tab.value, page: q.page, page_size: q.page_size });
    rows.value = r.items;
    total.value = r.total;
  } catch (e) {
    if (isFeatureDisabled(e)) {
      disabled.value = true;
      return;
    }
    handlePartnerError(e, '委托列表加载失败');
  } finally {
    loading.value = false;
  }
}

function deadlineOf(row: Api.PartnerDelegation.Delegation) {
  if (row.status === 'PENDING_ACCEPT') return { label: '接受', ...(countdown(row.accept_by, now.value) ?? { text: '—', overdue: false }) };
  if (row.status === 'READY') return { label: '首次进入', ...(countdown(row.first_enter_by, now.value) ?? { text: '—', overdue: false }) };
  return { label: '交付', ...(countdown(row.deliver_by, now.value) ?? { text: '—', overdue: false }) };
}

onMounted(async () => {
  const f = await fetchDelegationFeatures();
  if (!f.delegation_enabled) {
    disabled.value = true;
    return;
  }
  load();
  const id = Number(route.query.id);
  if (Number.isFinite(id) && id > 0) detailId.value = id;
  timer = window.setInterval(() => {
    now.value = Date.now();
  }, 60_000);
});
onBeforeUnmount(() => {
  if (timer) window.clearInterval(timer);
});
</script>

<template>
  <div class="pc-dlg">
    <ElCard shadow="never" class="pc-dlg__hero">
      <div class="text-18px font-semibold">委托工作台</div>
      <div class="mt-4px text-13px text-#606266">
        接受客户的委托、指派成员、进入沙箱或客户企业。「进入」会在新标签页以委托身份打开（最长 8 小时、空闲 30 分钟自动退出），不影响你在本标签页的登录。
      </div>
    </ElCard>
    <ElCard v-if="disabled" shadow="never" class="mt-12px">
      <ElResult icon="info" title="委托功能暂未开放" sub-title="平台还没有开放企业委托服务。开放后，客户发给你们的委托会出现在这里，届时也会通过站内通知提醒。" />
    </ElCard>
    <ElCard v-else shadow="never" class="mt-12px">
      <div class="mb-10px flex items-center justify-between">
        <ElTabs v-model="tab" class="pc-dlg__tabs" @tab-change="() => { q.page = 1; load(); }">
          <ElTabPane label="待接受" name="pending" />
          <ElTabPane label="进行中" name="active" />
          <ElTabPane label="待审核" name="review" />
          <ElTabPane label="已完成" name="done" />
        </ElTabs>
        <ElButton :icon="Refresh" @click="load" />
      </div>
      <ElTable v-loading="loading" :data="rows" stripe @row-click="(r: Api.PartnerDelegation.Delegation) => (detailId = r.id)">
        <ElTableColumn label="单号" prop="no" width="170" />
        <ElTableColumn label="客户企业" min-width="160">
          <template #default="{ row }">{{ row.customer_name || '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="类型" min-width="140">
          <template #default="{ row }">{{ kindsText(row.types) }}</template>
        </ElTableColumn>
        <ElTableColumn label="状态" min-width="170">
          <template #default="{ row }"><DelegationStatusTag :status="row.status" :flags="row.flags" /></template>
        </ElTableColumn>
        <ElTableColumn label="时限" width="180">
          <template #default="{ row }">
            <span :class="deadlineOf(row).overdue ? 'text-#f56c6c' : row.status === 'PENDING_ACCEPT' ? 'text-#e6a23c' : ''">
              {{ deadlineOf(row).label }}：{{ deadlineOf(row).overdue ? '已超时' : deadlineOf(row).text }}
            </span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="收到时间" width="150">
          <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
        </ElTableColumn>
      </ElTable>
      <ElPagination
        v-model:current-page="q.page"
        class="mt-12px justify-end"
        :page-size="q.page_size"
        :total="total"
        layout="total, prev, pager, next"
        @current-change="load"
      />
    </ElCard>
    <WorkbenchDrawer v-if="!disabled" :id="detailId" @close="detailId = null" @changed="load" />
  </div>
</template>

<style scoped>
.pc-dlg__hero {
  background: linear-gradient(120deg, #fff7ed, var(--el-bg-color) 70%);
}
.pc-dlg__tabs :deep(.el-tabs__header) {
  margin-bottom: 0;
}
:deep(.el-table__row) {
  cursor: pointer;
}
</style>
