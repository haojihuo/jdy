<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { ElDrawer, ElMessage, ElRadioButton, ElRadioGroup, ElTable, ElTableColumn, ElTag } from 'element-plus';
import type { CostCompanyDetail, CostCompanyRow, CostPlanRow } from '@/service/api/cost-accounting';
import { costApi } from '@/service/api/cost-accounting';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { STATUS_LABEL, num, pct, times, tokens, yuan } from './format';

defineOptions({ name: 'CostCompaniesTab' });

const props = defineProps<{ month: string }>();

const loading = ref(false);
const sort = ref<'cost' | 'revenue' | 'margin'>('cost');
const rows = ref<CostCompanyRow[]>([]);
const plans = ref<CostPlanRow[]>([]);
const detail = ref<CostCompanyDetail | null>(null);
const drawer = ref(false);

async function load() {
  loading.value = true;
  try {
    const [c, p] = await Promise.all([costApi.companies({ month: props.month, sort: sort.value }), costApi.plans({ month: props.month })]);
    rows.value = c.items;
    plans.value = p.items;
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '加载企业失败'));
  } finally {
    loading.value = false;
  }
}

async function open(row: CostCompanyRow) {
  drawer.value = true;
  detail.value = null;
  try {
    detail.value = await costApi.company(row.company_id, { month: props.month });
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '加载企业明细失败'));
  }
}

watch(() => [props.month, sort.value], load);
onMounted(load);
</script>

<template>
  <div v-loading="loading">
    <p class="tip">
      每家企业本月花了平台多少钱、扣了多少点。「真实成本」只算模型和第三方接口；存储按每天占的空间算；服务器、CDN 这类固定费用按「分摊规则」摊。
      不收费的企业（平台自己、内部无限版、沙箱）点数收入记 0。点一行看这家企业的明细。
    </p>
    <div class="toolbar">
      <span class="muted">排序</span>
      <ElRadioGroup v-model="sort" size="small">
        <ElRadioButton value="cost">成本最高</ElRadioButton>
        <ElRadioButton value="revenue">收入最高</ElRadioButton>
        <ElRadioButton value="margin">毛利最低</ElRadioButton>
      </ElRadioGroup>
    </div>
    <ElTable :data="rows" size="small" border highlight-current-row style="cursor: pointer" @row-click="open">
      <ElTableColumn prop="name" label="企业" min-width="150" fixed show-overflow-tooltip />
      <ElTableColumn label="套餐" width="110">
        <template #default="{ row }">
          {{ row.edition_name }}
          <ElTag v-if="!row.charging" size="small" type="info">不收费</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="动作次数" width="90" align="right">
        <template #default="{ row }">{{ num(row.runs) }}</template>
      </ElTableColumn>
      <ElTableColumn label="点数" width="90" align="right">
        <template #default="{ row }">{{ num(row.points, 2) }}</template>
      </ElTableColumn>
      <ElTableColumn label="点数收入" width="100" align="right">
        <template #default="{ row }">{{ yuan(row.revenue_yuan) }}</template>
      </ElTableColumn>
      <ElTableColumn label="真实成本" width="110" align="right">
        <template #default="{ row }">{{ yuan(row.variable_cost_yuan, 4) }}</template>
      </ElTableColumn>
      <ElTableColumn label="毛利 / 倍数" width="140" align="right">
        <template #default="{ row }">
          <span :class="row.margin_yuan >= 0 ? 'good' : 'bad'">{{ yuan(row.margin_yuan) }}</span>
          <ElTag :type="STATUS_LABEL[row.status as keyof typeof STATUS_LABEL].type" size="small" class="ml-4px">{{ row.charging ? times(row.multiple) : '内部' }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="存储" width="90" align="right">
        <template #default="{ row }">{{ yuan(row.storage_cost_yuan, 4) }}</template>
      </ElTableColumn>
      <ElTableColumn label="固定分摊" width="100" align="right">
        <template #default="{ row }">{{ yuan(row.fixed_alloc_yuan) }}</template>
      </ElTableColumn>
      <ElTableColumn label="订单实收" width="100" align="right">
        <template #default="{ row }">{{ yuan(row.cash_yuan) }}</template>
      </ElTableColumn>
      <ElTableColumn label="全口径" width="110" align="right">
        <template #default="{ row }">
          <span :class="row.all_in_yuan >= 0 ? 'good' : 'bad'">{{ yuan(row.all_in_yuan) }}</span>
        </template>
      </ElTableColumn>
    </ElTable>

    <div class="section-title">按套餐（企业现在的套餐）</div>
    <ElTable :data="plans" size="small" border>
      <ElTableColumn prop="plan" label="套餐" min-width="120" />
      <ElTableColumn prop="companies" label="企业数" width="80" align="right" />
      <ElTableColumn label="动作次数" width="90" align="right">
        <template #default="{ row }">{{ num(row.runs) }}</template>
      </ElTableColumn>
      <ElTableColumn label="点数收入" width="100" align="right">
        <template #default="{ row }">{{ yuan(row.revenue_yuan) }}</template>
      </ElTableColumn>
      <ElTableColumn label="真实成本" width="110" align="right">
        <template #default="{ row }">{{ yuan(row.variable_cost_yuan, 4) }}</template>
      </ElTableColumn>
      <ElTableColumn label="倍数" width="90" align="right">
        <template #default="{ row }">{{ row.charging ? times(row.multiple) : '不收费' }}</template>
      </ElTableColumn>
      <ElTableColumn label="存储 + 固定分摊" width="130" align="right">
        <template #default="{ row }">{{ yuan(row.storage_cost_yuan + row.fixed_alloc_yuan) }}</template>
      </ElTableColumn>
      <ElTableColumn label="订单实收" width="100" align="right">
        <template #default="{ row }">{{ yuan(row.cash_yuan) }}</template>
      </ElTableColumn>
    </ElTable>

    <ElDrawer v-model="drawer" size="62%" :title="detail ? `${detail.company.name} · ${month}` : '企业明细'">
      <div v-if="detail">
        <div class="cards">
          <div class="card">
            <div class="label">真实成本</div>
            <div class="value">{{ yuan(detail.company.variable_cost_yuan ?? 0, 4) }}</div>
          </div>
          <div class="card">
            <div class="label">点数收入</div>
            <div class="value">{{ yuan(detail.company.revenue_yuan ?? 0) }}</div>
            <div class="sub">{{ num(detail.company.points ?? 0, 2) }} 点</div>
          </div>
          <div class="card">
            <div class="label">毛利率</div>
            <div class="value">{{ pct(detail.company.margin_rate ?? null) }}</div>
          </div>
        </div>
        <div class="section-title">按动作</div>
        <ElTable :data="detail.actions" size="small" border>
          <ElTableColumn prop="name" label="动作" min-width="160" />
          <ElTableColumn prop="runs" label="次数" width="70" align="right" />
          <ElTableColumn label="点数" width="80" align="right">
            <template #default="{ row }">{{ num(row.points, 2) }}</template>
          </ElTableColumn>
          <ElTableColumn label="成本" width="100" align="right">
            <template #default="{ row }">{{ yuan(row.cost_yuan, 4) }}</template>
          </ElTableColumn>
          <ElTableColumn label="倍数" width="80" align="right">
            <template #default="{ row }">{{ times(row.multiple) }}</template>
          </ElTableColumn>
        </ElTable>
        <div class="section-title">按模型</div>
        <ElTable :data="detail.models" size="small" border>
          <ElTableColumn prop="model" label="模型" min-width="150" />
          <ElTableColumn prop="calls" label="调用" width="70" align="right" />
          <ElTableColumn label="词元（入 / 命中 / 出）" min-width="170">
            <template #default="{ row }">{{ tokens(row.tokens_in) }} / {{ tokens(row.tokens_hit) }} / {{ tokens(row.tokens_out) }}</template>
          </ElTableColumn>
          <ElTableColumn label="成本" width="100" align="right">
            <template #default="{ row }">{{ yuan(row.cost_yuan, 4) }}</template>
          </ElTableColumn>
        </ElTable>
      </div>
    </ElDrawer>
  </div>
</template>

<style scoped src="./shared.css"></style>
