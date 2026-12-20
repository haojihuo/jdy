<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { ElButton, ElInput, ElInputNumber, ElMessage, ElRadioButton, ElRadioGroup, ElSwitch, ElTable, ElTableColumn, ElTag } from 'element-plus';
import type { CostAllocation, CostAllocationRule, CostFixedItem } from '@/service/api/cost-accounting';
import { costApi } from '@/service/api/cost-accounting';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { num, yuan } from './format';

defineOptions({ name: 'CostAllocationTab' });

const props = defineProps<{ month: string }>();
const loading = ref(false);
const saving = ref(false);
const data = ref<CostAllocation | null>(null);
const fixed = ref<CostFixedItem[]>([]);
const rule = ref<CostAllocationRule>('calls');
const includeInternal = ref(true);

const monthly = computed(() => fixed.value.reduce((s, f) => s + Number(f.monthly_yuan || 0), 0));

async function load(first = false) {
  loading.value = true;
  try {
    const d = await costApi.allocation(first ? { month: props.month } : { month: props.month, rule: rule.value, include_internal: includeInternal.value ? 1 : 0 });
    data.value = d;
    if (first) {
      fixed.value = d.fixed_costs.map((f) => ({ ...f }));
      rule.value = d.allocation_rule;
      includeInternal.value = d.allocate_internal;
    }
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '加载分摊规则失败'));
  } finally {
    loading.value = false;
  }
}

watch(() => props.month, () => load());
watch([rule, includeInternal], () => load());
onMounted(() => load(true));

function add() {
  fixed.value.push({ name: '', monthly_yuan: 0, is_estimate: true });
}

async function save() {
  saving.value = true;
  try {
    await costApi.saveAllocation({
      fixed_costs: fixed.value.filter((f) => f.name.trim() !== ''),
      allocation_rule: rule.value,
      allocate_internal: includeInternal.value,
    });
    ElMessage.success('已保存');
    await load(true);
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '保存失败'));
  } finally {
    saving.value = false;
  }
}

const RULE_TEXT: Record<CostAllocationRule, string> = {
  calls: '按调用量：谁用得多谁多摊（推荐）',
  users: '按活跃人数：本月用过 AI 的人越多越多摊',
  even: '平均：每家有用量的企业摊一样多',
};
</script>

<template>
  <div v-loading="loading">
    <p class="tip">
      服务器、CDN 这些不管用不用都要付的钱，每月一个固定数，按下面的规则摊到每家企业，算「全口径利润」用。
      当月只按已经过去的天数算。数字是估算的，请按实际账单改（服务器 5 台、CDN 套餐等）。
    </p>

    <div class="section-title">每月固定成本（合计 {{ yuan(monthly) }} / 月）</div>
    <ElTable :data="fixed" size="small" border style="max-width: 860px">
      <ElTableColumn label="项目" min-width="160">
        <template #default="{ row }"><ElInput v-model="row.name" size="small" maxlength="32" /></template>
      </ElTableColumn>
      <ElTableColumn label="每月（元）" width="160">
        <template #default="{ row }"><ElInputNumber v-model="row.monthly_yuan" :min="0" :step="100" size="small" /></template>
      </ElTableColumn>
      <ElTableColumn label="估算" width="90">
        <template #default="{ row }"><ElSwitch v-model="row.is_estimate" size="small" /></template>
      </ElTableColumn>
      <ElTableColumn label="说明" min-width="200">
        <template #default="{ row }"><ElInput v-model="row.note" size="small" maxlength="64" /></template>
      </ElTableColumn>
      <ElTableColumn label="" width="60">
        <template #default="{ $index }">
          <ElButton link type="danger" size="small" @click="fixed.splice($index, 1)">删</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>
    <div class="toolbar mt-8px">
      <ElButton size="small" @click="add">加一项</ElButton>
    </div>

    <div class="section-title">怎么摊</div>
    <div class="toolbar">
      <ElRadioGroup v-model="rule" size="small">
        <ElRadioButton v-for="(t, k) in RULE_TEXT" :key="k" :value="k">{{ t }}</ElRadioButton>
      </ElRadioGroup>
    </div>
    <div class="toolbar">
      <ElSwitch v-model="includeInternal" active-text="内部企业也摊（看真实占用）" inactive-text="只摊给收费企业（看收费企业要背多少）" />
      <ElButton type="primary" size="small" :loading="saving" @click="save">保存规则和固定成本</ElButton>
    </div>

    <template v-if="data">
      <div class="section-title">{{ data.preview.month }} 按现在的选择摊下来（本月到今天共 {{ yuan(data.preview.fixed_month_yuan) }}）</div>
      <ElTable :data="data.preview.items" size="small" border style="max-width: 860px">
        <ElTableColumn prop="name" label="企业" min-width="160" show-overflow-tooltip />
        <ElTableColumn label="" width="90">
          <template #default="{ row }"><ElTag v-if="!row.charging" size="small" type="info">不收费</ElTag></template>
        </ElTableColumn>
        <ElTableColumn label="调用量" width="100" align="right">
          <template #default="{ row }">{{ num(row.calls) }}</template>
        </ElTableColumn>
        <ElTableColumn label="活跃人数" width="90" align="right">
          <template #default="{ row }">{{ num(row.users) }}</template>
        </ElTableColumn>
        <ElTableColumn label="摊到" width="120" align="right">
          <template #default="{ row }">{{ yuan(row.alloc_yuan) }}</template>
        </ElTableColumn>
      </ElTable>
    </template>
  </div>
</template>

<style scoped src="./shared.css"></style>
