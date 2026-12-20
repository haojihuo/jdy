<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ElButton, ElCard, ElInput, ElPagination, ElResult, ElTabPane, ElTable, ElTableColumn, ElTabs, ElTooltip } from 'element-plus';
import { Plus, Refresh, Search } from '@element-plus/icons-vue';
import { fetchCustomerDelegations, fetchDelegationFeatures, isFeatureDisabled } from '@/service/api/partner-delegation';
import { usePartnerError } from '@/components/partner/use-partner-error';
import { countdown, fmtTime, kindsText } from '@/components/delegation/delegation-dict';
import DelegationStatusTag from '@/components/delegation/delegation-status-tag.vue';
import CreateWizard from './components/create-wizard.vue';
import DetailDrawer from './components/detail-drawer.vue';

/**
 * 服务商 → 委托与验收（routeKey service-provider_delegations，契约 §8 F 行）。
 * 列表（进行中 / 待我审核 / 已完成 / 全部）+ 发起委托向导 + 详情抽屉（暂停 / 恢复 / 延期 / 终止 / 发布 / 回滚 / 验收、日志、数据变更）。
 * 地址带 ?id= 时直接打开那张委托（待办、通知里的链接用）。
 */
defineOptions({ name: 'ServiceProviderDelegations' });

const route = useRoute();
const { handlePartnerError } = usePartnerError();

const tab = ref<'active' | 'review' | 'done' | 'all'>('active');
const rows = ref<Api.PartnerDelegation.Delegation[]>([]);
const total = ref(0);
const loading = ref(false);
const q = reactive({ keyword: '', page: 1, page_size: 20 });
const wizardOpen = ref(false);
const editingDraft = ref<Api.PartnerDelegation.Delegation | null>(null);
const detailId = ref<number | null>(null);
/** 开关状态：委托关着整页显示「暂未开放」（不再弹 FEATURE_DISABLED 错误）；沙箱关着只能发数据维护委托（向导里搭建模板置灰） */
const features = ref<Api.PartnerDelegation.FeatureFlags>({ delegation_enabled: true, sandbox_enabled: true });

async function load() {
  loading.value = true;
  try {
    const r = await fetchCustomerDelegations({ tab: tab.value, keyword: q.keyword || undefined, page: q.page, page_size: q.page_size });
    rows.value = r.items;
    total.value = r.total;
  } catch (e) {
    if (isFeatureDisabled(e)) {
      features.value = { delegation_enabled: false, sandbox_enabled: false };
      return;
    }
    handlePartnerError(e, '委托列表加载失败');
  } finally {
    loading.value = false;
  }
}

function openCreate() {
  editingDraft.value = null;
  wizardOpen.value = true;
}

function openRow(row: Api.PartnerDelegation.Delegation) {
  if (row.status === 'DRAFT') {
    editingDraft.value = row;
    wizardOpen.value = true;
    return;
  }
  detailId.value = row.id;
}

function onSaved() {
  load();
}

onMounted(async () => {
  features.value = await fetchDelegationFeatures();
  if (!features.value.delegation_enabled) return;
  load();
  const id = Number(route.query.id);
  if (Number.isFinite(id) && id > 0) detailId.value = id;
});
</script>

<template>
  <div class="sp-dlg">
    <ElCard shadow="never" class="sp-dlg__hero">
      <div class="flex flex-wrap items-center justify-between gap-12px">
        <div>
          <div class="text-18px font-semibold">委托与验收</div>
          <div class="mt-4px text-13px text-#606266">
            把系统搭建或数据维护委托给已合作的服务商。服务商员工用自己的账号进入，全程留痕、带水印；搭建在沙箱里做，审核通过才发布；你可以随时暂停或收回。
          </div>
        </div>
        <ElTooltip :disabled="features.delegation_enabled" content="平台暂未开放委托功能" placement="bottom">
          <span>
            <ElButton type="primary" :icon="Plus" :disabled="!features.delegation_enabled" @click="openCreate">发起委托</ElButton>
          </span>
        </ElTooltip>
      </div>
    </ElCard>

    <ElCard v-if="!features.delegation_enabled" shadow="never" class="mt-12px">
      <ElResult icon="info" title="委托功能暂未开放" sub-title="平台还没有开放「委托服务商」功能，开放后可以在这里把系统搭建或数据维护委托给已合作的服务商。" />
    </ElCard>
    <ElCard v-else shadow="never" class="mt-12px">
      <div class="mb-10px flex flex-wrap items-center justify-between gap-8px">
        <ElTabs v-model="tab" class="sp-dlg__tabs" @tab-change="() => { q.page = 1; load(); }">
          <ElTabPane label="进行中" name="active" />
          <ElTabPane label="待我审核 / 验收" name="review" />
          <ElTabPane label="已完成" name="done" />
          <ElTabPane label="全部" name="all" />
        </ElTabs>
        <div class="flex items-center gap-8px">
          <ElInput v-model="q.keyword" placeholder="单号 / 服务商" clearable :prefix-icon="Search" class="w-220px" @keyup.enter="() => { q.page = 1; load(); }" @clear="load" />
          <ElButton :icon="Refresh" @click="load" />
        </div>
      </div>
      <ElTable v-loading="loading" :data="rows" stripe @row-click="openRow">
        <ElTableColumn label="单号" prop="no" width="170" />
        <ElTableColumn label="服务商" min-width="160">
          <template #default="{ row }">{{ row.partner_name || '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="类型" min-width="140">
          <template #default="{ row }">{{ kindsText(row.types) }}</template>
        </ElTableColumn>
        <ElTableColumn label="状态" min-width="170">
          <template #default="{ row }"><DelegationStatusTag :status="row.status" :flags="row.flags" /></template>
        </ElTableColumn>
        <ElTableColumn label="交付期限" width="190">
          <template #default="{ row }">
            {{ fmtTime(row.deliver_by) }}
            <span v-if="countdown(row.deliver_by)?.overdue && !['COMPLETED', 'CLOSED', 'TERMINATED', 'CANCELLED'].includes(row.status)" class="ml-4px text-12px text-#f56c6c">逾期</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="创建时间" width="150">
          <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="" width="80" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click.stop="openRow(row)">{{ row.status === 'DRAFT' ? '编辑' : '详情' }}</ElButton>
          </template>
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

    <CreateWizard v-if="features.delegation_enabled" v-model:visible="wizardOpen" :draft="editingDraft" :sandbox-enabled="features.sandbox_enabled" @saved="onSaved" />
    <DetailDrawer v-if="features.delegation_enabled" :id="detailId" @close="detailId = null" @changed="load" />
  </div>
</template>

<style scoped>
.sp-dlg__hero {
  background: linear-gradient(120deg, var(--el-color-primary-light-9), var(--el-bg-color) 70%);
}
.sp-dlg__tabs :deep(.el-tabs__header) {
  margin-bottom: 0;
}
:deep(.el-table__row) {
  cursor: pointer;
}
</style>
