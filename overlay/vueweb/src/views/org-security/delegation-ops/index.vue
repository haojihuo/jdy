<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElAlert, ElEmpty, ElTag } from 'element-plus';
import DelegationAuditTable from '@/components/delegation/delegation-audit-table.vue';
import { DELEGATION_STATUS } from '@/components/delegation/delegation-dict';
import { fetchCustomerDelegations } from '@/service/api/partner-delegation';

/**
 * 安全 → 委托操作（平台后台 X2；A3 §2.6「伙伴委托操作：已有（dlg_audit），合并为一个入口」）。
 * 左边是本企业发起过的委托，右边是选中委托的逐条操作日志（复用合作伙伴包的 DelegationAuditTable，side=customer，可导出 CSV）。
 * 数据来自 partner-service 委托审计（网关 Jdy2DelegationGuard 对委托令牌的每个请求都记）；日志中心不重复存。
 */
defineOptions({ name: 'OrgSecurityDelegationOps' });

const list = ref<Api.PartnerDelegation.Delegation[]>([]);
const selected = ref<number | null>(null);
const loading = ref(false);
const error = ref('');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const r = await fetchCustomerDelegations({ tab: 'all', page: 1, page_size: 100 });
    list.value = r.items;
    if (selected.value === null && r.items.length) selected.value = r.items[0].id;
  } catch (e) {
    error.value = (e as Error).message || '委托列表加载失败（服务商委托功能可能未开通）';
  } finally {
    loading.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3">
      <div class="text-16px font-600">委托操作</div>
      <div class="text-12px text-[var(--el-text-color-secondary)]">服务商在委托期间以本企业身份做的每一步操作（含查看），按委托查看，可导出 CSV。</div>
    </div>
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
    <div class="flex gap-12px">
      <div v-loading="loading" class="dlg-ops__list">
        <ElEmpty v-if="!loading && list.length === 0" description="还没有委托" :image-size="60" />
        <div
          v-for="d in list"
          :key="d.id"
          class="dlg-ops__item"
          :class="{ 'dlg-ops__item--on': d.id === selected }"
          @click="selected = d.id"
        >
          <div class="font-600">{{ d.partner_name || `服务商 #${d.partner_subject_id}` }}</div>
          <div class="mt-2px flex items-center gap-6px text-12px text-[var(--el-text-color-secondary)]">
            <span>{{ d.no }}</span>
            <ElTag size="small" :type="DELEGATION_STATUS[d.status]?.type || 'info'">{{ DELEGATION_STATUS[d.status]?.label || d.status }}</ElTag>
          </div>
        </div>
      </div>
      <div class="min-w-0 flex-1">
        <DelegationAuditTable v-if="selected !== null" :id="selected" side="customer" />
        <ElEmpty v-else description="选择左侧的委托查看操作日志" :image-size="80" />
      </div>
    </div>
  </div>
</template>

<style scoped>
.dlg-ops__list {
  flex: none;
  width: 260px;
  max-height: calc(100vh - 200px);
  overflow: auto;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}
.dlg-ops__item {
  padding: 8px 12px;
  border-bottom: 1px solid var(--el-border-color-lighter);
  cursor: pointer;
}
.dlg-ops__item--on {
  background: var(--el-color-primary-light-9);
}
</style>
