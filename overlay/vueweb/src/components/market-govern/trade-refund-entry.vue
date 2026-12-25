<script setup lang="ts">
import { ElAlert, ElButton } from 'element-plus';
import { SHOW_REFUND } from './trade-flags';

/**
 * 「交易与售后」里和退款有关的东西都从这里出（按钮、标签、说明），showRefund 一关就整块不渲染、不留空位。
 *   kind="notice"  页头说明 + 去「伙伴结算 → 退款审批」
 *   kind="link"    单个跳转按钮
 *   kind="slot"    包住别处的退款按钮、标签
 */
defineOptions({ name: 'TradeRefundEntry' });

withDefaults(defineProps<{ kind?: 'notice' | 'link' | 'slot'; showRefund?: boolean }>(), { kind: 'slot', showRefund: SHOW_REFUND });

const TO = '/platform-manage/billing-settlements?tab=refunds';
</script>

<template>
  <template v-if="showRefund">
    <ElAlert v-if="kind === 'notice'" type="warning" :closable="false" show-icon>
      <template #title>
        客户申请的退款、安装失败自动退款，都要平台财务在
        <ElButton link type="primary" @click="$router.push(TO)">「伙伴结算 → 退款审批」</ElButton>
        审核一次才退，钱退到企业余额。特批退款和先行赔付由另一位平台人员在「待我处理」批准后直接办理。
      </template>
    </ElAlert>
    <ElButton v-else-if="kind === 'link'" link type="primary" @click="$router.push(TO)">去退款审批 →</ElButton>
    <slot v-else />
  </template>
</template>
