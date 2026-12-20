<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElBadge,
  ElButton,
  ElCard,
  ElCheckbox,
  ElCheckboxGroup,
  ElDatePicker,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElPagination,
  ElPopover,
  ElSelect,
  ElSlider,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
  ElTooltip,
} from 'element-plus';
import { Operation, Refresh, Search } from '@element-plus/icons-vue';
import {
  type CustomerFilters,
  type CustomerRow,
  type CustomerStats,
  fetchCustomerStats,
  fetchCustomers,
  fetchFilters,
} from '@/service/api/customer-center';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import {
  ACTIVITY,
  CERT_STATUS,
  COMPANY_STATUS,
  DASH,
  LEVEL3,
  LIST_COLUMNS,
  type ListFilters,
  POTENTIAL,
  SOURCE_LABELS,
  SUB_STATUS,
  buildListQuery,
  countAdvancedFilters,
  cycleText,
  daysLeftText,
  emptyFilters,
  formatCents,
  formatDate,
  formatMb,
  formatNum,
  formatTime,
  healthLevel,
  labelOf,
  loadColumnPrefs,
  riskReasonText,
  saveColumnPrefs,
  sortColumnOf,
  sourceText,
} from '../customer-center-utils';

/**
 * 客户中心 · 客户列表（A2 §3.1；接口 C0 §4.3 / §4.8 / §4.9）。数据是 custops 夜间快照，不实时扇出。
 * 导出：本波隐藏（导出要走审批 + 字段脱敏，第二波）。标签只读展示 / 筛选，增删改标签本波不接。
 */
defineOptions({ name: 'CustomerCenterList' });

const emit = defineEmits<{ open: [companyId: number]; rules: [] }>();

const loading = ref(false);
const rows = ref<CustomerRow[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(20);
const snapshotAt = ref<string | null>(null);
const sort = ref<{ prop: string; order: 'asc' | 'desc' } | null>(null);

const filters = reactive<ListFilters>(emptyFilters());
const advancedOpen = ref(false);
const advancedCount = computed(() => countAdvancedFilters(filters));

const stats = ref<CustomerStats | null>(null);
const statsFailed = ref(false);
const options = ref<CustomerFilters>({ editions: [], subjects: [], tags: [], industries: [], regions: [] });

const storage = typeof window === 'undefined' ? null : window.localStorage;
const visibleKeys = ref<string[]>(loadColumnPrefs(storage));
const shown = (key: string) => visibleKeys.value.includes(key);

function onColumnsChange(keys: (string | number | boolean)[]) {
  const fixed = LIST_COLUMNS.filter((c) => c.fixed).map((c) => c.key);
  visibleKeys.value = [...new Set([...fixed, ...keys.map(String)])];
  saveColumnPrefs(storage, visibleKeys.value);
}

function resetColumns() {
  visibleKeys.value = LIST_COLUMNS.filter((c) => c.visible).map((c) => c.key);
  saveColumnPrefs(storage, visibleKeys.value);
}

const HIDDEN_KIND: Record<string, string> = { platform: '平台企业', sandbox: '沙箱', bridge: '身份桥' };

const col = (key: string) => LIST_COLUMNS.find((c) => c.key === key)!;
const sortable = (key: string) => (col(key).sort ? 'custom' : false);

async function loadList() {
  loading.value = true;
  try {
    const res = await fetchCustomers(buildListQuery(filters, page.value, pageSize.value, sort.value));
    rows.value = res.items;
    total.value = res.total;
    snapshotAt.value = res.snapshot_at ?? res.snapshot_date ?? null;
  } catch (err) {
    rows.value = [];
    total.value = 0;
    ElMessage.error(jdy2ErrorMessage(err, '加载客户列表失败'));
  } finally {
    loading.value = false;
  }
}

async function loadStats() {
  try {
    stats.value = await fetchCustomerStats(filters.include_hidden);
    statsFailed.value = false;
  } catch {
    statsFailed.value = true;
  }
}

async function loadOptions() {
  try {
    options.value = await fetchFilters();
  } catch {
    // 下拉选项失败不挡列表
  }
}

function search() {
  page.value = 1;
  void loadList();
}

function resetFilters() {
  Object.assign(filters, emptyFilters());
  sort.value = null;
  search();
}

function refreshAll() {
  void loadStats();
  void loadList();
}

type StatKey = 'total' | 'new' | 'paid' | 'trial' | 'expiring' | 'risk' | 'dormant';

/** 统计卡点一下 = 套一个快捷筛选（「付费」没有对应的筛选参数，只展示） */
function quickFilter(kind: StatKey) {
  if (kind === 'paid') return;
  Object.assign(filters, emptyFilters());
  if (kind === 'trial') filters.sub_status = ['trial'];
  if (kind === 'expiring') filters.expire_within = 30;
  if (kind === 'risk') filters.risk = ['high'];
  if (kind === 'dormant') filters.activity = ['dormant'];
  if (kind === 'new') {
    const now = new Date();
    const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    filters.registered = [ymd(new Date(now.getFullYear(), now.getMonth(), 1)), ymd(now)];
    advancedOpen.value = true;
  }
  search();
}

const statCards = computed(() => {
  const s = stats.value;
  return [
    { key: 'total' as const, label: '客户总数', value: s?.total },
    { key: 'new' as const, label: '本月新增', value: s?.new_this_month },
    { key: 'paid' as const, label: '付费客户', value: s?.paid },
    { key: 'trial' as const, label: '试用中', value: s?.trial },
    { key: 'expiring' as const, label: '30 天内到期', value: s?.expiring_30d },
    { key: 'risk' as const, label: '高风险', value: s?.high_risk },
    { key: 'dormant' as const, label: '沉睡', value: s?.dormant },
  ];
});

function onSortChange({ column, order }: { column: { columnKey?: string } | null; order: 'ascending' | 'descending' | null }) {
  const prop = sortColumnOf(column?.columnKey);
  sort.value = prop && order ? { prop, order: order === 'ascending' ? 'asc' : 'desc' } : null;
  search();
}

function onIncludeHidden() {
  void loadStats();
  search();
}

onMounted(() => {
  void loadOptions();
  void loadStats();
  void loadList();
});
</script>

<template>
  <ElCard class="card-wrapper" shadow="never">
    <div class="cc-page-head">
      <div>
        <h1 class="cc-page-title">客户中心</h1>
        <p class="cc-page-subtitle">
          全平台企业客户的套餐、活跃、搭建、健康分一览；点一行进入客户 360 详情。
          <span v-if="snapshotAt" class="cc-muted">快照时间 {{ formatTime(snapshotAt) }}</span>
        </p>
      </div>
      <div class="flex gap-8px">
        <!-- 导出：本波隐藏（需审批 + 脱敏，第二波） -->
        <ElButton title="健康分 / 活跃度 / 风险 / 潜力的计算规则与版本（改动需双人复核）" @click="emit('rules')">评分规则</ElButton>
        <ElButton :icon="Refresh" :loading="loading" @click="refreshAll">刷新</ElButton>
      </div>
    </div>

    <div class="cc-cards cc-stat-cards mb-14px">
      <div
        v-for="c in statCards"
        :key="c.key"
        class="cc-card"
        :class="{ 'is-clickable': c.key !== 'paid' }"
        :data-stat="c.key"
        :title="c.key === 'paid' ? '' : `点击筛选：${c.label}`"
        @click="quickFilter(c.key)"
      >
        <div class="cc-stat-label">{{ c.label }}</div>
        <div class="cc-stat-value">{{ statsFailed ? DASH : formatNum(c.value) }}</div>
      </div>
    </div>

    <div class="cc-toolbar">
      <ElInput v-model="filters.keyword" :prefix-icon="Search" clearable placeholder="企业名 / 企业号 / 编码" class="w-220px" @keyup.enter="search" @clear="search" />
      <ElSelect v-model="filters.edition" multiple collapse-tags clearable placeholder="版本" class="w-150px" @change="search">
        <ElOption v-for="e in options.editions" :key="e.code" :label="e.name" :value="e.code" />
      </ElSelect>
      <ElSelect v-model="filters.sub_status" multiple collapse-tags clearable placeholder="订阅状态" class="w-150px" @change="search">
        <ElOption v-for="(m, k) in SUB_STATUS" :key="k" :label="m.text" :value="k" />
      </ElSelect>
      <ElSelect v-model="filters.source" multiple collapse-tags clearable placeholder="来源" class="w-150px" @change="search">
        <ElOption v-for="(t, k) in SOURCE_LABELS" :key="k" :label="t" :value="k" />
      </ElSelect>
      <ElSelect v-model="filters.activity" multiple collapse-tags clearable placeholder="活跃度" class="w-150px" @change="search">
        <ElOption v-for="(m, k) in ACTIVITY" :key="k" :label="m.text" :value="k" />
      </ElSelect>
      <ElSelect v-model="filters.expire_within" clearable placeholder="到期区间" class="w-130px" @change="search">
        <ElOption v-for="d in [7, 30, 60, 90]" :key="d" :label="`${d} 天内到期`" :value="d" />
      </ElSelect>
      <ElBadge :value="advancedCount" :hidden="!advancedCount">
        <ElButton class="cc-advanced-toggle" @click="advancedOpen = !advancedOpen">{{ advancedOpen ? '收起筛选' : '更多筛选' }}</ElButton>
      </ElBadge>
      <ElButton type="primary" @click="search">查询</ElButton>
      <ElButton @click="resetFilters">重置</ElButton>
      <div class="flex-1" />
      <ElPopover placement="bottom-end" :width="300" trigger="click">
        <template #reference>
          <ElButton :icon="Operation" class="cc-column-config-btn">列配置</ElButton>
        </template>
        <div class="cc-column-config">
          <ElCheckboxGroup :model-value="visibleKeys" @change="onColumnsChange">
            <ElCheckbox v-for="c in LIST_COLUMNS" :key="c.key" :value="c.key" :disabled="c.fixed">{{ c.label }}</ElCheckbox>
          </ElCheckboxGroup>
          <div class="mt-8px text-right">
            <ElButton link type="primary" @click="resetColumns">恢复默认</ElButton>
          </div>
        </div>
      </ElPopover>
    </div>

    <div v-show="advancedOpen" class="cc-advanced">
      <ElForm label-width="96px" class="cc-advanced-form" @submit.prevent>
        <ElFormItem label="企业状态">
          <ElSelect v-model="filters.company_status" multiple collapse-tags clearable placeholder="全部">
            <ElOption v-for="(m, k) in COMPANY_STATUS" :key="k" :label="m.text" :value="k" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="服务商">
          <ElSelect v-model="filters.subject_id" clearable filterable placeholder="全部">
            <ElOption v-for="p in options.subjects" :key="p.id" :label="p.name" :value="p.id" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="流失风险">
          <ElSelect v-model="filters.risk" multiple collapse-tags clearable placeholder="全部">
            <ElOption v-for="(m, k) in LEVEL3" :key="k" :label="m.text" :value="k" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="标签">
          <ElSelect v-model="filters.tag_id" multiple collapse-tags clearable filterable placeholder="任一命中">
            <ElOption v-for="t in options.tags" :key="t.id" :label="t.name" :value="t.id" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="认证状态">
          <ElSelect v-model="filters.cert_status" clearable placeholder="全部">
            <ElOption v-for="(m, k) in CERT_STATUS" :key="k" :label="m.text" :value="k" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="行业">
          <ElSelect v-model="filters.industry" clearable filterable placeholder="全部">
            <ElOption v-for="x in options.industries" :key="x" :label="x" :value="x" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="地区">
          <ElSelect v-model="filters.region" clearable filterable placeholder="全部">
            <ElOption v-for="x in options.regions" :key="x" :label="x" :value="x" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="已装应用">
          <ElSelect v-model="filters.has_apps" clearable placeholder="全部">
            <ElOption label="有有效授权" value="1" />
            <ElOption label="没有" value="0" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="未结投诉">
          <ElSelect v-model="filters.has_open_complaints" clearable placeholder="全部">
            <ElOption label="有" value="1" />
            <ElOption label="没有" value="0" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="注册时间">
          <ElDatePicker v-model="filters.registered" type="daterange" value-format="YYYY-MM-DD" start-placeholder="开始" end-placeholder="结束" class="!w-240px" />
        </ElFormItem>
        <ElFormItem label="钱包余额(元)">
          <ElInputNumber v-model="filters.wallet_min" :min="0" :controls="false" placeholder="最低" class="!w-100px" />
          <span class="mx-6px">~</span>
          <ElInputNumber v-model="filters.wallet_max" :min="0" :controls="false" placeholder="最高" class="!w-100px" />
        </ElFormItem>
        <ElFormItem label="健康分">
          <div class="flex items-center gap-10px">
            <ElSwitch :model-value="!!filters.health" @update:model-value="(v) => (filters.health = v ? [0, 100] : null)" />
            <ElSlider v-if="filters.health" v-model="filters.health" range :min="0" :max="100" class="!w-200px" />
          </div>
        </ElFormItem>
        <ElFormItem label="隐藏企业">
          <ElSwitch v-model="filters.include_hidden" @change="onIncludeHidden" />
          <span class="cc-muted ml-8px">包含平台企业 / 沙箱 / 身份桥企业（默认隐藏）</span>
        </ElFormItem>
      </ElForm>
    </div>

    <ElTable
      v-loading="loading"
      :data="rows"
      border
      stripe
      class="cc-list-table"
      row-key="company_id"
      @row-click="(row: CustomerRow) => emit('open', row.company_id)"
      @sort-change="onSortChange"
    >
      <ElTableColumn label="企业" column-key="company" :min-width="col('company').minWidth" fixed="left" :sortable="sortable('company')">
        <template #default="{ row }">
          <div class="cc-company-cell">
            <span class="font-500">{{ row.name }}</span>
            <ElTag v-if="row.hidden_kind" size="small" type="info">{{ HIDDEN_KIND[row.hidden_kind] ?? row.hidden_kind }}</ElTag>
            <ElTooltip v-if="row.data_gaps?.length" :content="`这些数据源当次没取到：${row.data_gaps.join('、')}`" placement="top">
              <span class="cc-gap-dot" />
            </ElTooltip>
          </div>
          <div class="cc-muted">ID {{ row.company_id }}<template v-if="row.code"> · {{ row.code }}</template></div>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('company_status')" label="状态" column-key="company_status" :width="col('company_status').width" :sortable="sortable('company_status')">
        <template #default="{ row }">
          <ElTag size="small" :type="labelOf(COMPANY_STATUS, row.company_status).type">{{ labelOf(COMPANY_STATUS, row.company_status).text }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('edition')" label="版本 / 周期" column-key="edition" :width="col('edition').width" :sortable="sortable('edition')">
        <template #default="{ row }">
          {{ row.edition_name || row.edition_code || DASH }}
          <div class="cc-muted">{{ cycleText(row.cycle) }} · {{ row.is_paid ? '付费' : row.is_trial ? '试用' : '未付费' }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('sub_status')" label="订阅" column-key="sub_status" :width="col('sub_status').width" :sortable="sortable('sub_status')">
        <template #default="{ row }">
          <ElTag size="small" :type="labelOf(SUB_STATUS, row.sub_status).type">{{ labelOf(SUB_STATUS, row.sub_status).text }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('expires_at')" label="到期" column-key="expires_at" :width="col('expires_at').width" :sortable="sortable('expires_at')">
        <template #default="{ row }">
          {{ row.expires_at ? formatDate(row.expires_at) : '永不过期' }}
          <div v-if="row.expires_at" class="cc-muted" :class="{ 'text-danger': (row.days_left ?? 99) <= 30 }">{{ daysLeftText(row.days_left, row.expires_at) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('wallet_balance_cents')" label="钱包余额" column-key="wallet_balance_cents" :width="col('wallet_balance_cents').width" align="right" :sortable="sortable('wallet_balance_cents')">
        <template #default="{ row }"><span class="cc-money" :title="row.wallet_balance_cents === null ? '数据暂缺' : ''">{{ formatCents(row.wallet_balance_cents) }}</span></template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('members')" label="成员(30天活跃/总)" column-key="members" :width="col('members').width" align="right" :sortable="sortable('members')">
        <template #default="{ row }">{{ formatNum(row.members_active_30d) }} / {{ formatNum(row.members_total) }}</template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('active_days_30d')" label="30天活跃天数" column-key="active_days_30d" :width="col('active_days_30d').width" align="right" :sortable="sortable('active_days_30d')">
        <template #default="{ row }"><span :title="row.active_days_30d === null ? '数据暂缺' : ''">{{ formatNum(row.active_days_30d) }}</span></template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('last_active_at')" label="最近活跃" column-key="last_active_at" :width="col('last_active_at').width" :sortable="sortable('last_active_at')">
        <template #default="{ row }">{{ formatTime(row.last_active_at) }}</template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('build')" label="系统/表单/记录" column-key="build" :width="col('build').width" align="right">
        <template #default="{ row }">{{ formatNum(row.systems) }} / {{ formatNum(row.forms_total) }} / {{ formatNum(row.records_total) }}</template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('ai_points_month')" label="AI 点(本月)" column-key="ai_points_month" :width="col('ai_points_month').width" align="right" :sortable="sortable('ai_points_month')">
        <template #default="{ row }"><span :title="row.ai_points_month === null ? '数据暂缺' : ''">{{ formatNum(row.ai_points_month) }}</span></template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('storage_mb')" label="存储" column-key="storage_mb" :width="col('storage_mb').width" align="right" :sortable="sortable('storage_mb')">
        <template #default="{ row }">{{ formatMb(row.storage_mb) }}</template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('source')" label="来源" column-key="source" :width="col('source').width">
        <template #default="{ row }">{{ sourceText(row.source) }}</template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('subject_name')" label="服务商" column-key="subject_name" :width="col('subject_name').width" show-overflow-tooltip>
        <template #default="{ row }">{{ row.subject_name || DASH }}</template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('health_score')" label="健康分" column-key="health_score" :width="col('health_score').width" align="center" :sortable="sortable('health_score')">
        <template #default="{ row }">
          <span class="cc-health" :class="`cc-health--${healthLevel(row.health_score, row.health_color)}`" :title="row.health_color === 'gray' ? '数据不足' : ''">
            {{ row.health_score ?? DASH }}
          </span>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('risk')" label="风险" column-key="risk" :min-width="col('risk').minWidth" :sortable="sortable('risk')">
        <template #default="{ row }">
          <div class="cc-tags">
            <ElTag v-if="row.risk" size="small" :type="labelOf(LEVEL3, row.risk).type">{{ labelOf(LEVEL3, row.risk).text }}风险</ElTag>
            <ElTag v-for="r in row.risk_reasons ?? []" :key="r" size="small" type="warning" effect="plain">{{ riskReasonText(r) }}</ElTag>
          </div>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('follower_names')" label="跟进人" column-key="follower_names" :width="col('follower_names').width">
        <template #default="{ row }">{{ row.follower_names?.length ? row.follower_names.join('、') : DASH }}</template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('activity')" label="活跃度" column-key="activity" :width="col('activity').width" :sortable="sortable('activity')">
        <template #default="{ row }">
          <ElTag size="small" :type="labelOf(ACTIVITY, row.activity).type">{{ labelOf(ACTIVITY, row.activity).text }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('potential')" label="付费潜力" column-key="potential" :width="col('potential').width">
        <template #default="{ row }">
          <ElTag size="small" :type="labelOf(POTENTIAL, row.potential).type">{{ labelOf(POTENTIAL, row.potential).text }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('tags')" label="标签" column-key="tags" :min-width="col('tags').minWidth">
        <template #default="{ row }">
          <div class="cc-tags">
            <ElTag v-for="t in row.tags ?? []" :key="t.id" size="small">{{ t.name }}</ElTag>
            <span v-if="!row.tags?.length" class="cc-muted">{{ DASH }}</span>
          </div>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('cert_status')" label="认证" column-key="cert_status" :width="col('cert_status').width">
        <template #default="{ row }">
          <ElTag size="small" effect="plain" :type="labelOf(CERT_STATUS, row.cert_status).type">{{ labelOf(CERT_STATUS, row.cert_status).text }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('licenses_active')" label="有效授权" column-key="licenses_active" :width="col('licenses_active').width" align="right" :sortable="sortable('licenses_active')">
        <template #default="{ row }">{{ formatNum(row.licenses_active) }}</template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('complaints_open')" label="未结投诉" column-key="complaints_open" :width="col('complaints_open').width" align="right" :sortable="sortable('complaints_open')">
        <template #default="{ row }">{{ formatNum(row.complaints_open) }}</template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('registered_at')" label="注册时间" column-key="registered_at" :width="col('registered_at').width" :sortable="sortable('registered_at')">
        <template #default="{ row }">{{ formatDate(row.registered_at) }}</template>
      </ElTableColumn>
      <ElTableColumn v-if="shown('industry')" label="行业 / 地区" column-key="industry" :width="col('industry').width">
        <template #default="{ row }">{{ row.industry || DASH }} / {{ row.region || DASH }}</template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="80" fixed="right">
        <template #default="{ row }">
          <ElButton link type="primary" @click.stop="emit('open', row.company_id)">详情</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>

    <div class="cc-pager">
      <ElPagination
        v-model:current-page="page"
        v-model:page-size="pageSize"
        :total="total"
        :page-sizes="[20, 50, 100]"
        layout="total, sizes, prev, pager, next"
        background
        @current-change="loadList"
        @size-change="search"
      />
    </div>
  </ElCard>
</template>

<style scoped lang="scss">
.cc-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-bottom: 10px;
}

.cc-advanced {
  margin-bottom: 10px;
  padding: 12px 12px 0;
  border: 1px dashed var(--el-border-color);
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
}

.cc-advanced-form {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(330px, 1fr));
  column-gap: 12px;
}

.cc-column-config :deep(.el-checkbox-group) {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.cc-company-cell {
  display: flex;
  align-items: center;
  gap: 6px;
}

.cc-gap-dot {
  display: inline-block;
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--el-text-color-placeholder);
}

.cc-list-table :deep(.el-table__row) {
  cursor: pointer;
}

.text-danger {
  color: var(--el-color-danger);
}

.cc-pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}
</style>
