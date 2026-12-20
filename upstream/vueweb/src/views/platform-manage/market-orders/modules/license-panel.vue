<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElDescriptions,
  ElDescriptionsItem,
  ElDialog,
  ElDrawer,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTimeline,
  ElTimelineItem,
} from 'element-plus';
import { Plus, Refresh, Search } from '@element-plus/icons-vue';
import { formatDate, formatDateTime } from '@/components/billing/billing-format';
import {
  INSTALL_MODES,
  LICENSE_STATE,
  LICENSE_TYPES,
  SellerStatusTag,
  handleSellerError,
  labelOf,
  optionsOf,
  toastDualPending,
} from '@/components/market-seller';
import { fetchAdminLicense, fetchAdminLicenses, grantAdminLicense, revokeAdminLicense } from '@/service/api/market-admin';

/**
 * 授权查询与补发 / 撤销（MA License AdminController）。
 * 列表过滤参数照后端：company_id、product_id、state、type、source、license_no（lic_licenses 原始行，类型字段叫 type）。
 * 补发、撤销都是双人（LICENSE_GRANT / LICENSE_REVOKE）：这里只发起，执行在「双人审核」页签由另一位管理员批准。
 * C4：免费 / 买断 / 赠送只能副本（COPY），订阅只能托管（MANAGED）——表单按类型自动锁定模式，免得发起后才被后端 422。
 */
defineOptions({ name: 'MarketLicensePanel' });

const emit = defineEmits<{ requested: [] }>();

const loading = ref(false);
const rows = ref<Record<string, any>[]>([]);
const total = ref(0);
const q = reactive({ license_no: '', company_id: undefined as number | undefined, product_id: undefined as number | undefined, state: '', type: '', page: 1 });

async function load() {
  loading.value = true;
  try {
    const res = await fetchAdminLicenses({
      license_no: q.license_no || undefined,
      company_id: q.company_id || undefined,
      product_id: q.product_id || undefined,
      state: q.state || undefined,
      type: q.type || undefined,
      page: q.page,
      per_page: 20,
    });
    rows.value = res.items as Record<string, any>[];
    total.value = res.total;
  } catch (e) {
    handleSellerError(e, '加载授权失败');
  } finally {
    loading.value = false;
  }
}

function search() {
  q.page = 1;
  load();
}

// ---------- 详情 ----------
const detailOpen = ref(false);
const detail = ref<Record<string, any> | null>(null);
async function openDetail(id: number) {
  detailOpen.value = true;
  detail.value = null;
  try {
    detail.value = await fetchAdminLicense(id);
  } catch (e) {
    handleSellerError(e, '加载授权详情失败');
  }
}

// ---------- 补发 ----------
const grantOpen = ref(false);
const granting = ref(false);
const grant = reactive({
  company_id: undefined as number | undefined,
  product_id: undefined as number | undefined,
  sku_id: undefined as number | undefined,
  type: 'PERPETUAL',
  expires_at: '' as string | null,
  seats: undefined as number | undefined,
  reason: '',
});
const grantMode = () => (grant.type === 'SUBSCRIPTION' ? 'MANAGED' : 'COPY');

async function submitGrant() {
  if (!grant.company_id || !grant.product_id || !grant.reason.trim()) {
    handleSellerError(new Error('请填写企业 id、商品 id 和原因'));
    return;
  }
  granting.value = true;
  try {
    await grantAdminLicense({
      company_id: grant.company_id,
      product_id: grant.product_id,
      sku_id: grant.sku_id || undefined,
      type: grant.type,
      mode: grantMode(),
      expires_at: grant.type === 'SUBSCRIPTION' ? grant.expires_at || undefined : undefined,
      seats: grant.seats || undefined,
      reason: grant.reason.trim(),
    });
    toastDualPending('补发授权');
    grantOpen.value = false;
    emit('requested');
  } catch (e) {
    handleSellerError(e, '发起补发失败');
  } finally {
    granting.value = false;
  }
}

async function revoke(row: Record<string, any>) {
  try {
    const { value } = await ElMessageBox.prompt(
      `撤销授权 ${row.license_no}（企业 ${row.company_id}）？批准后企业将不能再使用该应用（不会删除企业数据）。`,
      '发起撤销',
      { inputValidator: (v) => (v && v.trim() ? true : '必须写原因'), inputPlaceholder: '撤销原因', confirmButtonText: '发起撤销', type: 'warning' },
    );
    await revokeAdminLicense(Number(row.id), value.trim());
    toastDualPending('撤销授权');
    emit('requested');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '发起撤销失败');
  }
}

onMounted(load);
</script>

<template>
  <div>
    <div class="ms-toolbar">
      <ElInput v-model="q.license_no" placeholder="授权号" clearable @keyup.enter="search" />
      <ElInputNumber v-model="q.company_id" :min="1" :controls="false" placeholder="企业 id" />
      <ElInputNumber v-model="q.product_id" :min="1" :controls="false" placeholder="商品 id" />
      <ElSelect v-model="q.state" clearable placeholder="状态">
        <ElOption v-for="o in optionsOf(LICENSE_STATE)" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <ElSelect v-model="q.type" clearable placeholder="类型">
        <ElOption v-for="o in optionsOf(LICENSE_TYPES)" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <ElButton type="primary" :icon="Search" @click="search">查询</ElButton>
      <span class="ms-toolbar__grow" />
      <ElButton :icon="Plus" @click="grantOpen = true">手工补发</ElButton>
      <ElButton :icon="Refresh" :loading="loading" @click="load" />
    </div>
    <ElTable v-loading="loading" :data="rows" size="small" border>
      <template #empty><ElEmpty description="没有授权" :image-size="60" /></template>
      <ElTableColumn label="授权号" min-width="150">
        <template #default="{ row }">
          <ElButton link type="primary" @click="openDetail(row.id)">{{ row.license_no }}</ElButton>
        </template>
      </ElTableColumn>
      <ElTableColumn label="企业" prop="company_id" width="90" />
      <ElTableColumn label="商品" prop="product_id" width="90" />
      <ElTableColumn label="类型" width="100">
        <template #default="{ row }">{{ labelOf(LICENSE_TYPES, row.type ?? row.license_type) }}</template>
      </ElTableColumn>
      <ElTableColumn label="模式" width="70">
        <template #default="{ row }">{{ labelOf(INSTALL_MODES, row.mode) }}</template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="100">
        <template #default="{ row }"><SellerStatusTag :map="LICENSE_STATE" :value="row.state" /></template>
      </ElTableColumn>
      <ElTableColumn label="来源" prop="source" width="100" />
      <ElTableColumn label="到期" width="110">
        <template #default="{ row }">{{ row.expires_at ? formatDate(row.expires_at) : '永久' }}</template>
      </ElTableColumn>
      <ElTableColumn label="席位" prop="seats" width="70" />
      <ElTableColumn label="操作" width="90" fixed="right">
        <template #default="{ row }">
          <ElButton v-if="!['REVOKED', 'REFUNDED'].includes(row.state)" link type="danger" @click="revoke(row)">撤销</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>
    <div class="ms-pager">
      <ElPagination v-model:current-page="q.page" :total="total" :page-size="20" layout="total, prev, pager, next" @current-change="load" />
    </div>

    <ElDrawer v-model="detailOpen" title="授权详情" size="640px">
      <div v-if="detail" class="lic-detail">
        <ElDescriptions :column="2" size="small" border>
          <ElDescriptionsItem label="授权号">{{ detail.license?.license_no }}</ElDescriptionsItem>
          <ElDescriptionsItem label="状态"><SellerStatusTag :map="LICENSE_STATE" :value="detail.license?.state" /></ElDescriptionsItem>
          <ElDescriptionsItem label="企业">{{ detail.license?.company_id }}</ElDescriptionsItem>
          <ElDescriptionsItem label="商品 / 规格">{{ detail.license?.product_id }} / {{ detail.license?.sku_id ?? '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="类型">{{ labelOf(LICENSE_TYPES, detail.license?.type) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="模式">{{ labelOf(INSTALL_MODES, detail.license?.mode) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="来源">{{ detail.license?.source }} {{ detail.license?.source_order_no ?? '' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="生效">{{ formatDateTime(detail.license?.starts_at) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="到期">{{ detail.license?.expires_at ? formatDateTime(detail.license.expires_at) : '永久' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="更新服务至">{{ formatDate(detail.license?.update_until) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="席位">{{ detail.license?.seats ?? '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="最多实例">{{ detail.license?.max_instances ?? '—' }}</ElDescriptionsItem>
        </ElDescriptions>
        <div class="ms-section-title">安装实例（{{ detail.installations?.length ?? 0 }}）</div>
        <ElTable :data="detail.installations ?? []" size="small" border>
          <ElTableColumn label="实例" prop="id" width="90" />
          <ElTableColumn label="系统" prop="system_id" width="90" />
          <ElTableColumn label="版本" prop="version" width="90" />
          <ElTableColumn label="状态" prop="status" />
        </ElTable>
        <div class="ms-section-title">状态时间线</div>
        <ElEmpty v-if="!detail.events?.length" description="没有事件" :image-size="50" />
        <ElTimeline v-else>
          <ElTimelineItem v-for="ev in detail.events" :key="ev.id" :timestamp="formatDateTime(ev.created_at)" placement="top">
            <b>{{ ev.type }}</b>
            <span v-if="ev.from_state || ev.to_state" class="ms-sub">
              {{ ev.from_state ?? '—' }} → {{ ev.to_state ?? '—' }}
            </span>
            <div v-if="ev.reason" class="ms-sub">{{ ev.reason }}{{ ev.operator_id ? `（操作人 ${ev.operator_id}）` : '' }}</div>
          </ElTimelineItem>
        </ElTimeline>
      </div>
    </ElDrawer>

    <ElDialog v-model="grantOpen" title="手工补发授权（双人）" width="520px">
      <ElAlert type="info" :closable="false" show-icon title="发起后需另一位平台管理员在「双人审核」里批准才会发放；只用于补偿、纠错等确需人工处理的情况。" />
      <ElForm label-width="96px" class="mt-12px">
        <ElFormItem label="企业 id" required><ElInputNumber v-model="grant.company_id" :min="1" :controls="false" /></ElFormItem>
        <ElFormItem label="商品 id" required><ElInputNumber v-model="grant.product_id" :min="1" :controls="false" /></ElFormItem>
        <ElFormItem label="规格 id"><ElInputNumber v-model="grant.sku_id" :min="1" :controls="false" /></ElFormItem>
        <ElFormItem label="授权类型">
          <ElSelect v-model="grant.type">
            <ElOption v-for="t in ['FREE', 'PERPETUAL', 'SUBSCRIPTION', 'GIFT']" :key="t" :value="t" :label="LICENSE_TYPES[t]" />
          </ElSelect>
          <span class="ms-sub" style="margin-left: 8px">模式：{{ INSTALL_MODES[grantMode()] }}（按类型固定）</span>
        </ElFormItem>
        <ElFormItem v-if="grant.type === 'SUBSCRIPTION'" label="到期日">
          <ElDatePicker v-model="grant.expires_at" type="date" value-format="YYYY-MM-DD" />
        </ElFormItem>
        <ElFormItem label="席位"><ElInputNumber v-model="grant.seats" :min="1" :controls="false" /></ElFormItem>
        <ElFormItem label="原因" required><ElInput v-model="grant.reason" type="textarea" :rows="3" maxlength="500" show-word-limit /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="grantOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="granting" @click="submitGrant">发起补发</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.ms-toolbar .el-input-number {
  width: 120px;
}
</style>
