<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { ElAlert, ElButton, ElCard, ElDatePicker, ElInput, ElInputNumber, ElOption, ElPagination, ElSelect, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { type OpsMe, fetchOpsMe } from '@/service/api/ops';
import { fetchSystemTrash } from '@/service/api/system-trash';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import TrashActionDialog, { type TrashDialogMode } from './components/trash-action-dialog.vue';
import TrashReviewDrawer from './components/trash-review-drawer.vue';
import {
  DASH,
  PERM_EDIT,
  PERM_REQUEST_APPROVE,
  PERM_REQUEST_VIEW,
  STATUS_OPTIONS,
  type TrashFilters,
  type TrashRow,
  type TrashSort,
  bannerText,
  buildQuery,
  canRequest,
  count,
  daysLeft,
  emptyFilters,
  filesText,
  filterError,
  hasFilters,
  pendingText,
  statusMeta,
  timeText,
} from './system-trash-model';

/**
 * 平台管理 → 企业客户 → 已删除系统留底（契约 product/60 §3.2）。
 * 客户彻底删除系统后留底的清单；找回、延长保留走客户运维单的双人审批，改保留期二次验证后立即生效。
 * 按钮按 /ops/me 的权限点显示，真正的判定在网关和 custops。
 */
defineOptions({ name: 'PlatformSystemTrash' });

const loading = ref(false);
const loaded = ref(false);
const error = ref('');
const rows = ref<TrashRow[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(20);
const sort = ref<TrashSort>('expires_at');
const months = ref<number | null>(null);
const purgeEnabled = ref<boolean | null>(null);

const filters = reactive<TrashFilters>(emptyFilters());
/** 真正查询用的条件：翻页、排序时不会带上还没点「查询」的输入 */
const applied = ref<TrashFilters>(emptyFilters());
const filterTip = ref('');

const banner = computed(() => bannerText(months.value, purgeEnabled.value));
const emptyText = computed(() => {
  if (error.value) return '没有加载出来';
  if (!loaded.value) return ' ';
  return hasFilters(applied.value) ? '没有符合条件的记录' : '目前没有客户删除过系统';
});

let seq = 0;
async function load() {
  const mine = ++seq;
  loading.value = true;
  try {
    const r = await fetchSystemTrash(buildQuery(applied.value, page.value, pageSize.value, sort.value));
    if (mine !== seq) return;
    months.value = r.months;
    purgeEnabled.value = r.purge_enabled;
    total.value = r.total;
    error.value = '';
    loaded.value = true;
    const lastPage = Math.max(1, Math.ceil(r.total / pageSize.value));
    if (!r.items.length && page.value > lastPage) {
      page.value = lastPage;
      await load();
      return;
    }
    rows.value = r.items;
  } catch (e) {
    if (mine !== seq) return;
    rows.value = [];
    total.value = 0;
    error.value = jdy2ErrorMessage(e, '留底列表没有加载出来');
  } finally {
    if (mine === seq) loading.value = false;
  }
}

function search() {
  filterTip.value = filterError(filters) ?? '';
  if (filterTip.value) return;
  applied.value = { ...filters };
  page.value = 1;
  void load();
}

function reset() {
  Object.assign(filters, emptyFilters());
  search();
}

function onPageSize() {
  page.value = 1;
  void load();
}

function onSort({ prop, order }: { prop: string | null; order: 'ascending' | 'descending' | null }) {
  const key = prop === 'deleted_at' ? 'deleted_at' : 'expires_at';
  if (!order) sort.value = 'expires_at';
  else sort.value = order === 'descending' ? `-${key}` : key;
  page.value = 1;
  void load();
}

// ---------------- 权限 ----------------
const me = ref<OpsMe | null>(null);
const meError = ref('');
const has = (p: string) => Boolean(me.value?.active && (me.value.is_super || me.value.perms?.includes(p)));
const canEdit = computed(() => has(PERM_EDIT));
const canApprove = computed(() => has(PERM_REQUEST_APPROVE));
const canViewRequests = computed(() => canApprove.value || has(PERM_REQUEST_VIEW));

async function loadMe() {
  try {
    me.value = await fetchOpsMe();
    meError.value = '';
  } catch (e) {
    me.value = null;
    meError.value = jdy2ErrorMessage(e, '没查到你的权限');
  }
}

// ---------------- 操作 ----------------
const dialog = ref(false);
const mode = ref<TrashDialogMode>('recover');
const current = ref<TrashRow | null>(null);
const drawer = ref(false);
const drawerRow = ref<TrashRow | null>(null);

function openDialog(m: TrashDialogMode, row: TrashRow | null = null) {
  mode.value = m;
  current.value = row;
  dialog.value = true;
}

function openDrawer(row: TrashRow | null = null) {
  drawerRow.value = row;
  drawer.value = true;
}

onMounted(() => {
  void load();
  void loadMe();
});
</script>

<template>
  <div class="system-trash">
    <ElCard shadow="never">
      <div class="system-trash__head">
        <h2 class="system-trash__title">已删除系统留底</h2>
        <div class="system-trash__head-actions">
          <ElButton v-if="canViewRequests" @click="openDrawer()">查看审批</ElButton>
          <ElButton v-if="canEdit" @click="openDialog('settings')">改保留期</ElButton>
        </div>
      </div>

      <ElAlert v-if="loaded" class="system-trash__banner" :type="banner.type" :closable="false" :title="banner.text" />
      <ElAlert v-if="meError" class="mb-12px" type="warning" :closable="false" :title="`${meError}，操作按钮先不显示。`">
        <ElButton size="small" @click="loadMe">重新查权限</ElButton>
      </ElAlert>

      <form class="system-trash__filters" @submit.prevent="search">
        <label class="system-trash__field">
          <span>企业</span>
          <ElInput v-model="filters.company" clearable maxlength="100" placeholder="名称或编号" />
        </label>
        <label class="system-trash__field">
          <span>系统名称</span>
          <ElInput v-model="filters.name" clearable maxlength="100" placeholder="输入几个字就行" />
        </label>
        <label class="system-trash__field">
          <span>删除人</span>
          <ElInput v-model="filters.deleted_by" clearable maxlength="100" placeholder="姓名或编号" />
        </label>
        <label class="system-trash__field">
          <span>状态</span>
          <ElSelect v-model="filters.status" clearable placeholder="全部" value-on-clear="">
            <ElOption v-for="o in STATUS_OPTIONS" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </label>
        <div class="system-trash__field">
          <span>删除时间</span>
          <ElDatePicker v-model="filters.deleted_range" type="daterange" value-format="YYYY-MM-DD" start-placeholder="从哪天" end-placeholder="到哪天" unlink-panels />
        </div>
        <div class="system-trash__field">
          <span>还剩几天到期</span>
          <div class="system-trash__days">
            <ElInputNumber v-model="filters.days_left_min" :controls="false" :precision="0" :value-on-clear="null" placeholder="最少" aria-label="最少剩几天" />
            <i>到</i>
            <ElInputNumber v-model="filters.days_left_max" :controls="false" :precision="0" :value-on-clear="null" placeholder="最多" aria-label="最多剩几天" />
          </div>
        </div>
        <div class="system-trash__buttons">
          <ElButton type="primary" native-type="submit">查询</ElButton>
          <ElButton @click="reset">清空</ElButton>
        </div>
      </form>
      <div v-if="filterTip" class="system-trash__tip">{{ filterTip }}</div>

      <ElAlert v-if="error" class="mb-12px" type="error" :closable="false" :title="error">
        <ElButton size="small" @click="load">重新加载</ElButton>
      </ElAlert>

      <ElTable v-loading="loading" :data="rows" :default-sort="{ prop: 'expires_at', order: 'ascending' }" :empty-text="emptyText" @sort-change="onSort">
        <ElTableColumn label="企业" min-width="130">
          <template #default="{ row }">
            <div class="system-trash__name" :title="row.company_name ?? ''">{{ row.company_name ?? DASH }}</div>
            <div class="system-trash__sub">编号 {{ row.company_code ?? row.company_id ?? DASH }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="系统" min-width="130">
          <template #default="{ row }">
            <div class="system-trash__name" :title="row.name ?? ''">{{ row.name ?? DASH }}</div>
            <div class="system-trash__sub">编号 {{ row.system_id ?? DASH }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="删除时间" prop="deleted_at" sortable="custom" width="150">
          <template #default="{ row }">
            <div>{{ timeText(row.deleted_at) }}</div>
            <div class="system-trash__sub system-trash__name" :title="row.deleted_by_name ?? ''">
              {{ row.deleted_by_name ?? (row.deleted_by === null ? '没查到是谁删的' : `用户 ${row.deleted_by}`) }}
            </div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="里面有什么" width="150">
          <template #default="{ row }">
            <div>栏目 {{ count(row.column_count) }} · 表单 {{ count(row.form_count) }}</div>
            <div>记录 {{ count(row.record_count) }} 条</div>
            <div class="system-trash__sub">附件 {{ filesText(row) }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="到期日" prop="expires_at" sortable="custom" width="115">
          <template #default="{ row }">
            <div>{{ timeText(row.expires_at).slice(0, 10) }}</div>
            <div v-if="daysLeft(row)" class="system-trash__sub" :class="{ 'is-urgent': daysLeft(row)?.urgent }">{{ daysLeft(row)?.text }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="180">
          <template #default="{ row }">
            <ElTag size="small" :type="statusMeta(row).type">{{ statusMeta(row).text }}</ElTag>
            <template v-if="row.pending_request">
              <div class="system-trash__sub">{{ pendingText(row) }}</div>
              <div class="system-trash__sub">
                {{ row.pending_request.requested_by_name ?? '' }} {{ row.pending_request.requested_at ? `${timeText(row.pending_request.requested_at)} 提交` : '' }}
              </div>
            </template>
          </template>
        </ElTableColumn>
        <ElTableColumn v-if="canEdit || canViewRequests" label="操作" width="200">
          <template #default="{ row }">
            <template v-if="canEdit && canRequest(row)">
              <ElButton link type="primary" @click="openDialog('recover', row)">找回</ElButton>
              <ElButton link type="primary" @click="openDialog('extend', row)">延长保留</ElButton>
            </template>
            <ElButton v-if="canViewRequests && row.trash_id !== null" link @click="openDrawer(row)">审批进度</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>

      <div class="system-trash__pager">
        <ElPagination
          v-model:current-page="page"
          v-model:page-size="pageSize"
          :total="total"
          :page-sizes="[20, 50, 100]"
          layout="total, sizes, prev, pager, next"
          :pager-count="5"
          @current-change="load"
          @size-change="onPageSize"
        />
      </div>
    </ElCard>

    <TrashActionDialog v-model="dialog" :mode="mode" :row="current" :current-months="months" @done="load" @stale="load" />
    <TrashReviewDrawer v-model="drawer" :row="drawerRow" :can-approve="canApprove" @changed="load" />
  </div>
</template>

<style scoped>
.system-trash__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 12px;
}

.system-trash__title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
}

.system-trash__head-actions,
.system-trash__buttons {
  display: flex;
  gap: 8px;
}

.system-trash__head-actions :deep(.el-button + .el-button),
.system-trash__buttons :deep(.el-button + .el-button) {
  margin-left: 0;
}

.system-trash__banner {
  margin-bottom: 12px;
}

.system-trash__filters {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(230px, 100%), 1fr));
  align-items: end;
  gap: 10px 12px;
  margin-bottom: 12px;
}

.system-trash__field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.system-trash__field > span {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.system-trash__field :deep(.el-date-editor) {
  width: 100%;
  min-width: 0;
}

.system-trash__days {
  display: flex;
  align-items: center;
  gap: 6px;
}

.system-trash__days :deep(.el-input-number) {
  flex: 1;
  width: 0;
}

.system-trash__days i {
  font-style: normal;
}

.system-trash__tip {
  margin: -4px 0 12px;
  font-size: 13px;
  color: var(--el-color-danger);
}

.system-trash :deep(.el-table .cell) {
  padding: 0 8px;
}

.system-trash__name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.system-trash__sub {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.system-trash__sub.is-urgent {
  color: var(--el-color-danger);
}

.system-trash__pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
  overflow-x: auto;
}
</style>
