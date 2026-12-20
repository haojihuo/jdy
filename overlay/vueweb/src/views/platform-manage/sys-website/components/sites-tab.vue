<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElOption,
  ElPagination,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { AdminReviewPanel, createReviewApi } from '@/components/admin-review';
import { clearOpsVerify, isOpsStepUpError, opsReviewRequest, opsVerifyHeaders } from '@/service/api/ops';
import {
  type SiteOverview,
  type SiteRow,
  WEBSITE_STATUS_REVIEW_BASE,
  fetchSiteOverview,
  fetchSites,
  submitSiteStatusChange,
  websiteAdminErrorMessage,
} from '@/service/api/website-admin';
import SiteDetailDrawer from './site-detail-drawer.vue';
import AssistDialog from './assist-dialog.vue';
import { SITE_STATUS_FILTERS, builtByText, reasonError, siteStatusMeta, statusActions } from './website-admin-view';

const overview = ref<SiteOverview | null>(null);
const rows = ref<SiteRow[]>([]);
const total = ref(0);
const page = ref(1);
const size = ref(20);
const q = ref('');
const status = ref('');
const loading = ref(false);
const error = ref('');
const panel = ref<InstanceType<typeof AdminReviewPanel> | null>(null);

const reviewApi = createReviewApi(WEBSITE_STATUS_REVIEW_BASE, { request: opsReviewRequest() });

const cards = computed(() => [
  { label: '已开通官网', value: overview.value?.total ?? '—' },
  { label: '已上线', value: overview.value?.online ?? '—' },
  { label: '待审核（内容安全）', value: overview.value?.pending_review ?? '—' },
  { label: '已下线', value: overview.value?.offline ?? '—' },
  { label: '待复核下线 / 恢复', value: overview.value?.pending_changes ?? '—' },
]);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const [o, l] = await Promise.all([
      fetchSiteOverview(),
      fetchSites({ q: q.value.trim() || undefined, status: status.value || undefined, page: page.value, size: size.value }),
    ]);
    overview.value = o;
    rows.value = l.items;
    total.value = l.total;
  } catch (e) {
    error.value = websiteAdminErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

function search() {
  page.value = 1;
  load();
}

async function reloadAll() {
  await load();
  await panel.value?.reload?.();
}

// ------------------------------------------------------------------ 查看 / 代客调整
const detailId = ref<number | null>(null);
const assistSite = ref<SiteRow | null>(null);

// ------------------------------------------------------------------ 下线 / 恢复（L3）
const dialog = ref(false);
const target = ref<SiteRow | null>(null);
const action = ref<'offline' | 'restore'>('offline');
const reason = ref('');
const submitting = ref(false);
const reasonMsg = computed(() => (reason.value ? reasonError(reason.value) : ''));

function openStatus(row: SiteRow, a: 'offline' | 'restore') {
  target.value = row;
  action.value = a;
  reason.value = '';
  dialog.value = true;
}

async function doSubmit() {
  const row = target.value;
  if (!row || reasonError(reason.value)) return;
  submitting.value = true;
  try {
    const headers = await opsVerifyHeaders();
    await submitSiteStatusChange(row.id, { action: action.value, reason: reason.value.trim() }, headers);
    ElMessage.success('已提交，等待另一位平台员工复核');
    dialog.value = false;
    await reloadAll();
  } catch (e) {
    if (isOpsStepUpError(e)) clearOpsVerify();
    if ((e as Error)?.message !== 'cancelled') ElMessage.error(websiteAdminErrorMessage(e, '提交失败'));
  } finally {
    submitting.value = false;
  }
}

onMounted(() => load());
</script>

<template>
  <div>
    <ElAlert v-if="error" :title="error" type="error" show-icon :closable="false" class="mb-3" />

    <div class="mb-3 grid grid-cols-2 gap-3 md:grid-cols-5">
      <ElCard v-for="c in cards" :key="c.label" shadow="never" body-class="p-3">
        <div class="text-12px text-gray-500">{{ c.label }}</div>
        <div class="text-22px font-600">{{ c.value }}</div>
      </ElCard>
    </div>

    <AdminReviewPanel ref="panel" :api="reviewApi" title="下线 / 恢复待复核" :show-history="true" class="mb-3" @changed="load" />

    <ElCard shadow="never">
      <template #header>
        <div class="flex flex-wrap items-center gap-2">
          <span class="font-600">站点</span>
          <span class="flex-1" />
          <ElSelect v-model="status" class="w-36" @change="search">
            <ElOption v-for="f in SITE_STATUS_FILTERS" :key="f.value" :label="f.label" :value="f.value" />
          </ElSelect>
          <ElInput v-model="q" placeholder="搜索企业 / 访问地址 / slug" clearable class="w-60" @keyup.enter="search" @clear="search" />
          <ElButton :loading="loading" @click="search">查询</ElButton>
        </div>
      </template>
      <ElTable v-loading="loading" :data="rows" size="small" empty-text="还没有企业开通官网">
        <ElTableColumn label="企业" min-width="180">
          <template #default="{ row }">
            <div>{{ row.company_name || `企业 #${row.company_id}` }}</div>
            <div class="text-12px text-gray-400">#{{ row.company_id }} · {{ builtByText(row.built_by) }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="访问地址" min-width="200">
          <template #default="{ row }">
            <a v-if="row.url && row.status === 'online'" :href="row.url" target="_blank" rel="noopener noreferrer" class="text-primary">{{ row.url }}</a>
            <span v-else class="text-gray-500">{{ row.url || row.slug }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="主题" width="110">
          <template #default="{ row }">{{ row.theme_name || row.theme || '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="最近发布" width="160">
          <template #default="{ row }">{{ row.published_at || '未发布' }}</template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="170">
          <template #default="{ row }">
            <ElTag size="small" :type="siteStatusMeta(row.status).type">{{ row.status_label || siteStatusMeta(row.status).label }}</ElTag>
            <ElTag v-if="row.flags.safety_pending" size="small" type="warning" class="ml-1">内容待审</ElTag>
            <ElTag v-if="row.flags.pending_change" size="small" type="info" class="ml-1">待复核</ElTag>
            <div v-if="row.offline_reason" class="text-12px text-gray-400">{{ row.offline_reason }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="230" align="right">
          <template #default="{ row }">
            <ElButton size="small" link type="primary" @click="detailId = row.id">查看</ElButton>
            <ElButton size="small" link type="primary" @click="assistSite = row">代客调整</ElButton>
            <ElButton v-if="statusActions(row).offline" size="small" link type="danger" @click="openStatus(row, 'offline')">下线</ElButton>
            <ElButton v-if="statusActions(row).restore" size="small" link type="success" @click="openStatus(row, 'restore')">恢复</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
      <div class="mt-3 flex justify-end">
        <ElPagination
          v-model:current-page="page"
          v-model:page-size="size"
          :total="total"
          :page-sizes="[20, 50, 100]"
          layout="total, sizes, prev, pager, next"
          @current-change="load"
          @size-change="search"
        />
      </div>
    </ElCard>

    <SiteDetailDrawer :site-id="detailId" @close="detailId = null" />
    <AssistDialog :site="assistSite" @close="assistSite = null" @saved="load" />

    <ElDialog v-model="dialog" :title="action === 'offline' ? '发起下线' : '发起恢复'" width="520px" destroy-on-close>
      <ElForm v-if="target" label-width="80px">
        <ElFormItem label="站点">
          <span>{{ target.company_name || `企业 #${target.company_id}` }}（{{ target.url || target.slug }}）</span>
        </ElFormItem>
        <ElFormItem label="原因" required :error="reasonMsg">
          <ElInput v-model="reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="为什么要下线 / 恢复（4–500 字，复核人和审计里能看到）" />
        </ElFormItem>
        <ElAlert
          type="info"
          :closable="false"
          :title="
            action === 'offline'
              ? '复核通过后立即下线：公开地址显示「维护中」，数据不删；客户后台能看到下线原因。'
              : '复核通过后恢复为下线前的状态（已发布的版本重新上线）。'
          "
        />
      </ElForm>
      <template #footer>
        <ElButton @click="dialog = false">取消</ElButton>
        <ElButton type="primary" :loading="submitting" :disabled="Boolean(reasonError(reason))" @click="doSubmit">二次验证并提交</ElButton>
      </template>
    </ElDialog>
  </div>
</template>
