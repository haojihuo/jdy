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
  ElOption,
  ElSelect,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Plus, Refresh } from '@element-plus/icons-vue';
import type {
  BillingEdition,
  BillingMeter,
  BillingPack,
  BillingSku,
} from '@/service/api/billing-admin';
import {
  CYCLE_LABELS,
  EDITION_LABELS,
  FEATURE_LABELS,
  centsToYuan,
  fetchEditions,
  fetchMeters,
  fetchPacks,
  fetchSkus,
  formatCents,
  formatLimit,
  formatTime,
  saveEdition,
  savePack,
  saveSku,
  yuanToCents,
} from '@/service/api/billing-admin';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import PointsAdmin from './modules/points-admin.vue';

/**
 * 平台管理 → 套餐与价格（契约 §4、§5.4 /admin/editions、/admin/skus、/admin/packs）。
 *
 * 模板只增不改：这里每点一次「保存」，billing-service 都生成一个新的模板版本，
 * 之后的新购 / 续费 / 升级按新版本；已经卖出去的订阅仍指向原来的版本，不受影响（页面顶部写明，免得运营误以为改了就全量生效）。
 * 价格在接口里是「分」，界面上一律按「元」输入和显示。
 */
defineOptions({ name: 'PlatformManageBillingPlans' });

const activeTab = ref<'editions' | 'skus' | 'packs' | 'points'>('editions');
const loading = ref(false);
const editions = ref<BillingEdition[]>([]);
const skus = ref<BillingSku[]>([]);
const packs = ref<BillingPack[]>([]);
const meters = ref<BillingMeter[]>([]);

/** 能在版本里配上限的计量项（功能开关单独一组） */
const quotaMeters = computed(() => meters.value.filter((m) => m.type !== 'FEATURE'));
const meterName = (key: string) => meters.value.find((m) => m.key === key)?.name ?? key;
const meterUnit = (key: string) => meters.value.find((m) => m.key === key)?.unit ?? '';
const editionName = (code: string | null | undefined) =>
  (code && (editions.value.find((e) => e.code === code)?.name ?? EDITION_LABELS[code])) || code || '-';

/** 配额对比矩阵：行 = 计量项，列 = 版本 */
const matrixRows = computed(() => {
  const keys = quotaMeters.value.length
    ? quotaMeters.value.map((m) => m.key)
    : Array.from(new Set(editions.value.flatMap((e) => Object.keys(e.meters ?? {}))));
  return keys.map((key) => ({
    key,
    name: meterName(key),
    unit: meterUnit(key),
    values: Object.fromEntries(editions.value.map((e) => [e.code, e.meters?.[key]])),
  }));
});

async function loadAll() {
  loading.value = true;
  try {
    const [e, s, p, m] = await Promise.all([fetchEditions(), fetchSkus(), fetchPacks(), fetchMeters()]);
    editions.value = [...e].sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));
    skus.value = s;
    packs.value = p;
    meters.value = m;
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '加载套餐配置失败'));
  } finally {
    loading.value = false;
  }
}

// ---------------- 版本 ----------------

const editionDialog = reactive({
  visible: false,
  saving: false,
  isNew: false,
  form: {
    code: '',
    name: '',
    sellable: true,
    trial_days: 0,
    sort_order: 0,
    description: '',
    meters: {} as Record<string, number>,
    features: {} as Record<string, boolean>,
  },
});

const featureKeys = computed(() => {
  const keys = new Set(Object.keys(FEATURE_LABELS));
  editions.value.forEach((e) => Object.keys(e.features ?? {}).forEach((k) => keys.add(k)));
  meters.value.filter((m) => m.type === 'FEATURE').forEach((m) => keys.add(m.key));
  return Array.from(keys);
});
const featureName = (key: string) => meters.value.find((m) => m.key === key)?.name ?? FEATURE_LABELS[key] ?? key;

function openEdition(row?: BillingEdition) {
  const f = editionDialog.form;
  editionDialog.isNew = !row;
  f.code = row?.code ?? '';
  f.name = row?.name ?? '';
  f.sellable = row?.sellable ?? true;
  f.trial_days = row?.trial_days ?? 0;
  f.sort_order = row?.sort_order ?? editions.value.length;
  f.description = row?.description ?? '';
  f.meters = Object.fromEntries(matrixRows.value.map((r) => [r.key, Number(row?.meters?.[r.key] ?? 0)]));
  f.features = Object.fromEntries(featureKeys.value.map((k) => [k, Number(row?.features?.[k] ?? 0) === 1]));
  editionDialog.visible = true;
}

function toggleUnlimited(key: string, on: boolean) {
  editionDialog.form.meters[key] = on ? -1 : 0;
}

async function submitEdition() {
  const f = editionDialog.form;
  if (!/^[A-Z][A-Z0-9_]{1,31}$/.test(f.code)) {
    ElMessage.warning('版本编码用大写字母、数字、下划线，如 PRO');
    return;
  }
  if (!f.name.trim()) {
    ElMessage.warning('请填写版本名称');
    return;
  }
  editionDialog.saving = true;
  try {
    await saveEdition({
      code: f.code,
      name: f.name.trim(),
      sellable: f.sellable,
      trial_days: f.trial_days,
      sort_order: f.sort_order,
      description: f.description.trim() || null,
      meters: { ...f.meters },
      features: Object.fromEntries(Object.entries(f.features).map(([k, v]) => [k, v ? 1 : 0])),
    });
    ElMessage.success('已保存为新的模板版本，已售订阅不受影响');
    editionDialog.visible = false;
    await loadAll();
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '保存失败'));
  } finally {
    editionDialog.saving = false;
  }
}

// ---------------- 价格（SKU） ----------------

const skuDialog = reactive({
  visible: false,
  saving: false,
  isNew: false,
  form: { code: '', edition_code: '', cycle: 'MONTH' as Api.BillingAdmin.Cycle, price_yuan: 0, enabled: true },
});

function openSku(row?: BillingSku) {
  const f = skuDialog.form;
  skuDialog.isNew = !row;
  f.code = row?.code ?? '';
  f.edition_code = row?.edition_code ?? editions.value.find((e) => e.sellable)?.code ?? '';
  f.cycle = row?.cycle ?? 'MONTH';
  f.price_yuan = centsToYuan(row?.price_cents);
  f.enabled = row?.enabled ?? true;
  skuDialog.visible = true;
}

async function submitSku() {
  const f = skuDialog.form;
  const code = f.code.trim() || `${f.edition_code}_${f.cycle}`;
  if (!f.edition_code) {
    ElMessage.warning('请选择版本');
    return;
  }
  skuDialog.saving = true;
  try {
    await saveSku({ code, edition_code: f.edition_code, cycle: f.cycle, price_cents: yuanToCents(f.price_yuan), enabled: f.enabled });
    ElMessage.success('价格已保存，只对之后的新订单生效');
    skuDialog.visible = false;
    await loadAll();
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '保存失败'));
  } finally {
    skuDialog.saving = false;
  }
}

// ---------------- 资源包 ----------------

const packDialog = reactive({
  visible: false,
  saving: false,
  isNew: false,
  form: {
    code: '',
    name: '',
    meter: '',
    qty: 1,
    price_yuan: 0,
    /** 0 = 跟随主套餐剩余期 */
    validity_months: 0,
    min_edition: 'BASIC',
    enabled: true,
  },
});

function openPack(row?: BillingPack) {
  const f = packDialog.form;
  packDialog.isNew = !row;
  f.code = row?.code ?? 'PACK_';
  f.name = row?.name ?? '';
  f.meter = row?.meter ?? '';
  f.qty = row?.qty ?? 1;
  f.price_yuan = centsToYuan(row?.price_cents);
  f.validity_months = row?.validity_months ?? 0;
  f.min_edition = row?.min_edition ?? 'BASIC';
  f.enabled = row?.enabled ?? true;
  packDialog.visible = true;
}

async function submitPack() {
  const f = packDialog.form;
  if (!/^PACK_[A-Z0-9_]+$/.test(f.code)) {
    ElMessage.warning('资源包编码以 PACK_ 开头，用大写字母、数字、下划线');
    return;
  }
  if (!f.name.trim() || !f.meter || f.qty <= 0) {
    ElMessage.warning('请填写名称、计量项和数量');
    return;
  }
  packDialog.saving = true;
  try {
    await savePack({
      code: f.code,
      name: f.name.trim(),
      meter: f.meter,
      qty: f.qty,
      price_cents: yuanToCents(f.price_yuan),
      validity_months: f.validity_months > 0 ? f.validity_months : null,
      min_edition: f.min_edition || null,
      enabled: f.enabled,
    });
    ElMessage.success('资源包已保存，已售出的资源包不受影响');
    packDialog.visible = false;
    await loadAll();
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '保存失败'));
  } finally {
    packDialog.saving = false;
  }
}

onMounted(loadAll);
</script>

<template>
  <div class="billing-admin-page">
    <ElCard class="card-wrapper" shadow="never">
      <div class="page-head">
        <div>
          <h1 class="page-title">套餐与价格</h1>
          <p class="page-subtitle">版本配额、售卖价格与资源包。价格单位为元。</p>
        </div>
        <ElButton :icon="Refresh" :loading="loading" @click="loadAll">刷新</ElButton>
      </div>

      <ElAlert type="info" show-icon :closable="false" class="mb-12px">
        <template #title>
          模板只增不改：每次保存都会生成新的模板版本，只对之后的新购、续费、升级生效；已售出的订阅和资源包仍按购买时的版本，不受影响。
        </template>
      </ElAlert>

      <ElTabs v-model="activeTab">
        <ElTabPane label="版本" name="editions">
          <div class="tab-toolbar">
            <span class="muted">共 {{ editions.length }} 个版本</span>
            <ElButton type="primary" :icon="Plus" @click="openEdition()">新建版本</ElButton>
          </div>
          <ElTable v-loading="loading" :data="editions" border stripe>
            <ElTableColumn prop="code" label="编码" width="120" />
            <ElTableColumn prop="name" label="名称" min-width="120" />
            <ElTableColumn label="模板版本" width="100" align="center">
              <template #default="{ row }">v{{ row.version ?? 1 }}</template>
            </ElTableColumn>
            <ElTableColumn label="对外售卖" width="100" align="center">
              <template #default="{ row }">
                <ElTag :type="row.sellable ? 'success' : 'info'" size="small">{{ row.sellable ? '售卖' : '不售卖' }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="试用" width="80" align="center">
              <template #default="{ row }">{{ row.trial_days ? `${row.trial_days} 天` : '-' }}</template>
            </ElTableColumn>
            <ElTableColumn label="有效订阅" width="100" align="right">
              <template #default="{ row }">{{ row.active_subscriptions ?? '-' }}</template>
            </ElTableColumn>
            <ElTableColumn label="更新" min-width="160">
              <template #default="{ row }">
                {{ formatTime(row.updated_at) }}
                <span v-if="row.updated_by_name" class="muted">· {{ row.updated_by_name }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="90" fixed="right">
              <template #default="{ row }">
                <ElButton link type="primary" @click="openEdition(row)">编辑</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>

          <h3 class="section-title">配额对比</h3>
          <ElTable :data="matrixRows" border size="small" max-height="520">
            <ElTableColumn label="计量项" min-width="160" fixed>
              <template #default="{ row }">
                {{ row.name }}
                <span class="muted mono">{{ row.key }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn v-for="e in editions" :key="e.code" :label="e.name" min-width="110" align="right">
              <template #default="{ row }">
                <span :class="{ unlimited: row.values[e.code] === -1 }">{{ formatLimit(row.values[e.code], row.unit) }}</span>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>

        <ElTabPane label="价格" name="skus">
          <div class="tab-toolbar">
            <span class="muted">版本 × 周期 × 价格</span>
            <ElButton type="primary" :icon="Plus" @click="openSku()">新增价格</ElButton>
          </div>
          <ElTable v-loading="loading" :data="skus" border stripe>
            <ElTableColumn prop="code" label="编码" min-width="150" />
            <ElTableColumn label="版本" min-width="110">
              <template #default="{ row }">{{ editionName(row.edition_code) }}</template>
            </ElTableColumn>
            <ElTableColumn label="周期" width="90">
              <template #default="{ row }">{{ CYCLE_LABELS[row.cycle] ?? row.cycle }}</template>
            </ElTableColumn>
            <ElTableColumn label="价格" width="140" align="right">
              <template #default="{ row }"><span class="money">{{ formatCents(row.price_cents) }}</span></template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="90" align="center">
              <template #default="{ row }">
                <ElTag :type="row.enabled ? 'success' : 'info'" size="small">{{ row.enabled ? '在售' : '停售' }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="更新时间" min-width="150">
              <template #default="{ row }">{{ formatTime(row.updated_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="90" fixed="right">
              <template #default="{ row }">
                <ElButton link type="primary" @click="openSku(row)">编辑</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>

        <ElTabPane label="资源包" name="packs">
          <div class="tab-toolbar">
            <span class="muted">只有当前版本 ≥ 基础版的企业能买；用量类资源包是总量，不按月清零</span>
            <ElButton type="primary" :icon="Plus" @click="openPack()">新增资源包</ElButton>
          </div>
          <ElTable v-loading="loading" :data="packs" border stripe>
            <ElTableColumn prop="code" label="编码" min-width="170" />
            <ElTableColumn prop="name" label="名称" min-width="130" />
            <ElTableColumn label="内容" min-width="170">
              <template #default="{ row }">{{ meterName(row.meter) }} +{{ formatLimit(row.qty, meterUnit(row.meter)) }}</template>
            </ElTableColumn>
            <ElTableColumn label="价格" width="120" align="right">
              <template #default="{ row }"><span class="money">{{ formatCents(row.price_cents) }}</span></template>
            </ElTableColumn>
            <ElTableColumn label="有效期" width="130">
              <template #default="{ row }">{{ row.validity_months ? `${row.validity_months} 个月` : '跟随主套餐' }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="90" align="center">
              <template #default="{ row }">
                <ElTag :type="row.enabled ? 'success' : 'info'" size="small">{{ row.enabled ? '在售' : '停售' }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="90" fixed="right">
              <template #default="{ row }">
                <ElButton link type="primary" @click="openPack(row)">编辑</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>
        <ElTabPane label="统一点数" name="points" lazy>
          <PointsAdmin />
        </ElTabPane>
      </ElTabs>
    </ElCard>

    <!-- 版本编辑 -->
    <ElDialog
      v-model="editionDialog.visible"
      :title="editionDialog.isNew ? '新建版本' : `编辑版本 · ${editionDialog.form.name}`"
      width="760px"
      top="6vh"
      :close-on-click-modal="false"
    >
      <ElAlert v-if="!editionDialog.isNew" type="warning" show-icon :closable="false" class="mb-12px">
        <template #title>保存后生成新的模板版本；已售订阅仍按原版本配额，到期续费时才换到新版本。</template>
      </ElAlert>
      <ElForm label-width="96px">
        <div class="form-grid">
          <ElFormItem label="编码" required>
            <ElInput v-model="editionDialog.form.code" :disabled="!editionDialog.isNew" placeholder="如 PRO" />
          </ElFormItem>
          <ElFormItem label="名称" required>
            <ElInput v-model="editionDialog.form.name" maxlength="20" />
          </ElFormItem>
          <ElFormItem label="对外售卖">
            <ElSwitch v-model="editionDialog.form.sellable" />
          </ElFormItem>
          <ElFormItem label="试用天数">
            <ElInputNumber v-model="editionDialog.form.trial_days" :min="0" :max="90" controls-position="right" />
          </ElFormItem>
          <ElFormItem label="排序">
            <ElInputNumber v-model="editionDialog.form.sort_order" :min="0" :max="999" controls-position="right" />
          </ElFormItem>
        </div>
        <ElFormItem label="说明">
          <ElInput v-model="editionDialog.form.description" type="textarea" :rows="2" maxlength="200" />
        </ElFormItem>
      </ElForm>

      <h4 class="section-title">配额（-1 或勾「不限」表示不限）</h4>
      <ElTable :data="matrixRows" size="small" border max-height="320">
        <ElTableColumn label="计量项" min-width="170">
          <template #default="{ row }">
            {{ row.name }}
            <span class="muted mono">{{ row.key }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="上限" width="220">
          <template #default="{ row }">
            <ElInputNumber
              v-model="editionDialog.form.meters[row.key]"
              :min="-1"
              :step="1"
              :disabled="editionDialog.form.meters[row.key] === -1"
              size="small"
              controls-position="right"
              class="w-140px"
            />
            <span class="muted ml-6px">{{ row.unit }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="不限" width="80" align="center">
          <template #default="{ row }">
            <ElSwitch
              :model-value="editionDialog.form.meters[row.key] === -1"
              size="small"
              @update:model-value="(v: string | number | boolean) => toggleUnlimited(row.key, Boolean(v))"
            />
          </template>
        </ElTableColumn>
      </ElTable>

      <h4 class="section-title">功能开关</h4>
      <div class="feature-grid">
        <label v-for="k in featureKeys" :key="k" class="feature-item">
          <ElSwitch v-model="editionDialog.form.features[k]" size="small" />
          <span>{{ featureName(k) }}</span>
        </label>
      </div>

      <template #footer>
        <ElButton @click="editionDialog.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="editionDialog.saving" @click="submitEdition">保存为新版本</ElButton>
      </template>
    </ElDialog>

    <!-- 价格编辑 -->
    <ElDialog v-model="skuDialog.visible" :title="skuDialog.isNew ? '新增价格' : '编辑价格'" width="480px" :close-on-click-modal="false">
      <ElForm label-width="80px">
        <ElFormItem label="版本" required>
          <ElSelect v-model="skuDialog.form.edition_code" :disabled="!skuDialog.isNew" class="w-full">
            <ElOption v-for="e in editions" :key="e.code" :label="`${e.name}（${e.code}）`" :value="e.code" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="周期" required>
          <ElSelect v-model="skuDialog.form.cycle" :disabled="!skuDialog.isNew" class="w-full">
            <ElOption v-for="(label, key) in CYCLE_LABELS" :key="key" :label="label" :value="key" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="编码">
          <ElInput v-model="skuDialog.form.code" :disabled="!skuDialog.isNew" placeholder="留空自动生成：版本_周期" />
        </ElFormItem>
        <ElFormItem label="价格（元）" required>
          <ElInputNumber v-model="skuDialog.form.price_yuan" :min="0" :precision="2" :step="100" controls-position="right" class="w-200px" />
        </ElFormItem>
        <ElFormItem label="在售">
          <ElSwitch v-model="skuDialog.form.enabled" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="skuDialog.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="skuDialog.saving" @click="submitSku">保存</ElButton>
      </template>
    </ElDialog>

    <!-- 资源包编辑 -->
    <ElDialog v-model="packDialog.visible" :title="packDialog.isNew ? '新增资源包' : '编辑资源包'" width="520px" :close-on-click-modal="false">
      <ElForm label-width="96px">
        <ElFormItem label="编码" required>
          <ElInput v-model="packDialog.form.code" :disabled="!packDialog.isNew" placeholder="如 PACK_AI_5K" />
        </ElFormItem>
        <ElFormItem label="名称" required>
          <ElInput v-model="packDialog.form.name" maxlength="30" />
        </ElFormItem>
        <ElFormItem label="计量项" required>
          <ElSelect v-model="packDialog.form.meter" filterable class="w-full">
            <ElOption v-for="m in quotaMeters" :key="m.key" :label="`${m.name}（${m.key}）`" :value="m.key" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="数量" required>
          <ElInputNumber v-model="packDialog.form.qty" :min="1" controls-position="right" class="w-200px" />
          <span class="muted ml-6px">{{ meterUnit(packDialog.form.meter) }}</span>
        </ElFormItem>
        <ElFormItem label="价格（元）" required>
          <ElInputNumber v-model="packDialog.form.price_yuan" :min="0" :precision="2" :step="10" controls-position="right" class="w-200px" />
        </ElFormItem>
        <ElFormItem label="有效期（月）">
          <ElInputNumber v-model="packDialog.form.validity_months" :min="0" :max="36" controls-position="right" class="w-200px" />
          <span class="muted ml-6px">0 = 跟随主套餐剩余期</span>
        </ElFormItem>
        <ElFormItem label="最低版本">
          <ElSelect v-model="packDialog.form.min_edition" clearable class="w-full">
            <ElOption v-for="e in editions" :key="e.code" :label="e.name" :value="e.code" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="在售">
          <ElSwitch v-model="packDialog.form.enabled" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="packDialog.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="packDialog.saving" @click="submitPack">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.billing-admin-page {
  min-height: 100%;
}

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

.tab-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 10px;
}

.section-title {
  margin: 18px 0 8px;
  padding-left: 8px;
  border-left: 3px solid rgb(var(--primary-color));
  font-size: 14px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.mono {
  margin-left: 4px;
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}

.money {
  font-variant-numeric: tabular-nums;
  font-weight: 600;
}

.unlimited {
  color: rgb(var(--primary-color));
  font-weight: 600;
}

.form-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  column-gap: 12px;
}

.feature-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px 16px;
  padding: 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
}

.feature-item {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
  cursor: pointer;
}
</style>
