<script setup lang="ts">
import { ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElDialog, ElInput, ElMessage } from 'element-plus';
import { createPurchaseRequest } from '@/service/api/market';
import { handleMarketError } from './use-market-error';

/**
 * 申请采购（M1 §3.1：没有财务权限的成员在详情页 / 确认订单页发起；财务收到待办后一键进确认订单代付；7 天未处理自动失效）。
 */
defineOptions({ name: 'MarketPurchaseRequestDialog' });

const props = defineProps<{ items: Api.Market.CheckoutItem[]; title?: string }>();
const visible = defineModel<boolean>({ required: true });
const emit = defineEmits<{ done: [pr: Api.Market.PurchaseRequest] }>();

const router = useRouter();
const purpose = ref('');
const saving = ref(false);

watch(visible, (v) => {
  if (v) purpose.value = '';
});

async function submit() {
  saving.value = true;
  try {
    const pr = await createPurchaseRequest({ items: props.items, purpose: purpose.value.trim() || undefined });
    ElMessage.success('采购申请已提交，财务处理后会通知你');
    visible.value = false;
    emit('done', pr);
  } catch (e) {
    handleMarketError(e, '提交失败');
  } finally {
    saving.value = false;
  }
}

function mine() {
  visible.value = false;
  router.push({ name: 'app-market_purchase-requests' as never }).catch(() => undefined);
}
</script>

<template>
  <ElDialog v-model="visible" title="申请采购" width="480px" align-center append-to-body>
    <p class="mprd__lead">
      下单和付款需要财务权限。提交申请后，企业超管或财务管理员会收到待办，确认后直接代你下单；7 天内没处理会自动失效。
    </p>
    <p v-if="title" class="mprd__item">申请购买：<b>{{ title }}</b></p>
    <ElInput v-model="purpose" type="textarea" :rows="4" maxlength="1000" show-word-limit placeholder="说说用途，方便财务判断（选填），例如：安全部门做隐患排查用" />
    <template #footer>
      <ElButton link @click="mine">我的申请</ElButton>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="submit">提交申请</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.mprd__lead {
  margin: 0 0 10px;
  font-size: 13px;
  line-height: 1.7;
  color: var(--el-text-color-secondary);
}

.mprd__item {
  margin: 0 0 10px;
  font-size: 13px;
}
</style>
