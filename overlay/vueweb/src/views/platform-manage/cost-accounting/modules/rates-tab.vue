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
  ElRadioButton,
  ElRadioGroup,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import type { CostImpactRow, CostRateInput, CostRateItem, CostSettings } from '@/service/api/cost-accounting';
import { costApi } from '@/service/api/cost-accounting';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { num, times, yuan } from './format';

defineOptions({ name: 'CostRatesTab' });

const loading = ref(false);
const items = ref<CostRateItem[]>([]);
const cat = ref<'all' | 'model' | 'api' | 'storage' | 'self'>('all');
const settings = ref<CostSettings | null>(null);
const sForm = reactive({ point_yuan: 0.07, target_multiple: 3, company_alert_yuan: 50 });

const shown = computed(() => items.value.filter((i) => cat.value === 'all' || i.current.category === cat.value));
const estimates = computed(() => items.value.filter((i) => i.current.is_estimate && i.used_30d.entries > 0).length);

async function load() {
  loading.value = true;
  try {
    const [r, s] = await Promise.all([costApi.rates(), costApi.settings()]);
    items.value = r.items;
    settings.value = s;
    Object.assign(sForm, { point_yuan: s.point_yuan, target_multiple: s.target_multiple, company_alert_yuan: s.company_alert_yuan });
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '加载单价失败'));
  } finally {
    loading.value = false;
  }
}

onMounted(load);

async function saveSettings() {
  try {
    await costApi.saveSettings({ ...sForm });
    ElMessage.success('已保存');
    await load();
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '保存失败'));
  }
}

// ---------------- 改单价 ----------------

const dlg = ref(false);
const isNew = ref(false);
const busy = ref(false);
const impact = ref<CostImpactRow[] | null>(null);
const form = reactive<Required<Omit<CostRateInput, 'peak_windows' | 'source_note'>> & { peak_windows: string; source_note: string }>({
  rate_key: '',
  name: '',
  pricing: 'tokens',
  unit_label: '',
  in_miss_yuan: 0,
  in_hit_yuan: 0,
  out_yuan: 0,
  unit_yuan: 0,
  peak_multiplier: 1,
  peak_windows: '',
  effective_from: '',
  is_estimate: true,
  source_note: '',
});

function today() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function edit(i: CostRateItem) {
  const c = i.pending ?? i.current;
  isNew.value = false;
  impact.value = null;
  Object.assign(form, {
    rate_key: c.rate_key,
    name: c.name,
    pricing: c.pricing,
    unit_label: c.unit_label,
    in_miss_yuan: c.in_miss_yuan,
    in_hit_yuan: c.in_hit_yuan,
    out_yuan: c.out_yuan,
    unit_yuan: c.unit_yuan,
    peak_multiplier: c.peak_multiplier,
    peak_windows: c.peak_windows ?? '',
    effective_from: today(),
    is_estimate: c.is_estimate,
    source_note: c.source_note ?? '',
  });
  dlg.value = true;
}

function create() {
  isNew.value = true;
  impact.value = null;
  Object.assign(form, {
    rate_key: 'model:',
    name: '',
    pricing: 'tokens',
    unit_label: '元/百万词元',
    in_miss_yuan: 0,
    in_hit_yuan: 0,
    out_yuan: 0,
    unit_yuan: 0,
    peak_multiplier: 1,
    peak_windows: '',
    effective_from: today(),
    is_estimate: true,
    source_note: '',
  });
  dlg.value = true;
}

function payload(): CostRateInput {
  return { ...form, peak_windows: form.peak_windows.trim() || null, source_note: form.source_note.trim() || null };
}

async function preview() {
  busy.value = true;
  try {
    const r = await costApi.previewRate(payload());
    impact.value = r.impact;
    if (!r.impact.length) ElMessage.info(`影响 ${r.entries} 笔明细，没有收费动作受影响`);
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '试算失败'));
  } finally {
    busy.value = false;
  }
}

async function save() {
  busy.value = true;
  try {
    const r = await costApi.saveRate(payload());
    impact.value = r.impact;
    ElMessage.success(`已保存，重算了 ${r.recomputed.entries} 笔明细`);
    await load();
    if (!r.impact.some((x) => x.suggested_points !== null)) dlg.value = false;
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '保存失败'));
  } finally {
    busy.value = false;
  }
}

function priceText(i: CostRateItem) {
  const c = i.current;
  if (c.pricing === 'tokens') return `输入 ${c.in_miss_yuan} / 命中 ${c.in_hit_yuan} / 输出 ${c.out_yuan} 元每百万词元`;
  return `${c.unit_yuan} ${c.unit_label}`;
}
</script>

<template>
  <div v-loading="loading">
    <p class="tip">
      每一种花钱的东西一个单价。改价填一个「从哪天起」：日子和已有的版本不同就新加一版（旧价留着当历史）；和某一版同一天，就是修正那一版（审计里有改前改后）。从那天起的明细自动按新价重算，
      并告诉你哪些动作因此毛利不够、建议调到几点。先点「试算」只看影响不保存。
    </p>
    <ElAlert
      v-if="estimates > 0"
      type="warning"
      :closable="false"
      show-icon
      class="mb-12px"
      :title="`有 ${estimates} 个最近 30 天在用的单价是估算的，请找供应商账单核实后改掉「估算」标记。`"
    />

    <div v-if="settings" class="toolbar">
      <span class="muted">1 点 =</span>
      <ElInputNumber v-model="sForm.point_yuan" :min="0.001" :step="0.01" :precision="3" size="small" style="width: 120px" />
      <span class="muted">元；目标：收入 ≥ 成本 ×</span>
      <ElInputNumber v-model="sForm.target_multiple" :min="1" :max="50" :step="0.5" size="small" style="width: 100px" />
      <span class="muted">；收费企业一个月亏超过</span>
      <ElInputNumber v-model="sForm.company_alert_yuan" :min="0" :step="10" size="small" style="width: 110px" />
      <span class="muted">元提醒</span>
      <ElButton size="small" type="primary" @click="saveSettings">保存</ElButton>
    </div>

    <div class="toolbar">
      <ElRadioGroup v-model="cat" size="small">
        <ElRadioButton value="all">全部</ElRadioButton>
        <ElRadioButton value="model">大模型</ElRadioButton>
        <ElRadioButton value="api">第三方接口</ElRadioButton>
        <ElRadioButton value="storage">存储</ElRadioButton>
        <ElRadioButton value="self">自己的服务器</ElRadioButton>
      </ElRadioGroup>
      <ElButton size="small" @click="create">新增单价</ElButton>
    </div>

    <ElTable :data="shown" size="small" border>
      <ElTableColumn label="名称" min-width="200" fixed>
        <template #default="{ row }">
          <div>{{ row.current.name }}</div>
          <div class="muted">{{ row.rate_key }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="单价" min-width="260">
        <template #default="{ row }">
          {{ priceText(row) }}
          <div v-if="row.current.peak_multiplier > 1" class="muted">高峰 ×{{ row.current.peak_multiplier }}（{{ row.current.peak_windows }}）</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="从哪天起" width="110">
        <template #default="{ row }">
          {{ row.current.effective_from }}
          <div v-if="row.pending" class="warn">{{ row.pending.effective_from }} 起换新价</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="可信度" width="90">
        <template #default="{ row }">
          <ElTag :type="row.current.is_estimate ? 'warning' : 'success'" size="small">{{ row.current.is_estimate ? '估算，需核实' : '已核实' }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="近 30 天" width="130" align="right">
        <template #default="{ row }">
          {{ num(row.used_30d.entries) }} 笔
          <div class="muted">{{ yuan(row.used_30d.cost_yuan, 4) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="来源" min-width="180" show-overflow-tooltip>
        <template #default="{ row }">{{ row.current.source_note }}</template>
      </ElTableColumn>
      <ElTableColumn label="" width="60" fixed="right">
        <template #default="{ row }">
          <ElButton link type="primary" size="small" @click="edit(row)">改价</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>

    <ElDialog v-model="dlg" :title="isNew ? '新增单价' : `改价：${form.name}`" width="620px">
      <ElForm label-width="120px">
        <ElFormItem v-if="isNew" label="编号">
          <ElInput v-model="form.rate_key" placeholder="model:模型名 / api:接口名" />
          <div class="muted">大模型用 model: 加模型名（和调用时的模型名一模一样）</div>
        </ElFormItem>
        <ElFormItem label="名称">
          <ElInput v-model="form.name" maxlength="64" />
        </ElFormItem>
        <ElFormItem label="计价方式">
          <ElRadioGroup v-model="form.pricing">
            <ElRadioButton value="tokens">按词元</ElRadioButton>
            <ElRadioButton value="unit">按次 / 按量</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
        <template v-if="form.pricing === 'tokens'">
          <ElFormItem label="输入（没命中）">
            <ElInputNumber v-model="form.in_miss_yuan" :min="0" :precision="4" :step="0.1" />
            <span class="muted ml-8px">元 / 百万词元</span>
          </ElFormItem>
          <ElFormItem label="输入（命中缓存）">
            <ElInputNumber v-model="form.in_hit_yuan" :min="0" :precision="4" :step="0.01" />
            <span class="muted ml-8px">元 / 百万词元</span>
          </ElFormItem>
          <ElFormItem label="输出">
            <ElInputNumber v-model="form.out_yuan" :min="0" :precision="4" :step="0.1" />
            <span class="muted ml-8px">元 / 百万词元</span>
          </ElFormItem>
        </template>
        <template v-else>
          <ElFormItem label="单价">
            <ElInputNumber v-model="form.unit_yuan" :min="0" :precision="6" :step="0.01" />
            <ElInput v-model="form.unit_label" style="width: 140px" class="ml-8px" placeholder="元/次" />
          </ElFormItem>
        </template>
        <ElFormItem label="高峰加价">
          <ElInputNumber v-model="form.peak_multiplier" :min="1" :max="10" :step="0.5" />
          <ElInput v-model="form.peak_windows" style="width: 260px" class="ml-8px" placeholder="1-5 09:00-12:00,14:00-18:00" />
        </ElFormItem>
        <ElFormItem label="从哪天起">
          <ElDatePicker v-model="form.effective_from" type="date" value-format="YYYY-MM-DD" :clearable="false" />
          <span class="muted ml-8px">填过去的日期 = 那天起的明细按新价重算</span>
        </ElFormItem>
        <ElFormItem label="估算">
          <ElSwitch v-model="form.is_estimate" active-text="还没核实" inactive-text="已按账单核实" />
        </ElFormItem>
        <ElFormItem label="来源">
          <ElInput v-model="form.source_note" maxlength="255" placeholder="例如：官网价目页 2026-12、某月账单" />
        </ElFormItem>
      </ElForm>

      <div v-if="impact && impact.length">
        <div class="section-title">对收费动作的影响（最近 30 天）</div>
        <ElTable :data="impact" size="small" border>
          <ElTableColumn prop="name" label="动作" min-width="150" />
          <ElTableColumn prop="runs" label="次数" width="60" align="right" />
          <ElTableColumn label="成本 改前 → 改后" min-width="170">
            <template #default="{ row }">{{ yuan(row.cost_before_yuan, 4) }} → {{ yuan(row.cost_after_yuan, 4) }}</template>
          </ElTableColumn>
          <ElTableColumn label="倍数" width="130">
            <template #default="{ row }">{{ row.free ? '不扣点' : `${times(row.multiple_before)} → ${times(row.multiple_after)}` }}</template>
          </ElTableColumn>
          <ElTableColumn label="建议" width="120">
            <template #default="{ row }">
              <span v-if="row.suggested_points !== null" class="bad">{{ row.current_points }} → {{ row.suggested_points }} 点</span>
              <span v-else class="good">不用改</span>
            </template>
          </ElTableColumn>
        </ElTable>
      </div>

      <template #footer>
        <ElButton @click="dlg = false">关闭</ElButton>
        <ElButton :loading="busy" @click="preview">试算（不保存）</ElButton>
        <ElButton type="primary" :loading="busy" @click="save">保存并重算</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped src="./shared.css"></style>
