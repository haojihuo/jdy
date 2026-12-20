<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElEmpty,
  ElInput,
  ElOption,
  ElPagination,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  LogApiError,
  type LogRow,
  type LogScope,
  type TenantLogContext,
  type TenantLogKind,
  fetchPlatformLogs,
  fetchTenantLogs,
} from '@/service/api/log-center';
import LogDetailDrawer from './log-detail-drawer.vue';
import LogExportDialog from './log-export-dialog.vue';
import LogExportDrawer from './log-export-drawer.vue';
import {
  ACCESS_ENDPOINT_LABEL,
  type ColumnDef,
  type FilterField,
  LEVEL_LABEL,
  LOGIN_EVENT_LABEL,
  LOGIN_METHOD_LABEL,
  PLATFORM_COLUMNS,
  PLATFORM_FILTERS,
  RESULT_LABEL,
  SEVERITY_LABEL,
  SIDE_LABEL,
  TENANT_COLUMNS,
  TENANT_FILTERS,
  actionText,
  fmtAt,
  fmtCents,
  label,
  resultTagType,
  severityTagType,
  shortJson,
  targetText,
} from './log-center-dict';

/**
 * 日志查询页（平台端 6 页、企业端 4 页共用）：筛选 + 时间范围 + 表格 + 分页 + 详情 + 导出（L2）+ 我的导出。
 *
 * 平台端：kind = log-service 查询类别（login / audit / events / security / access）；columns / filters 默认同 kind，AI 页用 ai。
 *   路由 query 里同名参数（company_id、user_id、ip…）会预填进筛选（客户中心「日志」页签、时间线跳过来时用）。
 * 企业端：kind = login / my-login / audit / platform-ops；范围由网关强制，前端只决定显示。
 *   context（tier / days / can）由页面先取好传进来：免费版限制日期选择、按 can.export 显示导出按钮。
 */
defineOptions({ name: 'LogQueryPage' });

const props = withDefaults(
  defineProps<{
    scope: LogScope;
    kind: string;
    title: string;
    desc?: string;
    columnsKey?: string;
    filtersKey?: string;
    /** 导出类别；不给 = 不能导出 */
    exportKind?: string;
    exportLabel?: string;
    /** 筛选初值（如 AI 页 type=ai.*） */
    defaults?: Record<string, string>;
    context?: TenantLogContext | null;
    /** 表格上方提示 */
    hint?: string;
  }>(),
  { desc: '', columnsKey: '', filtersKey: '', exportKind: '', exportLabel: '', defaults: () => ({}), context: null, hint: '' },
);

const route = useRoute();
const router = useRouter();

const colKey = computed(() => props.columnsKey || props.kind);
const columns = computed<ColumnDef[]>(() => (props.scope === 'platform' ? PLATFORM_COLUMNS : TENANT_COLUMNS)[colKey.value] ?? []);
const fields = computed<FilterField[]>(() => {
  const all = (props.scope === 'platform' ? PLATFORM_FILTERS : TENANT_FILTERS)[props.filtersKey || colKey.value] ?? [];
  return props.scope === 'tenant' && !props.context?.is_admin ? all.filter((f) => !f.adminOnly) : all;
});

const form = reactive<Record<string, string>>({});
const range = ref<[string, string] | null>(null);
const page = ref(1);
const perPage = ref(20);
const rows = ref<LogRow[]>([]);
const total = ref(0);
const loading = ref(false);
const error = ref<LogApiError | null>(null);
const detail = ref<LogRow | null>(null);
const exportOpen = ref(false);
const drawerOpen = ref(false);
/** 最近一次成功查询用的条件（导出用这一份，而不是表单里还没点「查询」的值） */
const applied = ref<Record<string, unknown>>({});

const upgrade = computed(() => error.value?.code === 'FEATURE_NOT_IN_PLAN');
const canExport = computed(() => {
  if (!props.exportKind) return false;
  return props.scope === 'platform' || Boolean(props.context?.can.export);
});
const minDate = computed(() => {
  if (props.scope !== 'tenant' || !props.context) return null;
  return Date.now() - props.context.days * 86400 * 1000;
});

function disabledDate(d: Date) {
  if (d.getTime() > Date.now() + 86400 * 1000) return true;
  return minDate.value !== null && d.getTime() < minDate.value - 86400 * 1000;
}

function initForm() {
  fields.value.forEach((f) => {
    form[f.key] = props.defaults[f.key] ?? '';
  });
  Object.entries(props.defaults).forEach(([k, v]) => {
    if (!(k in form)) form[k] = v;
  });
  // 路由 query 预填（只认筛选里有的键）
  fields.value.forEach((f) => {
    const v = route.query[f.key];
    if (typeof v === 'string' && v !== '') form[f.key] = v;
  });
  const from = route.query.from;
  const to = route.query.to;
  if (typeof from === 'string' && typeof to === 'string' && from && to) range.value = [from, to];
}

function params(): Record<string, unknown> {
  const p: Record<string, unknown> = { ...form };
  if (range.value) {
    p.from = range.value[0];
    p.to = range.value[1];
  }
  return p;
}

async function load() {
  loading.value = true;
  error.value = null;
  const p = params();
  try {
    const res =
      props.scope === 'platform'
        ? await fetchPlatformLogs(props.kind, { ...p, page: page.value, per_page: perPage.value })
        : await fetchTenantLogs(props.kind as TenantLogKind, { ...p, page: page.value, per_page: perPage.value });
    rows.value = res.items;
    total.value = res.total;
    applied.value = p;
  } catch (e) {
    rows.value = [];
    total.value = 0;
    error.value = e instanceof LogApiError ? e : new LogApiError((e as Error).message || '加载失败', 'UNKNOWN', 0);
  } finally {
    loading.value = false;
  }
}

function search() {
  page.value = 1;
  void load();
}

function reset() {
  Object.keys(form).forEach((k) => {
    form[k] = props.defaults[k] ?? '';
  });
  range.value = null;
  search();
}

function onSize(n: number) {
  perPage.value = n;
  search();
}

function openTimeline(row: LogRow) {
  const cid = row.company_id;
  const uid = row.user_id ?? row.actor_user_id;
  const query: Record<string, string> = {};
  if (cid) query.company_id = String(cid);
  if (uid) query.user_id = String(uid);
  void router.push({ name: 'platform-manage_log-timeline', query }).catch(() => undefined);
}

function cell(col: ColumnDef, row: LogRow): string {
  const v = row[col.key];
  switch (col.render) {
    case 'at':
      return fmtAt(v);
    case 'method':
      return label(LOGIN_METHOD_LABEL, v);
    case 'event':
      return label(LOGIN_EVENT_LABEL, v);
    case 'side':
      return label(SIDE_LABEL, v);
    case 'level':
      return label(LEVEL_LABEL, v);
    case 'endpoint':
      return label(ACCESS_ENDPOINT_LABEL, v);
    case 'action':
      return actionText(v);
    case 'json':
      return shortJson(v);
    case 'target':
      return targetText(row);
    case 'cents':
      return v === null || v === undefined ? '—' : fmtCents(v);
    case 'actor':
      return row.actor_name || (row.actor_user_id ? `#${row.actor_user_id}` : '—');
    default:
      return v === null || v === undefined || v === '' ? '—' : String(v);
  }
}

const kindLabels = computed<Record<string, string>>(() => ({ [props.exportKind]: props.exportLabel || props.title }));

onMounted(() => {
  initForm();
  void load();
});

defineExpose({ reload: load });
</script>

<template>
  <div class="h-full overflow-auto p-4 log-query-page">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <div>
        <div class="text-16px font-600">{{ title }}</div>
        <div v-if="desc" class="text-12px text-[var(--el-text-color-secondary)]">{{ desc }}</div>
      </div>
      <div class="flex gap-2">
        <slot name="actions" />
        <ElButton v-if="canExport" class="log-export-btn" :disabled="upgrade" @click="exportOpen = true">导出</ElButton>
        <ElButton v-if="canExport" @click="drawerOpen = true">我的导出</ElButton>
      </div>
    </div>

    <slot name="banner" />
    <ElAlert v-if="hint" type="info" :title="hint" :closable="false" class="mb-3" />

    <div class="mb-3 flex flex-wrap items-center gap-2 log-filter-bar">
      <ElDatePicker
        v-model="range"
        type="datetimerange"
        value-format="YYYY-MM-DD HH:mm:ss"
        start-placeholder="开始（默认最近 7 天）"
        end-placeholder="结束"
        :disabled-date="disabledDate"
        style="width: 340px"
      />
      <template v-for="f in fields" :key="f.key">
        <ElSelect
          v-if="f.type === 'select'"
          v-model="form[f.key]"
          clearable
          :placeholder="f.label"
          :style="{ width: `${f.width ?? 120}px` }"
          :class="`log-filter-${f.key}`"
        >
          <ElOption v-for="o in f.options" :key="o.value" :label="o.label" :value="o.value" />
        </ElSelect>
        <ElInput
          v-else
          v-model="form[f.key]"
          clearable
          :placeholder="f.placeholder ? `${f.label}：${f.placeholder}` : f.label"
          :style="{ width: `${f.width ?? 140}px` }"
          :class="`log-filter-${f.key}`"
          @keyup.enter="search"
        />
      </template>
      <ElButton type="primary" class="log-search-btn" @click="search">查询</ElButton>
      <ElButton @click="reset">重置</ElButton>
    </div>

    <ElEmpty v-if="upgrade" :image-size="90" class="log-upgrade">
      <template #description>
        <div class="font-600">{{ error?.message }}</div>
        <div class="mt-4px text-12px text-[var(--el-text-color-secondary)]">
          免费版只能查看最近 {{ context?.basic_days ?? 7 }} 天的登录日志；完整版可查看 {{ context?.full_days ?? 90 }} 天，并开放操作日志、平台操作记录与导出。
        </div>
      </template>
      <ElButton type="primary" @click="router.push({ name: 'plan-center' }).catch(() => undefined)">了解套餐</ElButton>
    </ElEmpty>
    <template v-else>
      <ElAlert v-if="error" type="error" :title="error.message" :closable="false" class="mb-3 log-error" />
      <ElTable v-loading="loading" :data="rows" size="small" border stripe class="log-table" empty-text="没有符合条件的记录">
        <ElTableColumn
          v-for="col in columns"
          :key="col.key"
          :label="col.label"
          :width="col.width"
          :min-width="col.minWidth"
          show-overflow-tooltip
        >
          <template #default="{ row }">
            <ElTag v-if="col.render === 'result'" size="small" :type="resultTagType(row[col.key])">{{ label(RESULT_LABEL, row[col.key]) }}</ElTag>
            <ElTag v-else-if="col.render === 'severity'" size="small" :type="severityTagType(row[col.key])">
              {{ label(SEVERITY_LABEL, row[col.key]) }}
            </ElTag>
            <span v-else>{{ cell(col, row) }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="" width="96" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click="detail = row">详情</ElButton>
            <ElButton
              v-if="scope === 'platform' && (row.company_id || row.user_id || row.actor_user_id)"
              link
              type="primary"
              title="看这家企业 / 这个用户的时间线"
              @click="openTimeline(row)"
            >
              线
            </ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
      <ElPagination
        v-model:current-page="page"
        class="mt-10px justify-end"
        :page-size="perPage"
        :page-sizes="[20, 50, 100]"
        :total="total"
        layout="total, sizes, prev, pager, next"
        @current-change="load"
        @size-change="onSize"
      />
    </template>

    <LogDetailDrawer :row="detail" @close="detail = null" />
    <LogExportDialog
      v-if="canExport"
      v-model="exportOpen"
      :scope="scope"
      :kind="exportKind"
      :kind-label="exportLabel || title"
      :filters="applied"
      :total="total"
      @created="drawerOpen = true"
    />
    <LogExportDrawer v-if="canExport" v-model="drawerOpen" :scope="scope" :kind-labels="kindLabels" />
  </div>
</template>
