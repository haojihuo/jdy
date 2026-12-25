<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElEmpty, ElMessageBox, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatDateTime } from '@/components/billing/billing-format';
import { handleSellerError, toastDualPending } from '@/components/market-seller';
import { fetchRefundSwitches, requestRefundSwitch } from '@/service/api/market-refund';
import type { RefundSwitch } from '@/service/api/market-refund';

/** 退款开关（契约 69 §4）：每类退款单独开关，改动要另一位平台人员批准；只管新申请，已经在办的不受影响 */
defineOptions({ name: 'MarketRefundSwitches' });

const emit = defineEmits<{ requested: [] }>();
const loading = ref(false);
const rows = ref<RefundSwitch[]>([]);
const effectiveAt = ref<string | null>(null);

const NEXT: Record<string, string> = { support: '联系平台客服', repair: '报修，或联系平台客服' };

async function load() {
  loading.value = true;
  try {
    const d = await fetchRefundSwitches();
    rows.value = d.items;
    effectiveAt.value = d.effective_at;
  } catch (e) {
    handleSellerError(e, '退款开关加载失败');
  } finally {
    loading.value = false;
  }
}

async function change(r: RefundSwitch) {
  const what = `${r.on ? '关闭' : '打开'}「${r.name}」`;
  try {
    const { value } = await ElMessageBox.prompt(
      r.on ? '关闭后客户不能再提交这类申请；已经提交的照常办完。请写原因：' : '打开后客户可以自己提交这类申请，退款照样要财务审核。请写原因：',
      what,
      { inputType: 'textarea', inputValidator: (v) => (v && v.trim() ? true : '必须写原因'), confirmButtonText: '提交，等另一人批准', type: 'warning' },
    );
    await requestRefundSwitch({ category: r.category, on: !r.on, reason: value.trim().slice(0, 500) });
    toastDualPending(what);
    emit('requested');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '提交失败');
  }
}

onMounted(load);
defineExpose({ load });
</script>

<template>
  <div>
    <ElAlert
      type="info"
      :closable="false"
      show-icon
      class="mb-12px"
      title="开关只管新提交的申请，已经在办的单子照常办完。改动要另一位平台人员在「待我处理」里批准才生效。"
      :description="effectiveAt ? `${formatDateTime(effectiveAt)} 以前付款的订单仍按原来的规则。` : undefined"
    />
    <div class="ms-toolbar">
      <span class="ms-toolbar__grow" />
      <ElButton :icon="Refresh" :loading="loading" @click="load" />
    </div>
    <ElTable v-loading="loading" :data="rows" size="small" border>
      <template #empty><ElEmpty description="没有开关" :image-size="60" /></template>
      <ElTableColumn label="退款类型" prop="name" min-width="190" />
      <ElTableColumn label="现在" width="90">
        <template #default="{ row }"><ElTag :type="row.on ? 'success' : 'info'" size="small">{{ row.on ? '打开' : '关闭' }}</ElTag></template>
      </ElTableColumn>
      <ElTableColumn label="默认" width="80">
        <template #default="{ row }">{{ row.default ? '打开' : '关闭' }}</template>
      </ElTableColumn>
      <ElTableColumn label="关闭时告诉客户" min-width="170">
        <template #default="{ row }">{{ row.locked ? '—' : (NEXT[row.next] ?? NEXT.support) }}</template>
      </ElTableColumn>
      <ElTableColumn label="上次改动" width="150">
        <template #default="{ row }">{{ formatDateTime(row.updated_at) }}</template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="110">
        <template #default="{ row }">
          <span v-if="row.locked" class="ms-sub">一直打开</span>
          <ElButton v-else link type="primary" @click="change(row)">{{ row.on ? '申请关闭' : '申请打开' }}</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;
</style>
