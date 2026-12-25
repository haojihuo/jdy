<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { ElAlert, ElButton, ElCheckbox, ElInput, ElInputNumber, ElMessage, ElOption, ElPagination, ElSelect, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { fetchCases } from '@/service/api/data-release';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { CASE_ACTIONS, type CaseAction, type CaseFilters, type CasePage, type CaseRow, DASH, STATUS_TEXT, caseQuery, companyText, dataText, emptyFilters, filterError, holdText, leftText, nextText, noticeSummary, statusText, toCsv } from '../data-release-model';

defineProps<{ canEdit: boolean }>();
const emit = defineEmits<{ act: [action: CaseAction, row: CaseRow]; open: [row: CaseRow] }>();

const EDITIONS = [['BASIC', '基础版'], ['PRO', '专业版'], ['FLAGSHIP', '旗舰版']];
const filters = reactive<CaseFilters>(emptyFilters());
const applied = ref<CaseFilters>(emptyFilters());
const tip = ref('');
const data = ref<CasePage | null>(null);
const error = ref('');
const loading = ref(false);
const page = ref(1);
const per = ref(20);
const exporting = ref(false);

let seq = 0;
async function load() {
  const mine = ++seq;
  loading.value = true;
  try {
    const r = await fetchCases(caseQuery(applied.value, page.value, per.value));
    if (mine !== seq) return;
    const last = Math.max(1, Math.ceil(r.total / per.value));
    if (!r.items.length && page.value > last) {
      page.value = last;
      await load();
      return;
    }
    data.value = r;
    error.value = '';
  } catch (e) {
    if (mine !== seq) return;
    data.value = null;
    error.value = jdy2ErrorMessage(e, '清单没有加载出来');
  } finally {
    if (mine === seq) loading.value = false;
  }
}
function search() {
  tip.value = filterError(filters) ?? '';
  if (tip.value) return;
  applied.value = { ...filters, days_max: filters.days_max ?? null };
  page.value = 1;
  void load();
}
function quick(o: Partial<CaseFilters>) {
  Object.assign(filters, emptyFilters(), o);
  search();
}

async function exportCsv() {
  if (exporting.value) return;
  exporting.value = true;
  try {
    const all: CaseRow[] = [];
    let total = 0;
    for (let p = 1; p <= 50; p += 1) {
      const r = await fetchCases(caseQuery(applied.value, p, 100));
      all.push(...r.items);
      total = r.total;
      if (!r.items.length || all.length >= r.total) break;
    }
    if (!all.length) {
      ElMessage.warning('没有可以导出的企业');
      return;
    }
    const url = URL.createObjectURL(new Blob([toCsv(all)], { type: 'text/csv;charset=utf-8' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = '待释放企业清单.csv';
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    if (all.length < total) ElMessage.warning(`只导出了前 ${all.length} 家，一共 ${total} 家，请加条件分次导出`);
    else ElMessage.success(`已导出 ${all.length} 家`);
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '没有导出成功'));
  } finally {
    exporting.value = false;
  }
}

const cards = [
  { key: 'buffer', label: '缓冲中', to: { status: 'BUFFER' } },
  { key: 'kept', label: '已冻结', to: { status: 'KEPT' } },
  { key: 'purge_soon', label: '7 天内要清除', to: { status: 'KEPT', days_max: 7 } },
  { key: 'held', label: '被挡住', to: { held: true } },
] as const;
const actionsOf = (row: CaseRow) => CASE_ACTIONS.filter((a) => row.can.includes(a.key));

onMounted(load);
defineExpose({ reload: load });
</script>

<template>
  <div>
    <div class="cases__cards">
      <button v-for="c in cards" :key="c.key" type="button" class="cases__card" @click="quick(c.to)">
        <b>{{ data?.summary[c.key] ?? DASH }}</b><span>{{ c.label }}</span>
      </button>
    </div>
    <form class="cases__filters" @submit.prevent="search">
      <ElSelect v-model="filters.status" clearable value-on-clear="" placeholder="全部阶段" aria-label="阶段">
        <ElOption v-for="(t, k) in STATUS_TEXT" :key="k" :value="k" :label="t" />
      </ElSelect>
      <ElSelect v-model="filters.edition" clearable value-on-clear="" placeholder="全部原版本" aria-label="原版本">
        <ElOption v-for="[k, t] in EDITIONS" :key="k" :value="k" :label="t" />
      </ElSelect>
      <ElInputNumber v-model="filters.days_max" :min="0" :max="999" :precision="0" :controls="false" :value-on-clear="null" placeholder="几天内到日" aria-label="几天内到日" />
      <ElInput v-model="filters.company_id" clearable maxlength="10" placeholder="企业编号" aria-label="企业编号" />
      <ElCheckbox v-model="filters.held" label="只看被挡住的" />
      <span class="cases__btns">
        <ElButton type="primary" native-type="submit">查询</ElButton>
        <ElButton @click="quick({})">清空</ElButton>
        <ElButton :loading="exporting" @click="exportCsv">导出清单</ElButton>
      </span>
    </form>
    <div v-if="tip" class="cases__tip">{{ tip }}</div>
    <ElAlert v-if="error" class="mb-12px" type="error" :closable="false" :title="error"><ElButton size="small" @click="load">重新加载</ElButton></ElAlert>

    <ElTable v-loading="loading" :data="data?.items ?? []" :empty-text="error ? '没有加载出来' : data ? '没有符合条件的企业' : ' '">
      <ElTableColumn label="企业" min-width="150" align="left">
        <template #default="{ row }">
          <button type="button" class="cases__name" :title="companyText(row)" @click="emit('open', row)">{{ companyText(row) }}</button>
          <div class="cases__sub">{{ row.edition ?? DASH }} · {{ row.expired_on ?? DASH }} 到期</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="阶段" width="90">
        <template #default="{ row }">
          <ElTag size="small" :type="row.status === 'BUFFER' ? 'warning' : row.status === 'RECOVERED' ? 'success' : row.status === 'PURGED' ? 'info' : 'danger'">{{ statusText(row.status) }}</ElTag>
          <div v-if="row.manual_required" class="cases__sub is-bad">要人工处理</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="下一步" width="110">
        <template #default="{ row }">
          <div>{{ nextText(row.next_action) }}</div>
          <div v-if="row.next_action" class="cases__sub">{{ row.next_on ?? '没查到日期' }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="还剩" width="75"><template #default="{ row }">{{ leftText(row) }}</template></ElTableColumn>
      <ElTableColumn label="数据量" width="130"><template #default="{ row }">{{ dataText(row) }}</template></ElTableColumn>
      <ElTableColumn label="通知" width="120">
        <template #default="{ row }"><span :class="{ 'is-bad': noticeSummary(row.notice).bad }">{{ noticeSummary(row.notice).text }}</span></template>
      </ElTableColumn>
      <ElTableColumn label="挡住原因" min-width="130">
        <template #default="{ row }">
          <div v-for="h in row.holds" :key="h.code">{{ holdText(h) }}</div>
          <div v-if="row.paused">已暂停{{ row.paused_reason ? `：${row.paused_reason}` : '' }}</div>
          <span v-if="!row.holds.length && !row.paused">{{ row.held ? '被挡住，原因没查到' : DASH }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="200" align="left">
        <template #default="{ row }">
          <div class="cases__acts">
          <ElButton link type="primary" @click="emit('open', row)">查看</ElButton>
          <template v-if="canEdit">
            <ElButton v-for="a in actionsOf(row)" :key="a.key" link :type="a.key === 'force' ? 'danger' : 'primary'" @click="emit('act', a.key, row)">{{ a.label }}</ElButton>
          </template>
          </div>
        </template>
      </ElTableColumn>
    </ElTable>
    <div class="cases__pager">
      <ElPagination v-model:current-page="page" v-model:page-size="per" :total="data?.total ?? 0" :page-sizes="[20, 50, 100]" :pager-count="5" layout="total, sizes, prev, pager, next" @current-change="load" @size-change="search" />
    </div>
  </div>
</template>

<style scoped>
.cases__cards {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
  gap: 12px;
  margin-bottom: 12px;
}

.cases__card {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding: 10px 14px;
  border: 1px solid var(--el-border-color-light);
  border-radius: 6px;
  background: var(--el-bg-color);
  color: inherit;
  cursor: pointer;
  text-align: left;
}

.cases__card:hover {
  border-color: var(--el-color-primary);
}

.cases__card b {
  font-size: 22px;
  font-variant-numeric: tabular-nums;
}

.cases__card span,
.cases__sub {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.cases__acts {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 12px;
}

.cases__acts :deep(.el-button + .el-button) {
  margin-left: 0;
}

.cases__filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
}

.cases__filters > :deep(.el-select),
.cases__filters > :deep(.el-input),
.cases__filters > :deep(.el-input-number) {
  width: 140px;
}

.cases__btns {
  display: flex;
  gap: 8px;
}

.cases__btns :deep(.el-button + .el-button) {
  margin-left: 0;
}

.cases__tip,
.is-bad,
.cases__sub.is-bad {
  color: var(--el-color-danger);
}

.cases__tip {
  margin: -4px 0 12px;
  font-size: 13px;
}

.cases__name {
  display: block;
  overflow: hidden;
  max-width: 100%;
  padding: 0;
  border: 0;
  background: none;
  color: var(--el-color-primary);
  cursor: pointer;
  font: inherit;
  text-align: left;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.cases__pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
  overflow-x: auto;
}
</style>
