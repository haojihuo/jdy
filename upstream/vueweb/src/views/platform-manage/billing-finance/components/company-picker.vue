<script setup lang="ts">
import { ref } from 'vue';
import { ElOption, ElSelect } from 'element-plus';
import type { BillingCompanyBrief } from '@/service/api/billing-admin';
import { fetchCompanies, formatCents } from '@/service/api/billing-admin';

/** 发起调账 / 入账 / 退款时选企业：按名称远程搜，下拉里顺带显示现金余额，减少选错企业 */
defineOptions({ name: 'BillingCompanyPicker' });

const model = defineModel<number | null>({ required: true });

const options = ref<BillingCompanyBrief[]>([]);
const loading = ref(false);

async function search(keyword: string) {
  loading.value = true;
  try {
    options.value = (await fetchCompanies({ keyword: keyword.trim() || undefined, page: 1, per_page: 20 })).items;
  } catch {
    options.value = [];
  } finally {
    loading.value = false;
  }
}
</script>

<template>
  <ElSelect
    v-model="model"
    filterable
    remote
    :remote-method="search"
    :loading="loading"
    placeholder="输入企业名称或 ID 搜索"
    class="w-full"
    @visible-change="(open: boolean) => open && !options.length && search('')"
  >
    <ElOption v-for="c in options" :key="c.company_id" :label="`${c.company_name}（ID ${c.company_id}）`" :value="c.company_id">
      <span>{{ c.company_name }}</span>
      <span class="picker-extra">ID {{ c.company_id }} · 现金 {{ formatCents(c.cash_cents) }}</span>
    </ElOption>
  </ElSelect>
</template>

<style scoped>
.picker-extra {
  float: right;
  margin-left: 12px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
</style>
