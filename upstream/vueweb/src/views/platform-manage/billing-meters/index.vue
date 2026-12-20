<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElRadioButton,
  ElRadioGroup,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { Refresh, Search } from '@element-plus/icons-vue';
import type { BillingMeter } from '@/service/api/billing-admin';
import {
  METER_TYPE_LABELS,
  fetchMeters,
  formatMicros,
  formatTime,
  microsToYuan,
  saveMeter,
  yuanToMicros,
} from '@/service/api/billing-admin';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';

/**
 * 平台管理 → 计量项（契约 §3、§5.4 /admin/meters）。
 *
 * key 和类型是种子数据，不能改；这里只改名称、超额单价、单位成本、是否 enforce。
 * enforce 关掉 = 这一项只记账不拦截（D10），用来在误伤时临时止血，所以开关单独做成表格里可直接切的，切之前二次确认。
 * 单价存「微元」（1 元 = 1,000,000），界面按元输入，最多 6 位小数（短信 0.06、消息 0.002 这类）。
 */
defineOptions({ name: 'PlatformManageBillingMeters' });

const loading = ref(false);
const meters = ref<BillingMeter[]>([]);
const keyword = ref('');
const typeFilter = ref<string>('');
const switching = ref<string | null>(null);

const filtered = computed(() => {
  const kw = keyword.value.trim().toLowerCase();
  return meters.value
    .filter((m) => !typeFilter.value || m.type === typeFilter.value)
    .filter((m) => !kw || m.key.toLowerCase().includes(kw) || m.name.toLowerCase().includes(kw))
    .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));
});

const stats = computed(() => ({
  total: meters.value.length,
  enforced: meters.value.filter((m) => m.enforce).length,
  priced: meters.value.filter((m) => m.unit_price_micros !== null && m.unit_price_micros !== undefined).length,
}));

/** 只有 FLOW 类按量卖（契约 §4：STOCK、CAP、RATE 只能升级或买包） */
const isPriced = (m: Pick<BillingMeter, 'type'>) => m.type === 'FLOW';

function marginText(m: BillingMeter): string {
  if (!m.unit_price_micros || m.unit_cost_micros === null || m.unit_cost_micros === undefined) return '-';
  const rate = (m.unit_price_micros - m.unit_cost_micros) / m.unit_price_micros;
  return `${(rate * 100).toFixed(0)}%`;
}

async function load() {
  loading.value = true;
  try {
    meters.value = await fetchMeters();
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '加载计量项失败'));
  } finally {
    loading.value = false;
  }
}

async function toggleEnforce(m: BillingMeter, next: boolean) {
  const action = next ? '开启拦截' : '关闭拦截（只记账不拦）';
  try {
    await ElMessageBox.confirm(
      `确定对「${m.name}」${action}？对所有企业立即生效（各服务权益快照缓存 60 秒）。`,
      '修改执行策略',
      { type: 'warning', confirmButtonText: '确定', cancelButtonText: '取消' },
    );
  } catch {
    return;
  }
  switching.value = m.key;
  try {
    await saveMeter({
      key: m.key,
      name: m.name,
      unit_price_micros: m.unit_price_micros,
      unit_cost_micros: m.unit_cost_micros,
      enforce: next,
    });
    m.enforce = next;
    ElMessage.success('已保存');
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '保存失败'));
  } finally {
    switching.value = null;
  }
}

const dialog = reactive({
  visible: false,
  saving: false,
  meter: null as BillingMeter | null,
  form: { name: '', price_yuan: null as number | null, cost_yuan: null as number | null, enforce: true },
});

function openEdit(m: BillingMeter) {
  dialog.meter = m;
  dialog.form.name = m.name;
  dialog.form.price_yuan = microsToYuan(m.unit_price_micros);
  dialog.form.cost_yuan = microsToYuan(m.unit_cost_micros);
  dialog.form.enforce = m.enforce;
  dialog.visible = true;
}

async function submit() {
  const m = dialog.meter;
  if (!m) return;
  if (!dialog.form.name.trim()) {
    ElMessage.warning('请填写名称');
    return;
  }
  dialog.saving = true;
  try {
    await saveMeter({
      key: m.key,
      name: dialog.form.name.trim(),
      unit_price_micros: isPriced(m) ? yuanToMicros(dialog.form.price_yuan) : null,
      unit_cost_micros: yuanToMicros(dialog.form.cost_yuan),
      enforce: dialog.form.enforce,
    });
    ElMessage.success('已保存');
    dialog.visible = false;
    await load();
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '保存失败'));
  } finally {
    dialog.saving = false;
  }
}

onMounted(load);
</script>

<template>
  <div class="billing-admin-page">
    <ElCard class="card-wrapper" shadow="never">
      <div class="page-head">
        <div>
          <h1 class="page-title">计量项</h1>
          <p class="page-subtitle">名称、超额单价、平台单位成本与拦截开关。计量项编码和类型不可修改。</p>
        </div>
        <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
      </div>

      <div class="stats">
        <div class="stat-card">
          <div class="stat-label">计量项</div>
          <div class="stat-value">{{ stats.total }}</div>
        </div>
        <div class="stat-card">
          <div class="stat-label">已开启拦截</div>
          <div class="stat-value">{{ stats.enforced }}</div>
        </div>
        <div class="stat-card">
          <div class="stat-label">按量计价</div>
          <div class="stat-value">{{ stats.priced }}</div>
        </div>
      </div>

      <ElAlert type="info" show-icon :closable="false" class="mb-12px">
        <template #title>
          关闭「拦截」后这一项只记账不拦，适合误伤时临时止血；内部无限版、平台企业本来就不受限。超额单价只对开了「余额续用」的企业生效。
        </template>
      </ElAlert>

      <div class="toolbar">
        <ElInput v-model="keyword" :prefix-icon="Search" clearable placeholder="搜索名称或编码" class="w-240px" />
        <ElRadioGroup v-model="typeFilter">
          <ElRadioButton value="">全部</ElRadioButton>
          <ElRadioButton v-for="(label, key) in METER_TYPE_LABELS" :key="key" :value="key">{{ label }}</ElRadioButton>
        </ElRadioGroup>
      </div>

      <ElTable v-loading="loading" :data="filtered" border stripe>
        <ElTableColumn label="计量项" min-width="190">
          <template #default="{ row }">
            <div class="cell-main">{{ row.name }}</div>
            <div class="muted mono">{{ row.key }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="类型" width="100">
          <template #default="{ row }">
            <ElTag size="small" effect="plain">{{ METER_TYPE_LABELS[row.type] ?? row.type }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn prop="unit" label="单位" width="80" />
        <ElTableColumn label="超额单价" width="120" align="right">
          <template #default="{ row }">
            <span v-if="isPriced(row)" class="money">{{ formatMicros(row.unit_price_micros) }}</span>
            <span v-else class="muted">不按量卖</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="单位成本" width="120" align="right">
          <template #default="{ row }">{{ formatMicros(row.unit_cost_micros) }}</template>
        </ElTableColumn>
        <ElTableColumn label="毛利率" width="80" align="right">
          <template #default="{ row }">{{ marginText(row) }}</template>
        </ElTableColumn>
        <ElTableColumn label="执行方" min-width="160" show-overflow-tooltip>
          <template #default="{ row }">{{ row.executors || '-' }}</template>
        </ElTableColumn>
        <ElTableColumn label="拦截" width="80" align="center">
          <template #default="{ row }">
            <ElSwitch
              :model-value="row.enforce"
              :loading="switching === row.key"
              @update:model-value="(v: string | number | boolean) => toggleEnforce(row, Boolean(v))"
            />
          </template>
        </ElTableColumn>
        <ElTableColumn label="更新时间" width="160">
          <template #default="{ row }">{{ formatTime(row.updated_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="80" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click="openEdit(row)">编辑</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>

    <ElDialog v-model="dialog.visible" :title="`编辑计量项 · ${dialog.meter?.key ?? ''}`" width="480px" :close-on-click-modal="false">
      <ElForm label-width="110px">
        <ElFormItem label="名称" required>
          <ElInput v-model="dialog.form.name" maxlength="30" />
        </ElFormItem>
        <ElFormItem label="超额单价（元）">
          <ElInputNumber
            v-model="dialog.form.price_yuan"
            :min="0"
            :precision="6"
            :step="0.01"
            :disabled="!dialog.meter || !isPriced(dialog.meter)"
            controls-position="right"
            class="w-200px"
          />
          <span class="muted ml-6px">/ {{ dialog.meter?.unit }}</span>
        </ElFormItem>
        <ElFormItem label="单位成本（元）">
          <ElInputNumber v-model="dialog.form.cost_yuan" :min="0" :precision="6" :step="0.01" controls-position="right" class="w-200px" />
          <span class="muted ml-6px">/ {{ dialog.meter?.unit }}</span>
        </ElFormItem>
        <ElFormItem label="拦截">
          <ElSwitch v-model="dialog.form.enforce" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="dialog.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="dialog.saving" @click="submit">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.page-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.page-subtitle {
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.stats {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
  margin-bottom: 12px;
}

.stat-card {
  padding: 12px 14px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
}

.stat-label {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.stat-value {
  margin-top: 4px;
  font-size: 22px;
  font-weight: 700;
  color: rgb(var(--primary-color));
  font-variant-numeric: tabular-nums;
}

.toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
  margin-bottom: 10px;
}

.cell-main {
  font-weight: 500;
}

.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}

.money {
  font-variant-numeric: tabular-nums;
  font-weight: 600;
}
</style>
