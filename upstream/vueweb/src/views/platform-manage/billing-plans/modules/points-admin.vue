<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { billingErrorText, formatCents, formatDate, formatDateTime } from '@/components/billing/billing-format';
import {
  type PointsApi,
  cancelAdminPointPrice,
  fetchAdminPointMonthly,
  fetchAdminPointPacks,
  fetchAdminPointPrices,
  fetchAdminPointReport,
  saveAdminPointMonthly,
  saveAdminPointPacks,
  scheduleAdminPointPrice,
} from '@/service/api/points';

/**
 * 平台管理 → 套餐与价格 → 统一点数（product/44）：
 *  - 价目表：每个动作多少点。涨价必须提前 30 天公告（生效日期至少 30 天后），降价可以立刻生效；同一个动作只能有一条待生效的调价，可以撤销；
 *  - 每个套餐每月送多少点（-1 = 不限）；
 *  - 点数包（都是 12 个月有效、免费版也能买）；
 *  - 当月报表：每个动作扣了多少次、多少点、退了几次、成本（成本核算同事回填后才有）。
 */
defineOptions({ name: 'BillingPointsAdmin' });

const loading = ref(false);
const error = ref('');
const mode = ref(false);
const noticeDays = ref(30);
const prices = ref<PointsApi.Price[]>([]);
const history = ref<PointsApi.Price[]>([]);
const monthly = ref<{ edition_code: string; name: string; sellable: boolean; points: number }[]>([]);
const packs = ref<PointsApi.AdminPack[]>([]);
const report = ref<PointsApi.ReportRow[]>([]);
const reportMonth = ref(new Date().toISOString().slice(0, 7));

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const [p, m, k] = await Promise.all([fetchAdminPointPrices(), fetchAdminPointMonthly(), fetchAdminPointPacks()]);
    mode.value = p.mode;
    noticeDays.value = p.raise_notice_days;
    prices.value = p.current;
    history.value = p.history;
    monthly.value = m.items;
    packs.value = k.items;
    await loadReport();
  } catch (e) {
    error.value = billingErrorText(e, '点数配置加载失败');
  } finally {
    loading.value = false;
  }
}

async function loadReport() {
  report.value = (await fetchAdminPointReport(reportMonth.value)).items;
}

// ---------------- 调价 ----------------
const dlg = ref(false);
const saving = ref(false);
const form = reactive({
  action: '',
  name: '',
  unit: '次',
  category: '',
  points: 1,
  min_points: 0,
  extra_per_chars: 0,
  extra_points: 0,
  extra_max: 0,
  billable: true,
  note: '',
  effective_at: '' as string,
  isNew: false,
  oldPoints: 0,
});

function openEdit(p?: PointsApi.Price) {
  Object.assign(form, {
    action: p?.action ?? '',
    name: p?.name ?? '',
    unit: p?.unit ?? '次',
    category: p?.category ?? '',
    points: p?.points ?? 1,
    min_points: p?.min_points ?? 0,
    extra_per_chars: p?.extra_per_chars ?? 0,
    extra_points: p?.extra_points ?? 0,
    extra_max: p?.extra_max ?? 0,
    billable: p?.billable ?? true,
    note: p?.note ?? '',
    effective_at: '',
    isNew: !p,
    oldPoints: p?.points ?? 0,
  });
  dlg.value = true;
}

const isRaise = computed(() => !form.isNew && (form.points > form.oldPoints || (form.billable && form.oldPoints === 0)));
const earliest = computed(() => new Date(Date.now() + noticeDays.value * 86400_000));
function disabledDate(d: Date) {
  return isRaise.value ? d.getTime() < earliest.value.getTime() - 86400_000 : d.getTime() < Date.now() - 86400_000;
}

async function save() {
  if (!/^[a-z0-9_]{2,48}$/.test(form.action)) {
    ElMessage.warning('动作代码只能用小写字母、数字和下划线');
    return;
  }
  saving.value = true;
  try {
    await scheduleAdminPointPrice({
      action: form.action,
      name: form.name || undefined,
      unit: form.unit || undefined,
      category: form.category || undefined,
      points: form.points,
      min_points: form.min_points,
      extra_per_chars: form.extra_per_chars,
      extra_points: form.extra_points,
      extra_max: form.extra_max,
      billable: form.billable,
      note: form.note || undefined,
      effective_at: form.effective_at || null,
    });
    ElMessage.success(form.effective_at ? '已登记调价，到日子自动生效' : '已生效');
    dlg.value = false;
    await load();
  } catch (e) {
    ElMessage.error(billingErrorText(e, '保存失败'));
  } finally {
    saving.value = false;
  }
}

async function cancelScheduled(p: PointsApi.Price) {
  if (!p.scheduled) return;
  try {
    await ElMessageBox.confirm(`撤销「${p.name}」${formatDate(p.scheduled.effective_at)} 的调价？`, '撤销调价', { type: 'warning' });
  } catch {
    return;
  }
  try {
    await cancelAdminPointPrice(p.scheduled.id);
    ElMessage.success('已撤销');
    await load();
  } catch (e) {
    ElMessage.error(billingErrorText(e, '撤销失败'));
  }
}

// ---------------- 每月送点 ----------------
const savingMonthly = ref(false);
async function saveMonthly() {
  savingMonthly.value = true;
  try {
    await saveAdminPointMonthly(monthly.value.map((m) => ({ edition_code: m.edition_code, points: m.points })));
    ElMessage.success('已保存，本月起按新数量送');
    await load();
  } catch (e) {
    ElMessage.error(billingErrorText(e, '保存失败'));
  } finally {
    savingMonthly.value = false;
  }
}

// ---------------- 点数包 ----------------
const savingPacks = ref(false);
function addPack() {
  packs.value.push({ code: '', name: '', points: 1000, price_cents: 9000, validity: '12M', min_edition_rank: 0, status: 1, sort: 99 });
}
async function savePacks() {
  savingPacks.value = true;
  try {
    await saveAdminPointPacks(
      packs.value.map((p) => ({ code: p.code.trim().toUpperCase(), name: p.name, points: p.points, price_cents: p.price_cents, status: p.status })),
    );
    ElMessage.success('点数包已保存');
    await load();
  } catch (e) {
    ElMessage.error(billingErrorText(e, '保存失败'));
  } finally {
    savingPacks.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div v-loading="loading" class="pa">
    <ElAlert v-if="error" type="error" :title="error" :closable="false" show-icon />
    <ElAlert
      v-if="!mode"
      type="info"
      :closable="false"
      show-icon
      title="统一点数开关（BILLING_POINTS_MODE）现在是关的"
      description="这里的配置可以先改好；开关打开后各功能才按点数扣。"
    />

    <section class="pa-card">
      <div class="pa-head">
        <h3>价目表</h3>
        <div>
          <span class="pa-sub">涨价要提前 {{ noticeDays }} 天公告，降价可以立刻生效</span>
          <ElButton type="primary" size="small" round @click="openEdit()">新增动作</ElButton>
        </div>
      </div>
      <ElTable :data="prices" size="small">
        <ElTableColumn label="动作" prop="action" width="130" />
        <ElTableColumn label="名称" prop="name" min-width="130" />
        <ElTableColumn label="怎么扣" prop="label" min-width="180" />
        <ElTableColumn label="超长加点" min-width="150">
          <template #default="{ row }">
            <span v-if="row.extra_per_chars">每 {{ row.extra_per_chars }} 字 +{{ row.extra_points }}，最多 +{{ row.extra_max }}</span>
            <span v-else class="pa-sub">—</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="待生效调价" min-width="200">
          <template #default="{ row }">
            <template v-if="row.scheduled">
              <ElTag size="small" type="warning">{{ formatDate(row.scheduled.effective_at) }} 起 {{ row.scheduled.label }}</ElTag>
              <ElButton link type="danger" size="small" @click="cancelScheduled(row)">撤销</ElButton>
            </template>
            <span v-else class="pa-sub">—</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="90">
          <template #default="{ row }">
            <ElButton link type="primary" size="small" :disabled="Boolean(row.scheduled)" @click="openEdit(row)">调价</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
      <details class="pa-history">
        <summary>调价记录（{{ history.length }}）</summary>
        <ElTable :data="history" size="small" max-height="320">
          <ElTableColumn label="动作" prop="action" width="130" />
          <ElTableColumn label="价格" prop="label" min-width="180" />
          <ElTableColumn label="生效" width="160">
            <template #default="{ row }">{{ formatDateTime(row.effective_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="90">
            <template #default="{ row }">{{ row.status === 1 ? '有效' : '已撤销' }}</template>
          </ElTableColumn>
        </ElTable>
      </details>
    </section>

    <section class="pa-card">
      <div class="pa-head">
        <h3>每月送多少点</h3>
        <ElButton type="primary" size="small" round :loading="savingMonthly" @click="saveMonthly">保存</ElButton>
      </div>
      <p class="pa-sub">月底清零、下月重新送满。-1 = 不限。</p>
      <div class="pa-monthly">
        <div v-for="m in monthly" :key="m.edition_code" class="pa-monthly__item">
          <span>{{ m.name }}<em v-if="!m.sellable">（不售）</em></span>
          <ElInputNumber v-model="m.points" :min="-1" :max="100000000" :step="100" size="small" />
        </div>
      </div>
    </section>

    <section class="pa-card">
      <div class="pa-head">
        <h3>点数包</h3>
        <div>
          <ElButton size="small" round @click="addPack">加一个</ElButton>
          <ElButton type="primary" size="small" round :loading="savingPacks" @click="savePacks">保存</ElButton>
        </div>
      </div>
      <p class="pa-sub">都是购买起 12 个月有效，免费版也能买；下架后已买的照常能用。价格按「分」填。</p>
      <ElTable :data="packs" size="small">
        <ElTableColumn label="代码" min-width="150">
          <template #default="{ row }"><ElInput v-model="row.code" size="small" placeholder="PACK_PTS_1000" /></template>
        </ElTableColumn>
        <ElTableColumn label="名称" min-width="150">
          <template #default="{ row }"><ElInput v-model="row.name" size="small" /></template>
        </ElTableColumn>
        <ElTableColumn label="点数" width="150">
          <template #default="{ row }"><ElInputNumber v-model="row.points" :min="1" size="small" controls-position="right" /></template>
        </ElTableColumn>
        <ElTableColumn label="价格（分）" width="170">
          <template #default="{ row }"><ElInputNumber v-model="row.price_cents" :min="1" size="small" controls-position="right" /></template>
        </ElTableColumn>
        <ElTableColumn label="折合" width="110">
          <template #default="{ row }">{{ (row.price_cents / 100 / Math.max(1, row.points)).toFixed(3) }} 元/点</template>
        </ElTableColumn>
        <ElTableColumn label="售价" width="100">
          <template #default="{ row }">{{ formatCents(row.price_cents) }}</template>
        </ElTableColumn>
        <ElTableColumn label="上架" width="80">
          <template #default="{ row }">
            <ElSwitch :model-value="row.status === 1" size="small" @change="(v: string | number | boolean) => (row.status = v ? 1 : 0)" />
          </template>
        </ElTableColumn>
      </ElTable>
    </section>

    <section class="pa-card">
      <div class="pa-head">
        <h3>当月报表</h3>
        <ElDatePicker v-model="reportMonth" type="month" value-format="YYYY-MM" :clearable="false" size="small" @change="loadReport" />
      </div>
      <ElTable :data="report" size="small">
        <ElTableColumn label="动作" min-width="140">
          <template #default="{ row }">{{ row.name }}</template>
        </ElTableColumn>
        <ElTableColumn label="扣点次数" prop="charges" width="100" />
        <ElTableColumn label="扣了多少点" width="120">
          <template #default="{ row }">{{ Math.round(row.points) }}</template>
        </ElTableColumn>
        <ElTableColumn label="收入（按 0.1 元/点）" width="160">
          <template #default="{ row }">{{ formatCents(Math.round(row.points * 10)) }}</template>
        </ElTableColumn>
        <ElTableColumn label="失败退回" prop="refunds" width="100" />
        <ElTableColumn label="成本（已回填）" min-width="150">
          <template #default="{ row }">
            <span v-if="row.costed">{{ formatCents(Math.round(row.cost_micros / 10000)) }}（{{ row.costed }}/{{ row.charges }} 笔）</span>
            <span v-else class="pa-sub">待成本核算</span>
          </template>
        </ElTableColumn>
      </ElTable>
    </section>

    <ElDialog v-model="dlg" :title="form.isNew ? '新增动作' : `调价：${form.name}`" width="560px">
      <ElForm label-width="110px">
        <ElFormItem label="动作代码">
          <ElInput v-model="form.action" :disabled="!form.isNew" placeholder="例如 ai_translate" />
        </ElFormItem>
        <ElFormItem label="名称"><ElInput v-model="form.name" /></ElFormItem>
        <ElFormItem label="单位"><ElInput v-model="form.unit" style="width: 120px" /></ElFormItem>
        <ElFormItem label="扣点">
          <ElSwitch v-model="form.billable" active-text="扣点" inactive-text="不扣点" />
        </ElFormItem>
        <ElFormItem label="每单位点数">
          <ElInputNumber v-model="form.points" :min="0" :max="100000" />
          <span v-if="!form.isNew" class="pa-sub">&nbsp;现在 {{ form.oldPoints }} 点</span>
        </ElFormItem>
        <ElFormItem label="起步点数"><ElInputNumber v-model="form.min_points" :min="0" :max="100000" /></ElFormItem>
        <ElFormItem label="超长加点">
          每 <ElInputNumber v-model="form.extra_per_chars" :min="0" :step="10000" size="small" style="width: 120px" /> 字 +
          <ElInputNumber v-model="form.extra_points" :min="0" size="small" style="width: 90px" /> 点，最多 +
          <ElInputNumber v-model="form.extra_max" :min="0" size="small" style="width: 90px" />
        </ElFormItem>
        <ElFormItem label="说明"><ElInput v-model="form.note" type="textarea" :rows="2" /></ElFormItem>
        <ElFormItem label="生效时间">
          <ElDatePicker
            v-model="form.effective_at"
            type="datetime"
            value-format="YYYY-MM-DDTHH:mm:ssZ"
            :disabled-date="disabledDate"
            placeholder="不填 = 立刻生效"
          />
        </ElFormItem>
        <ElAlert
          v-if="isRaise"
          type="warning"
          :closable="false"
          :title="`这是涨价：生效时间必须在 ${noticeDays} 天之后（${formatDate(earliest.toISOString())} 起），先在价目表上公告给客户`"
        />
      </ElForm>
      <template #footer>
        <ElButton @click="dlg = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="save">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
.pa {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.pa-card {
  padding: 16px 18px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 12px;
  background: var(--el-bg-color-overlay);
}

.pa-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 10px;

  h3 {
    margin: 0;
    font-size: 15px;
  }

  > div {
    display: flex;
    align-items: center;
    gap: 10px;
  }
}

.pa-sub {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.pa-history {
  margin-top: 10px;

  summary {
    cursor: pointer;
    color: var(--el-text-color-secondary);
    font-size: 12px;
    margin-bottom: 8px;
  }
}

.pa-monthly {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
  gap: 10px;
  margin-top: 8px;

  &__item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 8px 12px;
    border-radius: 8px;
    background: var(--el-fill-color-light);

    em {
      color: var(--el-text-color-secondary);
      font-style: normal;
      font-size: 12px;
    }
  }
}
</style>
